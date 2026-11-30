<?php

namespace Durabl\Plugin\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Local store for the current binding's subscription lifecycle — the panel's
 * raw `status` plus its `is_live` flag, as resolved for *this* installation, and
 * `trial_ends_at` when that binding is on a free trial.
 *
 * Sits alongside {@see FeaturesState} (gating keys) and {@see PlanSnapshot}
 * (display names) as the third option owner in this module, and follows the
 * same rules: one option, one writer, validate on write, memoise per request.
 * All three are reconciled together from one panel response by
 * {@see LicenseSnapshot::ingest()} — never write this option from anywhere else.
 *
 * Nothing gates on this. `is_live` is the platform's only statement about
 * functional availability, and it already reaches the plugin as the resolved
 * feature set; `status` exists so a global admin notice can tell an *expired*
 * subscription apart from a failed payment that keeps protection running
 * (`past_due`, `unpaid`) without a remote call to the account-wide subscriptions
 * route. `trial_ends_at` is there for the same reason and nothing more: a notice
 * ahead of the first charge needs the date locally, on every admin page load.
 *
 * `trial_ends_at` is **not** the paid-period end. The panel emits it only for a
 * trial binding and sends `paid_until` for a billed one, precisely so the two
 * cannot be confused at the point of rendering — a trial's Stripe period end is
 * the trial end, so a single field would print "Paid until" over a date nothing
 * has been paid for. That field never enters this option: the account screen
 * reads it from the live subscriptions route, and only the trial date is needed
 * offline.
 */
class SubscriptionState {

	/**
	 * **Network-scoped** ({@see NetworkOptions}): billing is per installation, and
	 * this is written from the same heartbeat response as {@see FeaturesState}.
	 */
	public const OPTION_SUBSCRIPTION = DURABL_PREFIX . 'subscription_snapshot';

	/**
	 * Bound on the panel's status vocabulary (longest today: `incomplete`, 10;
	 * `trialing` joined it at 8) with generous headroom for one it may add — an
	 * unbounded remote string must never reach `wp_options`.
	 */
	private const MAX_STATUS_LENGTH = 32;

	/**
	 * Bound on an RFC 3339 timestamp with fractional seconds and a numeric offset
	 * (`2026-08-18T12:00:00.123456789+02:00`, 35). Same reasoning as
	 * {@see self::MAX_STATUS_LENGTH}: the pattern below is the real gate, this only
	 * keeps a hostile length away from it.
	 */
	private const MAX_TRIAL_END_LENGTH = 40;

	/**
	 * RFC 3339 as the panel emits it (Go marshals `*time.Time` to UTC `…Z`), plus a
	 * numeric offset and fractional seconds so a reformat upstream is not read as a
	 * malformed date. Deliberately anchored and component-captured: the range checks
	 * in {@see self::normalize_trial_end()} run on the captures rather than trusting
	 * `DateTimeImmutable` to reject `2026-13-45`, which it would silently roll over.
	 */
	private const TRIAL_END_PATTERN = '/^(?<year>\d{4})-(?<month>\d{2})-(?<day>\d{2})T(?<hour>\d{2}):(?<minute>\d{2}):(?<second>\d{2})(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})$/';

	/**
	 * Per-request memo of the normalised lifecycle state.
	 *
	 * @var array{status:string,is_live:bool,trial_ends_at:string|null}|null
	 */
	private static $cached_subscription;

	/** @var bool */
	private static $cache_loaded = false;

	/**
	 * The current binding's lifecycle, or `null` when no valid snapshot has been
	 * received (never synced, no bound seat, or a malformed payload).
	 *
	 * @return array{status:string,is_live:bool,trial_ends_at:string|null}|null
	 */
	public static function subscription(): ?array {
		if ( ! self::$cache_loaded ) {
			$stored = NetworkOptions::get( self::OPTION_SUBSCRIPTION, null );

			self::$cached_subscription = is_array( $stored )
				? self::normalize( $stored )
				: null;
			self::$cache_loaded        = true;
		}

		return self::$cached_subscription;
	}

	/**
	 * Reached only through {@see LicenseSnapshot} — from `ingest()` (heartbeat and
	 * the post-mutation live pull) or `ingest_account_view()` (the account screen's
	 * live payload). Both hand over an object carrying `status`/`is_live` for this
	 * site, and `trial_ends_at` when it is a trial. A payload that fails validation
	 * clears the stored state rather than leaving a half-trusted one behind — a
	 * notice claiming the subscription expired must only ever render on a snapshot
	 * the panel actually confirmed.
	 *
	 * An unreadable `trial_ends_at` is the one field that does **not** invalidate the
	 * payload: it is optional, so a bad date must not cost the site its `status` and
	 * `is_live` (the two the global notices and the offline plan card run on). It is
	 * stored as `null` instead, which renders no trial date at all — the failure mode
	 * that misinforms nobody.
	 *
	 * @param array<string, mixed> $snapshot Unwrapped `license` object from the panel.
	 */
	public static function ingest( array $snapshot ): void {
		$subscription = self::normalize( $snapshot );

		if ( null === $subscription ) {
			self::clear();
			return;
		}

		if ( self::subscription() === $subscription ) {
			return;
		}

		NetworkOptions::update( self::OPTION_SUBSCRIPTION, $subscription, true );
		self::$cached_subscription = $subscription;
		self::$cache_loaded        = true;
	}

