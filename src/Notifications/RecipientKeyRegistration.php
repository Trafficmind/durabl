<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\RestrictedKey;
use Durabl\Plugin\Client\RestrictedKeyApiClient;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Service\RestrictedKeyRegistration;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the installation's restricted key ({@see RestrictedKey}) again after the
 * notification service refused it on a connected site, so a notification can name
 * its verified recipients again.
 *
 * A send that names recipients and every recipient call (code request and check,
 * deletion, unsubscribe request and check) carry the key; a 409
 * `restricted_key_required` on any of them hands the key back to registration and
 * fires {@see RestrictedKeyApiClient::REFUSED_HOOK} for the notification recipient
 * consumer, which books this job. While the key is not registered, every send falls
 * back to `wp_mail()` and never asks the panel again, so this planner books the
 * registration itself.
 *
 * Always a background job (WP-Cron), and only while it is needed
 * ({@see self::needed()}). It registers the **same** key
 * ({@see RestrictedKey::ensure_key()} keeps it): the recipient records belong to
 * the key, and a new key would lose them. A failed request is retried on a short
 * bounded chain; a 429 pause, whichever caller set it, moves the job a minute past
 * the pause; a refusal of the registration is final and books nothing. The hourly
 * heartbeat books one more request when nothing is booked ({@see self::backstop()}),
 * since no send asks the panel while the key is not registered.
 *
 * A key the panel registers but keeps refusing as proof would loop: refusal,
 * registration, refusal. So a refusal within an hour of this job's last registration
 * books the next one an hour after it ({@see self::RECENT_TRANSIENT}); a proof the panel
 * accepts ends that window ({@see self::proof_accepted()}).
 */
class RecipientKeyRegistration {

	public const CRON_HOOK = DURABL_PREFIX . 'register_notification_recipient_key';

	/**
	 * Network-wide: when this job last registered the key. Set for an hour; a refusal
	 * inside it books the next registration no earlier than an hour after this time.
	 */
	public const RECENT_TRANSIENT = DURABL_PREFIX . 'recipient_key_reregistered';

	/** Delays of the retry chain after a failed request, by attempt. */
	private const RETRY_DELAYS = array( MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS );

	public static function register_hooks(): void {
		add_action( self::CRON_HOOK, array( self::class, 'run' ), 10, 1 );
		self::register_key_listeners();
	}

	/**
	 * The listener on the key's refusal. Called at file load from durabl.php, so it
	 * is in place in every request, a cron send included. Idempotent: WordPress keys
	 * a callback by its name, so a second call replaces the same entry.
	 */
	public static function register_key_listeners(): void {
		add_action( RestrictedKeyApiClient::REFUSED_HOOK, array( self::class, 'on_key_refused' ), 10, 1 );
	}

	/**
	 * Whether a registration should run: the panel has neither registered nor refused
	 * the key, an account is connected, a key exists (this job never mints one), the
	 * site is not a possible copy, and the main site has at least one verified
	 * recipient a send would name. The cheap checks come first.
	 */
	public static function needed(): bool {
		return '' === RestrictedKey::state()
			&& AccessGate::connected()
			&& '' !== RestrictedKey::key()
			&& ! InstallationTokenState::ownership_unproven()
			&& self::has_verified_recipients();
	}

	/**
	 * Book the job while it is needed: now, a minute past a registration pause, or an
	 * hour after this job's last registration while that window is open, whichever is
	 * latest. Idempotent: a job already booked is replaced, never doubled.
	 */
	public static function schedule_if_needed(): void {
		if ( ! self::needed() ) {
			return;
		}
		self::book( self::earliest(), 0 );
	}

	/**
	 * The heartbeat's backstop: book the job when it is needed and none is booked, so
	 * an exhausted retry chain is not the end. It books the chain's last attempt, so a
	 * failed backstop run sends one request an hour and starts no chain. A booked job
	 * (a running chain, or one past a pause or the loop window) is left as it is.
	 */
	public static function backstop(): void {
		if ( ! self::needed() || self::booked() ) {
			return;
		}
		self::book( self::earliest(), count( self::RETRY_DELAYS ) );
	}

	/**
	 * The panel accepted the key as proof (a send that named recipients, or a recipient
	 * call): the refusal loop is over, so the next refusal books the job at once.
	 */
	public static function proof_accepted(): void {
		if ( false !== get_site_transient( self::RECENT_TRANSIENT ) ) {
			delete_site_transient( self::RECENT_TRANSIENT );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::CRON_HOOK );
	}

