<?php

namespace Durabl\Plugin\Installer;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\IpBlacklistKeyRefusal;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\RestrictedKey;
use Durabl\Plugin\Client\RestrictedKeyApiClient;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\ConsentService;
use Durabl\Plugin\Service\RestrictedKeyRegistration;
use Durabl\Plugin\Waf\IpBlacklist\IpBlacklistFirewall;

defined( 'ABSPATH' ) || exit;

/**
 * Plans the registration of the installation's restricted key
 * ({@see RestrictedKey}) for the IP blacklist when the installation has no
 * Trafficmind account, so the IP blacklist layer runs without one. The
 * registration itself is {@see RestrictedKeyRegistration}'s.
 *
 * Always a background job (WP-Cron), never a visitor request or the activation
 * request, and only while it is needed ({@see self::needed()}): the consent is
 * granted, no account is connected (a connected installation keeps its token and
 * its account's policy), and no registration has been answered yet. The consent
 * is read again, past the option cache, right before the attempt.
 *
 * A failed request is retried on a short bounded chain, and the IP blacklist
 * installer's daily tick books the job again while it is still needed. A 429,
 * whichever caller received it, books the job a minute past the pause
 * ({@see self::on_key_paused()}). A refusal is final: the key is kept and no new one
 * is minted. A key the panel retired for inactivity is reactivated by registering
 * it again; a 401 that hands it back books this job
 * ({@see RestrictedKeyApiClient::REFUSED_HOOK}), unless it is the IP blacklist
 * routes' second within a day, which stops the layer's use of the key for good
 * ({@see IpBlacklistKeyRefusal}) and leaves the key to the VPN promo codes. A
 * registration, whoever made it,
 * books the snapshot download where the key runs the layer
 * ({@see self::on_key_registered()}).
 */
class IpBlacklistRegistration {

	public const CRON_HOOK = DURABL_PREFIX . 'register_ip_blacklist';

	/** Delays of the retry chain after a failed request, by attempt. */
	private const RETRY_DELAYS = array( MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS );

	public static function register_hooks(): void {
		add_action( self::CRON_HOOK, array( self::class, 'run' ), 10, 1 );
		self::register_key_listeners();
	}

	/**
	 * The listeners on the restricted key's events. Called at file load from
	 * durabl.php, before the firewall layers run at `plugins_loaded`: a 401 on the
	 * candidate check inside a visitor request hands the key back and must find the
	 * refused listener in place. Idempotent: WordPress keys a callback by its name,
	 * so a second call replaces the same entries.
	 */
	public static function register_key_listeners(): void {
		add_action( RestrictedKeyRegistration::REGISTERED_HOOK, array( self::class, 'on_key_registered' ), 10, 0 );
		add_action( RestrictedKeyApiClient::REFUSED_HOOK, array( self::class, 'on_key_refused' ), 10, 1 );
		add_action( RestrictedKeyRegistration::PAUSED_HOOK, array( self::class, 'on_key_paused' ), 10, 1 );
	}

	/**
	 * Whether a registration should run: the consent is granted, no account is
	 * connected, the panel has neither registered nor refused the key, and the IP
	 * blacklist routes have not refused it for good.
	 */
	public static function needed(): bool {
		return ConsentService::granted( ConsentService::AGREEMENT_IP_BLACKLIST )
			&& ! AccessGate::connected()
			&& '' === RestrictedKey::state()
			&& ! IpBlacklistKeyRefusal::refused();
	}

	/**
	 * Book the job while it is needed: now, or a minute past a registration pause,
	 * whichever caller's 429 set it. Idempotent: a job already booked is replaced,
	 * never doubled.
	 */
	public static function schedule_if_needed(): void {
		if ( ! self::needed() ) {
			return;
		}
		$paused_until = RestrictedKeyRegistration::paused_until();
		Cron::unschedule_hook( self::CRON_HOOK );
		wp_schedule_single_event( $paused_until > 0 ? $paused_until + MINUTE_IN_SECONDS : time(), self::CRON_HOOK, array( 0 ) );
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::CRON_HOOK );
	}

	/**
	 * Cron entry point: one registration attempt while it is still needed, and the
	 * next job booked from its outcome.
	 */
	public static function run( int $attempt = 0 ): void {
		// The consent may have been withdrawn in another request since this job
		// was booked.
		NetworkOptions::flush_cache( ConsentService::OPTION_CONSENTS );
		if ( ! self::needed() ) {
			return;
		}

		// A 429 re-books the job through on_key_paused(); a pause already set re-books nothing.
		$result = RestrictedKeyRegistration::attempt();

		// A busy lock is another caller's attempt, which may fail too: keep the chain.
		$retry = in_array( $result['outcome'], array( RestrictedKeyRegistration::OUTCOME_FAILED, RestrictedKeyRegistration::OUTCOME_BUSY ), true );
		if ( $retry && isset( self::RETRY_DELAYS[ $attempt ] ) ) {
			wp_schedule_single_event( time() + self::RETRY_DELAYS[ $attempt ], self::CRON_HOOK, array( $attempt + 1 ) );
		}
	}

	/**
	 * A 429 set the registration pause: while the job is needed, book it a minute
	 * past the pause — an event due in the second the pause ends would still find
	 * it set and book nothing.
	 */
	public static function on_key_paused( int $pause ): void {
		if ( ! self::needed() ) {
			return;
		}
		Cron::unschedule_hook( self::CRON_HOOK );
		wp_schedule_single_event( time() + $pause + MINUTE_IN_SECONDS, self::CRON_HOOK, array( 0 ) );
	}

	/**
	 * A 401 handed the key back to registration. The IP blacklist routes' own
	 * refusal counts towards {@see IpBlacklistKeyRefusal}, and a final one books
	 * nothing; any other books the job while it is needed.
	 */
	public static function on_key_refused( string $consumer ): void {
		if ( RestrictedKeyApiClient::CONSUMER_IP_BLACKLIST === $consumer && IpBlacklistKeyRefusal::record_hand_back() ) {
			Logger::log_warning( 'IP blacklist: the service keeps refusing this installation\'s key; the layer stops using it until the plugin is reinstalled.' );
			self::unschedule();
			return;
		}
		self::schedule_if_needed();
	}

	/**
	 * A registration landed: book the snapshot download where the key is what runs
	 * the layer — no account, and the consent granted.
	 */
	public static function on_key_registered(): void {
		if ( AccessGate::connected() || ! IpBlacklistFirewall::is_enabled() ) {
			return;
		}
		IpBlacklistInstaller::schedule_install_now();
		spawn_cron();
	}
}