	/**
	 * Drop the stored lifecycle because the panel says there is none — the ingest
	 * path ({@see LicenseSnapshot::ingest_account_view()} with no seat for this site),
	 * which runs on every hourly license refresh. A plain
	 * {@see NetworkOptions::delete()} for exactly that reason: the writer that cleared
	 * it runs again next hour, so this is an ongoing sync rather than something a user
	 * asked to be gone for good — see {@see self::purge()} for the other case.
	 */
	public static function clear(): void {
		NetworkOptions::delete( self::OPTION_SUBSCRIPTION );
		self::forget_cache();
	}

	/**
	 * Drop it because the *user* did — seat release or disconnect, through
	 * {@see LicenseSnapshot::purge()} — so a demoted/disconnected site can't keep
	 * showing an expiry notice for a binding it no longer has.
	 *
	 * {@see NetworkOptions::purge()} rather than `delete()`: nothing rewrites this while
	 * the site stays disconnected, so the main site's pre-conversion row has to go with
	 * the network value or the next version bump's copy-up restores it.
	 */
	public static function purge(): void {
		NetworkOptions::purge( self::OPTION_SUBSCRIPTION );
		self::forget_cache();
	}

	/** Memoise "absent" rather than "unread" — both drops above know there is nothing stored. */
	private static function forget_cache(): void {
		self::$cached_subscription = null;
		self::$cache_loaded        = true;
	}

	/**
	 * Test seam: clears the per-request memo so a unit test that flips the option
	 * can re-read it without restarting the process.
	 */
	public static function reset_cache(): void {
		self::$cached_subscription = null;
		self::$cache_loaded        = false;
	}

	/**
	 * Validate the lifecycle fields, applied on write *and* on read so a hand-edited
	 * or migrated option can't smuggle an unexpected shape into the frontend. Unknown
	 * future statuses are kept as-is: the plugin holds no local copy of the panel's
	 * status vocabulary, and anything it doesn't explicitly understand fails closed
	 * in the frontend.
	 *
	 * `status` and `is_live` are required and gate the whole payload; `trial_ends_at`
	 * is optional and degrades to `null` on its own (see {@see self::ingest()}). The
	 * key is always present in the result, so the shape the frontend receives does not
	 * depend on whether the binding is a trial, and the no-op write check in
	 * `ingest()` compares like with like — including against an option written before
	 * this field existed.
	 *
	 * @param array<string, mixed> $value Candidate snapshot or stored option.
	 * @return array{status:string,is_live:bool,trial_ends_at:string|null}|null Null when the shape is unusable.
	 */
	private static function normalize( array $value ): ?array {
		$status  = $value['status'] ?? null;
		$is_live = $value['is_live'] ?? null;

		if (
			! is_string( $status )
			|| ! is_bool( $is_live )
			|| strlen( $status ) > self::MAX_STATUS_LENGTH
			|| 1 !== preg_match( '/^[a-z][a-z0-9_]*$/', $status )
		) {
			return null;
		}

		return array(
			'status'        => $status,
			'is_live'       => $is_live,
			'trial_ends_at' => 'trialing' === $status
				? self::normalize_trial_end( $value['trial_ends_at'] ?? null )
				: null,
		);
	}

	/**
	 * The trial end as one canonical UTC RFC 3339 string, or `null` for anything that
	 * is not a date we can stand behind — absent, wrong type, over the length bound,
	 * not RFC 3339, or an impossible calendar value.
	 *
	 * Canonicalised rather than stored verbatim for two reasons. The frontend then
	 * parses exactly one format instead of every form the panel is entitled to emit;
	 * and two responses describing the same instant in different notations (`…Z` from
	 * the heartbeat, an offset from a reformat upstream) compare equal in
	 * {@see self::ingest()}, so they don't take turns rewriting the option.
	 *
	 * Range-checks the captured components instead of leaning on
	 * `DateTimeImmutable` to refuse nonsense: it accepts `2026-13-45T00:00:00Z` and
	 * silently rolls it into 2027, which would store a date the panel never sent.
	 *
	 * @param mixed $value Raw `trial_ends_at` off the panel payload or the option.
	 * @return string|null Canonical `Y-m-d\TH:i:s\Z`, or null when unusable.
	 */
	private static function normalize_trial_end( $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_TRIAL_END_LENGTH ) {
			return null;
		}

		if ( 1 !== preg_match( self::TRIAL_END_PATTERN, $value, $parts ) ) {
			return null;
		}

		if ( ! checkdate( (int) $parts['month'], (int) $parts['day'], (int) $parts['year'] ) ) {
			return null;
		}

		// 60 seconds is admitted deliberately: RFC 3339 allows a leap second, and
		// rejecting one would drop an otherwise perfectly good timestamp.
		if ( (int) $parts['hour'] > 23 || (int) $parts['minute'] > 59 || (int) $parts['second'] > 60 ) {
			return null;
		}

		// The pattern admits up to nine fractional digits, while PHP before 8.0 cannot
		// parse more than six; the canonical form drops the fraction anyway.
		$value = (string) preg_replace( '/(\.\d{6})\d+/', '$1', $value );

		try {
			$date = new \DateTimeImmutable( $value );
		} catch ( \Exception $e ) {
			return null;
		}

		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}
}