	/**
	 * Cron entry point: one registration attempt while it is still needed, and the
	 * next job booked from its outcome.
	 */
	public static function run( int $attempt = 0 ): void {
		// Another request may have registered or refused the key since this job was booked.
		NetworkOptions::flush_cache( RestrictedKey::OPTION_REGISTRATION );
		if ( ! self::needed() ) {
			return;
		}

		// The loop window is the network's, while each blog books its own job: a job on
		// another blog must not register again inside it.
		NetworkOptions::forget_site_transient( self::RECENT_TRANSIENT );
		$recent = self::recent();
		if ( $recent > 0 && $recent + HOUR_IN_SECONDS > time() ) {
			self::book( self::earliest(), $attempt );
			return;
		}

		$result  = RestrictedKeyRegistration::attempt();
		$outcome = $result['outcome'];

		if ( RestrictedKeyRegistration::OUTCOME_REGISTERED === $outcome ) {
			set_site_transient( self::RECENT_TRANSIENT, time(), HOUR_IN_SECONDS );
			return;
		}

		// A busy lock is another caller's attempt, which may fail too: keep the chain.
		if ( RestrictedKeyRegistration::OUTCOME_FAILED === $outcome || RestrictedKeyRegistration::OUTCOME_BUSY === $outcome ) {
			if ( isset( self::RETRY_DELAYS[ $attempt ] ) ) {
				self::book( time() + self::RETRY_DELAYS[ $attempt ], $attempt + 1 );
			}
			return;
		}

		// A 429 answered to this attempt, or a pause another caller set before it.
		$paused_until = RestrictedKeyRegistration::OUTCOME_PAUSED === $outcome
			? time() + $result['pause']
			: RestrictedKeyRegistration::paused_until();
		if ( $paused_until > 0 && self::needed() ) {
			self::book( $paused_until + MINUTE_IN_SECONDS, $attempt );
		}
	}

	/**
	 * The service refused the key. Only the notification recipient consumer's
	 * refusal books the job; the other consumers plan their own registration.
	 */
	public static function on_key_refused( string $consumer ): void {
		if ( RestrictedKeyApiClient::CONSUMER_NOTIFICATION_RECIPIENT !== $consumer ) {
			return;
		}
		self::schedule_if_needed();
	}

	/**
	 * When the next registration may run: now, a minute past a registration pause, or an
	 * hour after this job's last registration while that window is open, whichever is latest.
	 */
	private static function earliest(): int {
		$at           = time();
		$paused_until = RestrictedKeyRegistration::paused_until();
		if ( $paused_until > 0 ) {
			$at = max( $at, $paused_until + MINUTE_IN_SECONDS );
		}
		$recent = self::recent();
		if ( $recent > 0 ) {
			$at = max( $at, $recent + HOUR_IN_SECONDS );
		}

		return $at;
	}

	/** When this job last registered the key, or `0` outside the loop window. */
	private static function recent(): int {
		$recent = get_site_transient( self::RECENT_TRANSIENT );

		return is_numeric( $recent ) ? max( 0, (int) $recent ) : 0;
	}

	/** Whether a job is booked, at any attempt of the chain (each attempt is an event argument). */
	private static function booked(): bool {
		$last = count( self::RETRY_DELAYS );
		for ( $attempt = 0; $attempt <= $last; $attempt++ ) {
			if ( false !== wp_next_scheduled( self::CRON_HOOK, array( $attempt ) ) ) {
				return true;
			}
		}

		return false;
	}

	/** Replace any booked job with one at `$timestamp`. */
	private static function book( int $timestamp, int $attempt ): void {
		Cron::unschedule_hook( self::CRON_HOOK );
		wp_schedule_single_event( $timestamp, self::CRON_HOOK, array( $attempt ) );
	}

	/**
	 * Whether the main site's saved list holds an address verified by the platform.
	 * The recipient options are the main site's, whichever blog runs the job.
	 */
	private static function has_verified_recipients(): bool {
		return (bool) ScanSites::within(
			ScanSites::main_site_id(),
			static function (): bool {
				$saved = NotificationSettingsService::sanitize_recipients( get_option( NotificationSettingsService::OPTION_RECIPIENTS, array() ) );

				return array() !== NotificationRecipientVerification::verified_only( $saved );
			}
		);
	}
}
