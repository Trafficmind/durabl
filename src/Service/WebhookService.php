<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\CdnStorageLapseState;
use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Access\LicenseSnapshot;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\WebhookSecretState;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\Firewall\EdgeFirewallEvents;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies and applies panel→plugin webhooks — the real-time counterpart to the
 * hourly heartbeat. The panel sends an HMAC-signed event when a platform state
 * changes (NS synced, entitlements, abuse flags, SSL lifecycle) instead of the
 * plugin waiting up to an hour to poll it. Wire contract, event catalog and
 * receiver rules are frozen by the platform side; see the class constants
 * below for the exact shapes.
 *
 * Design invariants:
 *   - **Authenticity before anything else.** The body size, replay window and HMAC
 *     are checked before the JSON is parsed or any state is touched.
 *   - **Data-push, never pull-back.** Every event is HMAC-authenticated over the
 *     full raw body before it reaches {@see self::apply()}, so the payload is
 *     already trustworthy — it is applied directly through the same local sinks
 *     the heartbeat uses ({@see LicenseSnapshot::ingest()},
 *     {@see InstallationState::ingest_flags()}, {@see DomainState::ingest_ns_synced()}).
 *     This handler never makes a synchronous call back to the panel: that would
 *     add inbound load per event and an amplification vector, defeating the
 *     point of a push channel. The hourly heartbeat remains the authoritative
 *     reconciler for anything a missed/failed webhook leaves stale.
 *     **One documented exception:** `cdn.storage_files_changed` is a hint without data, so the
 *     plugin has to read the changes feed. The handler only records the hint and answers; the
 *     read runs after the response (or in a loopback request or WP-Cron), never before it, only
 *     once the HMAC has passed, bounded to a few pages and under a lock it does not wait for
 *     ({@see CdnRemoteChangesService::on_hint()}). A hint during a read starts no second one.
 *   - **Idempotent + order-safe, per `event_type`.** Duplicate `event_id`s are
 *     dropped; an event whose `occurred_at_ms` is not strictly greater than the
 *     last one applied *for that same event_type* is dropped too — so
 *     at-least-once, out-of-order delivery converges correctly. `occurred_at_ms`
 *     is a plain integer (Unix epoch milliseconds), compared numerically, never
 *     date-parsed.
 *   - **Serialized per `event_type`, not just per event.** The panel's sender
 *     fans deliveries out across a worker pool with no per-destination
 *     ordering, so two *different* events of the same `event_type` for this
 *     site can genuinely arrive as concurrent HTTP requests. Reading the
 *     stored high-water mark, applying, and writing it back would be a
 *     classic check-then-act race across two such requests (both could read
 *     the same "last applied" value and both decide they're the freshest).
 *     {@see self::process_locked()} wraps that whole read-apply-write section
 *     in a {@see NamedLock} keyed on `$event_type`, so only one request at a
 *     time can be mid-flight for a given type; a request that can't acquire
 *     the lock never even reaches the staleness check — it has no idea
 *     whether the event it's carrying was fresh or stale, so it must never be
 *     acked `2xx` (that would silently drop a possibly-brand-new event with no
 *     retry and no other safety net for e.g. an SSL notification). It's left
 *     un-remembered and gets a `5xx` instead, same as an unexpected `apply()`
 *     failure — both are genuine "please retry" conditions. Only an event that
 *     was actually checked and found stale or duplicate is acked `2xx`.
 *   - **Probe-hardened.** The endpoint is public; auth failures are not logged
 *     per-request (a public URL invites probes — logging each would be a log-flood
 *     vector). Only unexpected internal failures are logged. The "no secret
 *     provisioned yet" and "bad signature"
 *     cases share one response code so an unauthenticated caller can't
 *     fingerprint which sites have completed provisioning.
 *
 * The signing secret is {@see WebhookSecretState}, provisioned over the heartbeat.
 */
class WebhookService {

	/** How long a processed event id is remembered for de-duplication. */
	private const DEDUPE_TTL = HOUR_IN_SECONDS;

	/**
	 * Max wait to acquire the per-`event_type` {@see NamedLock} before giving up
	 * and asking the panel to retry. Bounded so a public, unauthenticated-until-
	 * HMAC-checked route can never hang a worker for long even under contention.
	 */
	private const LOCK_TIMEOUT_SECONDS = 3;

	/**
	 * Wall time the `domain.ns_synced` fan-out to the other blogs of the network may
	 * take: well under the panel sender's 10-second timeout.
	 */
	private const NS_SYNCED_FAN_OUT_SECONDS = 5.0;

	/** Fired when the panel reports an SSL certificate was issued/renewed. */
	public const SSL_EVENT_HOOK = DURABL_PREFIX . 'webhook_ssl_event';

	/** `{ "ns_synced": bool }` — not monotonic; a true→false regression is also sent. */
	private const EVENT_NS_SYNCED = 'domain.ns_synced';

	/** `{ activated, subscription_uuid?, status?, is_live, features: string[], feature_names: string[] }` — full license snapshot, same shape as `GET /license`. */
	private const EVENT_FEATURES_CHANGED = 'subscription.features_changed';

	/** `{ "suspicious": bool, "domain_conflict": bool }` — advisory abuse flags. */
	private const EVENT_FLAGS_CHANGED = 'installation.flags_changed';

	/** `{ "expires_at": <RFC3339>, "type": string }`, `zone_id` present. */
	private const EVENT_SSL_ISSUED = 'ssl.certificate_issued';

	/** Renewal counterpart of {@see self::EVENT_SSL_ISSUED} — same `data` shape. */
	private const EVENT_SSL_RENEWED = 'ssl.certificate_renewed';

	/** `{ "state": "grace"|"active"|"deleted", "delete_at": <ISO 8601>|null }` — the CDN storage lifecycle. */
	private const EVENT_CDN_STORAGE_STATE = 'cdn.storage_state_changed';

	/** `{}` — a hint that files of the CDN storage changed; names none and is never read. */
	private const EVENT_CDN_FILES_CHANGED = 'cdn.storage_files_changed';

	/**
	 * The complete set of event types this receiver understands — the frozen
	 * catalog the platform emits. Anything else is rejected as `invalid_event`.
	 */
	private const KNOWN_EVENTS = array(
		self::EVENT_NS_SYNCED,
		self::EVENT_FEATURES_CHANGED,
		self::EVENT_FLAGS_CHANGED,
		self::EVENT_SSL_ISSUED,
		self::EVENT_SSL_RENEWED,
		self::EVENT_CDN_STORAGE_STATE,
		self::EVENT_CDN_FILES_CHANGED,
		EdgeFirewallEvents::WEBHOOK_ATTACK_THRESHOLD,
		EdgeFirewallEvents::WEBHOOK_IP_BLOCKED,
	);

	/**
	 * {@see self::process_locked()} outcome tokens — also doubles as the `code`
	 * in the 200 response for `OUTCOME_OK`/`OUTCOME_STALE`. Named so `handle()`
	 * and `process_locked()` can't drift apart on a bare string typo.
	 */
	private const OUTCOME_OK           = 'ok';
	private const OUTCOME_STALE        = 'stale';
	private const OUTCOME_APPLY_FAILED = 'apply_failed';
	private const OUTCOME_DUPLICATE    = 'duplicate';

	/**
	 * Verify and apply one webhook request. Never throws — always returns a
	 * WP_REST_Response with the right status. Status contract:
	 *   200 accepted — a genuinely-checked duplicate/stale no-op, or a
	 *     successful apply (including a malformed/missing occurred_at_ms,
	 *     treated as "no ordering info" and applied unconditionally);
	 *   400 malformed body,
	 *   401 bad/missing signature or no secret provisioned yet,
	 *   403 invalid timestamp (the signed `X-TM-Timestamp` header, not `occurred_at_ms`),
	 *   413 body over {@see WebhookSecretState::MAX_BODY_BYTES},
	 *   500 the per-event_type NamedLock couldn't be acquired in time (the
	 *     staleness check never ran, so this is *not* a known-stale event — it
	 *     must never be silently acked), or apply() threw unexpectedly. Both
	 *     ask the panel to retry.
	 * 200 is reserved for outcomes we actually determined — never for "we
	 * couldn't tell".
	 */
	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$raw = (string) $request->get_body();
		if ( strlen( $raw ) > WebhookSecretState::MAX_BODY_BYTES ) {
			// 413, not 400: the body is well-formed as far as this receiver got,
			// it is simply too large. The panel discards either way (any 4xx but
			// 408/429), so this is about an accurate signal in the delivery row's
			// last_error, not about changing retry behaviour.
			return self::response( 413, 'payload_too_large' );
		}

		// Timestamp is checked before secret presence, deliberately: neither
		// check depends on the other's result, but checking secret presence
		// first would make the 403 branch below only reachable on an install
		// that already has a secret — a deterministic oracle for "has this
		// site finished provisioning?" from an unauthenticated request, which
		// is exactly what folding 'not provisioned' into 'bad_signature'
		// below is trying to prevent.
		$timestamp = (int) $request->get_header( WebhookSecretState::HEADER_TIMESTAMP );
		if ( ! WebhookSecretState::timestamp_fresh( $timestamp ) ) {
			return self::response( 403, 'invalid_timestamp' );
		}

		if ( ! WebhookSecretState::has() ) {
			// Not provisioned yet — the next heartbeat installs it. Same generic code
			// as a bad signature (never a distinct 'not_provisioned') so an
			// unauthenticated caller can't fingerprint which installs have completed
			// provisioning.
			return self::response( 401, 'bad_signature' );
		}

		$signature = (string) $request->get_header( WebhookSecretState::HEADER_SIGNATURE );
		if ( ! WebhookSecretState::signature_matches( $raw, $timestamp, $signature ) ) {
			return self::response( 401, 'bad_signature' );
		}

		// Authenticated past this point.
		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) ) {
			return self::response( 400, 'invalid_json' );
		}

		$event_id   = isset( $event['event_id'] ) ? (string) $event['event_id'] : '';
		$event_type = isset( $event['event_type'] ) ? (string) $event['event_type'] : '';
		if ( '' === $event_id || '' === $event_type || ! in_array( $event_type, self::KNOWN_EVENTS, true ) ) {
			return self::response( 400, 'invalid_event' );
		}

		// Strict payload check before anything is applied or remembered: a `state` outside the
		// enum is a malformed event, not one to ack.
		if ( self::EVENT_CDN_STORAGE_STATE === $event_type
			&& null === CdnStorageLapseState::normalize( isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array() ) ) {
			return self::response( 400, 'invalid_event' );
		}

		// The panel's firewall alerts (spec D18) are read field by field before anything is remembered:
		// a payload without its required facts is malformed, not one to ack.
		$data_in = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();
		if ( in_array( $event_type, EdgeFirewallEvents::types(), true ) && null === EdgeFirewallEvents::from_webhook( $event_type, $data_in ) ) {
			return self::response( 400, 'invalid_event' );
		}

		if ( self::already_processed( $event_id ) ) {
			return self::response( 200, self::OUTCOME_DUPLICATE );
		}

		// occurred_at_ms is a plain Unix-epoch-milliseconds integer — no date
		// parsing, just a numeric comparison against the last applied value for
		// this exact event_type (ordering is guaranteed per type, not globally).
		$occurred_at_ms = isset( $event['occurred_at_ms'] ) ? (int) $event['occurred_at_ms'] : 0;
		$data           = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();

		$outcome = NamedLock::with(
			self::seq_lock_name( $event_type ),
			self::LOCK_TIMEOUT_SECONDS,
			function () use ( $event_type, $occurred_at_ms, $data, $event_id ) {
				return $this->process_locked( $event_type, $occurred_at_ms, $data, $event_id );
			}
		);

		if ( null === $outcome ) {
			// Another delivery for this exact event_type is being processed right
			// now — the staleness check never ran, so we have no idea whether this
			// event was fresh or stale. That's not something 200 may ever answer
			// for: left un-remembered, 5xx, so the panel retries and the event
			// actually gets checked instead of silently vanishing.
			return self::response( 500, 'locked' );
		}

		if ( self::OUTCOME_APPLY_FAILED === $outcome ) {
			// Already logged inside process_locked(); left un-remembered there too
			// so the panel's retry can reapply it — an unexpected internal failure
			// is not "this record is outdated", so it must not be acked 200.
			return self::response( 500, self::OUTCOME_APPLY_FAILED );
		}

		self::remember( $event_id );
		return self::response( 200, $outcome );
	}

	/**
	 * The critical section {@see NamedLock} serializes per `event_type`: check
	 * staleness, apply, and record the new high-water mark as one unit, so no
	 * other request for the same type can interleave between the read and the
	 * write. Returns the outcome token `handle()` turns into a response —
	 * {@see self::OUTCOME_STALE}, {@see self::OUTCOME_OK}, or
	 * {@see self::OUTCOME_APPLY_FAILED} (logged here, not re-thrown, so the
	 * lock in {@see NamedLock::with()} always still releases via its `finally`).
	 *
	 * @param array<string, mixed> $data
	 */
	private function process_locked( string $event_type, int $occurred_at_ms, array $data, string $event_id ): string {
		// An alert is an occurrence, not a state: no ordering by time, only the event id. A duplicate that
		// raced past the check in handle() is caught here, and the id is remembered inside the lock.
		$is_alert = in_array( $event_type, EdgeFirewallEvents::types(), true );
		if ( $is_alert && self::already_processed( $event_id, true ) ) {
			return self::OUTCOME_DUPLICATE;
		}
		if ( ! $is_alert && self::is_stale( $event_type, $occurred_at_ms ) ) {
			// A delayed/reordered delivery must not revert newer state.
			return self::OUTCOME_STALE;
		}

		try {
			$this->apply( $event_type, $data );
		} catch ( \Throwable $e ) {
			// Key is `type`, not `event_type` — LogSanitizer::ALLOWED_KEYS whitelists
			// `type`; an unlisted key is silently dropped before it reaches the log.
			Logger::log_error(
				'Durabl webhook apply failed.',
				array(
					'type'      => $event_type,
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			return self::OUTCOME_APPLY_FAILED;
		}

		if ( $is_alert ) {
			self::remember( $event_id );
		} elseif ( $occurred_at_ms > 0 ) {
			self::record_applied( $event_type, $occurred_at_ms );
		}

		return self::OUTCOME_OK;
	}

	/**
	 * Route a verified event straight to its local sink — every event reaching
	 * here already passed HMAC verification, so the payload is applied as-is
	 * (an authoritative snapshot, not a delta), never re-derived via a call back
	 * to the panel.
	 *
	 * @param array<string, mixed> $data
	 */
	private function apply( string $event_type, array $data ): void {
		switch ( $event_type ) {
			case self::EVENT_NS_SYNCED:
				// Dropped before the push, so a tick that starts after it cannot read a snapshot
				// taken before it. A refresh whose panel read started before the push can still
				// write the old `sync_ns` into the snapshot and its blog's status after the push,
				// and later ticks in that window read that snapshot.
				DomainSettingsService::forget_shared_zone_snapshot();
				DomainState::ingest_ns_synced( $data, $this->ns_synced_fan_out_seconds() );
				break;

			case self::EVENT_FEATURES_CHANGED:
				LicenseSnapshot::ingest( $data );
				break;

			case self::EVENT_FLAGS_CHANGED:
				InstallationState::ingest_flags( $data );
				break;

			case self::EVENT_CDN_STORAGE_STATE:
				// Stores the state and fires its change hook, where the one cache purge is attached.
				CdnStorageLapseState::apply( $data );
				break;

			case self::EVENT_CDN_FILES_CHANGED:
				// Only the mark and the hook: the feed is read after the response, never here.
				NetworkOptions::update( CdnRemoteChangesService::OPTION_PULL_REQUESTED, time(), false );
				do_action( CdnRemoteChangesService::HINT_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
				break;

			case EdgeFirewallEvents::WEBHOOK_ATTACK_THRESHOLD:
			case EdgeFirewallEvents::WEBHOOK_IP_BLOCKED:
				// Queued for the end of the request: the dispatcher (switches, availability, alert limit,
				// summary, both copies) runs after the response, so the panel's delivery never waits for a mail server.
				foreach ( EdgeFirewallEvents::from_webhook( $event_type, $data ) ?? array() as $notification ) {
					DeferredDispatch::queue( $notification );
				}
				break;

			case self::EVENT_SSL_ISSUED:
			case self::EVENT_SSL_RENEWED:
				// SSL is never cached locally (the UI live-fetches it) — the value of a
				// real-time SSL event is the user-facing notification. Expose it as an
				// action hook the Notifications layer can attach email delivery to.
				// This runs while process_locked() still holds the per-event_type
				// NamedLock, so a listener here must stay fast/non-blocking (e.g. queue
				// a notification, don't send synchronously) — a slow listener would
				// hold up any other concurrent ssl.* delivery for this site until
				// LOCK_TIMEOUT_SECONDS.
				do_action( self::SSL_EVENT_HOOK, $event_type, $data ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
				break;
		}
	}

	/** Wall time the `domain.ns_synced` fan-out to the other blogs of the network may take. */
	protected function ns_synced_fan_out_seconds(): float {
		return self::NS_SYNCED_FAN_OUT_SECONDS;
	}

	/**
	 * Whether this event id has already been applied within the dedupe window.
	 * The locked recheck reads past this request's cached miss: the request that
	 * held the lock first may have remembered the same id since the fast-path read.
	 */
	private static function already_processed( string $event_id, bool $fresh = false ): bool {
		$key = self::dedupe_key( $event_id );
		if ( $fresh ) {
			self::forget_transient( $key );
		}

		return false !== get_transient( $key );
	}

	/**
	 * Drop this request's cached view of one (blog) transient — its value and timeout rows and
	 * their `notoptions` entries — so the next `get_transient()` reads the store again.
	 */
	private static function forget_transient( string $key ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_get( $key, 'transient', true );

			return;
		}

		foreach ( array( '_transient_' . $key, '_transient_timeout_' . $key ) as $name ) {
			wp_cache_delete( $name, 'options' );

			$notoptions = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
				unset( $notoptions[ $name ] );
				wp_cache_set( 'notoptions', $notoptions, 'options' );
			}
		}
	}

	private static function remember( string $event_id ): void {
		set_transient( self::dedupe_key( $event_id ), 1, self::DEDUPE_TTL );
	}

	private static function dedupe_key( string $event_id ): string {
		// md5 keeps the transient key within WP's key-length limit regardless of the
		// id format; it is a cache key, not a security boundary.
		return DURABL_PREFIX . 'wh_' . md5( $event_id );
	}

	/**
	 * Whether an event predates the last one applied for its exact `event_type` —
	 * the per-event_type monotonic ordering guard (each type tracks its own
	 * high-water mark; a stale `ssl.certificate_renewed` never blocks a fresh
	 * `domain.ns_synced`, for instance).
	 */
	private static function is_stale( string $event_type, int $occurred_at_ms ): bool {
		if ( $occurred_at_ms <= 0 ) {
			return false;
		}
		$last = (int) get_option( self::seq_key( $event_type ), 0 );
		return $occurred_at_ms <= $last;
	}

	private static function record_applied( string $event_type, int $occurred_at_ms ): void {
		update_option( self::seq_key( $event_type ), $occurred_at_ms, false );
	}

	private static function seq_key( string $event_type ): string {
		return DURABL_PREFIX . self::seq_slug( $event_type );
	}

	/** {@see NamedLock} name for {@see self::seq_key()}'s own event_type — same slug, two purposes. */
	private static function seq_lock_name( string $event_type ): string {
		return self::seq_slug( $event_type );
	}

	private static function seq_slug( string $event_type ): string {
		return 'webhook_seq_' . str_replace( '.', '_', $event_type );
	}

	/**
	 * Build the JSON response. `$code` is a machine-readable status token that
	 * never leaks secrets.
	 */
	private static function response( int $status, string $code ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'ok'   => $status >= 200 && $status < 300,
				'code' => $code,
			),
			$status
		);
	}
}
