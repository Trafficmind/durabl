<?php

namespace Durabl\Plugin\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Local, container-less state of the per-installation webhook signing secret: the
 * shared HMAC key the platform uses to sign panel→plugin webhooks
 * ({@see \Durabl\Plugin\Service\WebhookService}) and the plugin uses to verify
 * them. It lives in Access/ alongside {@see InstallationTokenState} (the outbound
 * credential), {@see FeaturesState} and {@see DomainState} — each owning its own
 * option key and pure reads/writes.
 *
 * Holding the key, it also owns "does this request prove knowledge of the key"
 * ({@see self::verify()} and the predicates it composes). Two layers ask that about
 * the same request — the receiver ({@see \Durabl\Plugin\Service\WebhookService},
 * which needs the failures apart for `403` vs `401`) and the WAF
 * ({@see \Durabl\Plugin\Waf\WafExemptions::is_webhook_request()}, yes/no only).
 * One implementation keeps them from drifting: a WAF accepting a signature the
 * receiver rejects would be a bypass.
 *
 * Static so it works from bootstrap contexts, matching its siblings — the WAF caller
 * runs at `plugins_loaded`, before the container exists.
 *
 * Unlike the installation token (minted at the OAuth exchange), the webhook secret
 * is provisioned lazily over the already-authenticated heartbeat: the plugin reports
 * whether it has one ({@see self::has()} → the `has_webhook_secret` metadata flag),
 * and the panel returns a freshly-minted secret in the heartbeat response the first
 * time it sees the flag false. {@see \Durabl\Plugin\Plugin::handle_heartbeat()}
 * persists it through {@see self::store()}. This backfills every already-connected
 * install on its next heartbeat and self-heals if a store ever fails, without
 * touching the connect/token contract.
 *
 * The secret is a shared symmetric key, not a bearer credential: it never travels in
 * a request the plugin makes, only signs/verifies the webhook body. It is dropped on
 * disconnect/revoke via {@see \Durabl\Plugin\Service\TrafficmindService::forget_credentials()}.
 */
final class WebhookSecretState {

	/**
	 * Shared HMAC key for webhook signature verification. Stored option only,
	 * autoload `no` (read only on the webhook request path, never on a normal page
	 * load). Single source of truth for the key.
	 *
	 * **Network-scoped** ({@see NetworkOptions}): one installation is one signing
	 * key, and the panel delivers to one endpoint per network. The
	 * autoload `no` above is why {@see self::store()} states the flag explicitly —
	 * see {@see NetworkOptions::update()}.
	 */
	public const OPTION_SECRET = DURABL_PREFIX . 'webhook_secret';

	/** Header carrying `sha256=<hex>` HMAC of `"<timestamp>.<raw_body>"`. */
	public const HEADER_SIGNATURE = 'X-TM-Signature';

	/** Header carrying the unix-seconds timestamp folded into the signature. */
	public const HEADER_TIMESTAMP = 'X-TM-Timestamp';

	/** Max clock skew tolerated between panel and site (seconds). */
	public const REPLAY_WINDOW = 300;

	/**
	 * Largest body this receiver will hash or apply (bytes). Enforced here and as a
	 * `413` in {@see \Durabl\Plugin\Service\WebhookService}, so neither can be
	 * made to HMAC an arbitrary body — the WAF check runs on unauthenticated input,
	 * where {@see \Durabl\Plugin\Http\Request} has buffered up to 1 MiB. The
	 * panel's `max_payload_bytes` sits below this, with headroom for the envelope.
	 */
	public const MAX_BODY_BYTES = 16384;

	/**
	 * The raw stored webhook secret, or `''` when none. Read only by
	 * {@see \Durabl\Plugin\Service\WebhookService} to recompute the HMAC.
	 */
	public static function secret(): string {
		return (string) NetworkOptions::get( self::OPTION_SECRET, '' );
	}

	/**
	 * Whether `$timestamp` (unix seconds) is inside the replay window. Split from
	 * {@see self::signature_matches()} because the receiver answers the two failures
	 * with different codes — and must run this one first: it is the only check
	 * independent of whether a secret exists, which is what keeps `403` from
	 * becoming an oracle for "has this install provisioned yet".
	 */
	public static function timestamp_fresh( int $timestamp ): bool {
		return $timestamp > 0 && abs( time() - $timestamp ) <= self::REPLAY_WINDOW;
	}

	/**
	 * Whether `$signature` is the stored secret's HMAC over `"<timestamp>.<body>"`.
	 *
	 * The empty-secret guard is load-bearing: `hash_hmac()` with an empty key yields
	 * a valid MAC *anyone* can compute, so without it a not-yet-provisioned install
	 * would accept forged events.
	 */
	public static function signature_matches( string $raw, int $timestamp, string $signature ): bool {
		$secret = self::secret();
		if ( '' === $secret || '' === $signature || strlen( $raw ) > self::MAX_BODY_BYTES ) {
			return false;
		}

		return hash_equals( 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $raw, $secret ), $signature );
	}

	/**
	 * Whether a request proves it came from the panel: fresh timestamp **and** a
	 * signature only this install's secret could produce. The all-or-nothing form,
	 * for callers with no use for *why* it isn't. Takes the header values raw so
	 * callers reading different request objects ({@see \WP_REST_Request} in the
	 * receiver, {@see \Durabl\Plugin\Http\Request} in the WAF) share it.
	 */
	public static function verify( string $raw, string $timestamp_header, string $signature_header ): bool {
		$timestamp = (int) $timestamp_header;

		return self::timestamp_fresh( $timestamp ) && self::signature_matches( $raw, $timestamp, $signature_header );
	}

	/**
	 * Whether a webhook secret is stored. Surfaced to the panel as the
	 * `has_webhook_secret` heartbeat-metadata flag so it knows when to (re)provision.
	 */
	public static function has(): bool {
		return '' !== self::secret();
	}

	/**
	 * Persist the secret the panel minted. The only writer of {@see self::OPTION_SECRET};
	 * called from the heartbeat handler when the response carries one. `autoload = no`
	 * — the value is only needed on the webhook route, not on every page load.
	 */
	public static function store( string $secret ): void {
		if ( '' === $secret ) {
			return;
		}
		NetworkOptions::update( self::OPTION_SECRET, $secret, false );
	}

	/**
	 * Drop the stored secret on disconnect/revoke. Called by
	 * {@see \Durabl\Plugin\Service\TrafficmindService::forget_credentials()}.
	 */
	public static function clear(): void {
		// purge(): see NetworkOptions::purge() — a disconnect the next update undoes
		// would hand a revoked installation its old signing secret back.
		NetworkOptions::purge( self::OPTION_SECRET );
	}
}
