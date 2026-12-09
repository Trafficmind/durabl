<?php

namespace Durabl\Plugin\Notifications\Events\Site;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\Events\AlertLimiter;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\NotificationDispatcher;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Notifications\Events\SiteState;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * `site.ssl_expiring`: two reminders per certificate, {@see self::REMINDER_DAYS} (14 and 3) days before it expires
 * (spec D20), and only while a host is served by the edge (S3, {@see SiteState}), where the edge holds the certificate.
 *
 * A daily job, booked on every blog and taking the network's turn in its body
 * ({@see \Durabl\Plugin\Cron\NetworkJobGuard::JOB_SSL_CHECK}): the address is the network's, so one check serves
 * the installation. The plugin cannot read its own certificate (it is served by the web server or the edge in
 * front of it), so it asks the platform's `POST /plugin/v1/ssl/certificate`, with the installation token where
 * {@see PlatformConnection::ssl_certificate()} trusts it (not a possible copy, no reconnect pending) and anonymously
 * otherwise. **The plugin decides**: the panel only reports the expiry date and, for the installation's own connected
 * domain, whether it renews the certificate.
 *
 * - **Each reminder once per certificate.** The memory is {@see self::OPTION}: the expiry date and the reminders sent
 *   for it. A renewed certificate has a new date, which starts over. A reminder is remembered only after its send went
 *   out (not while the alert limit would drop it), so the next day tries again; a check first made inside 3 days sends
 *   the 3-day reminder alone.
 * - **Silent on failure.** An unreachable panel, an answer without a usable date or an address the platform
 *   cannot check (a bare name, an IP address, a development suffix, an `http` site) is logged by class at most and
 *   changes nothing; a failed call gives the network's turn back so another blog's tick may try the same day.
 * - A switched-off event costs one read of the settings option.
 * - On a network only the network's own address is checked, not each subsite's custom domain.
 */
final class SslExpiryWatch {

	/** The daily cron hook. */
	public const HOOK = DURABL_PREFIX . 'site_ssl_check';

	/**
	 * The certificate's reminders sent: `array{expires_at:string, sent:int[], notified_at:string}`. Network-scoped,
	 * never autoloaded. (An earlier build's state without `sent` counts as the 14-day reminder.)
	 */
	public const OPTION = DURABL_PREFIX . 'notify_ssl_state';

	/** Days before the expiry a reminder goes out, furthest first. */
	public const REMINDER_DAYS = array( 14, 3 );

	/** How long one network turn suppresses the next one: a little under the daily cadence. */
	public const WINDOW = 20 * HOUR_IN_SECONDS;

	/** Names no certificate authority issues for, whatever the address looks like. */
	private const UNCHECKABLE_SUFFIXES = array( '.local', '.localhost', '.test', '.invalid', '.example', '.internal' );

	/** @var PlatformConnection */
	private $platform;
	/** @var NotificationDispatcher */
	private $notifications;
	/** @var AlertLimiter */
	private $limiter;
	/** @var SiteState */
	private $state;

	public function __construct( PlatformConnection $platform, NotificationDispatcher $notifications, AlertLimiter $limiter, SiteState $state ) {
		$this->platform      = $platform;
		$this->notifications = $notifications;
		$this->limiter       = $limiter;
		$this->state         = $state;
	}

	/** Book the daily check, once per blog. */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/** Clear the daily check. */
	public static function unschedule(): void {
		Cron::unschedule_hook( self::HOOK );
	}

	/**
	 * The job's body.
	 *
	 * @return bool Whether the check had an answer (or nothing to ask): false asks the caller to give the network's
	 *              turn back.
	 */
	public function run(): bool {
		if ( ! EventSettings::is_enabled( EventCatalogue::SITE_SSL_EXPIRING ) || SiteState::S3 !== $this->state->current() ) {
			return true;
		}

		$host = self::host();
		if ( '' === $host ) {
			return true;
		}

		try {
			$certificate = $this->platform->ssl_certificate( $host );
		} catch ( \Throwable $throwable ) {
			Logger::log_warning( '[messages] The certificate check could not be made.', array( 'error' => get_class( $throwable ) ) );

			return false;
		}

		$expires = strtotime( (string) ( $certificate['expires_at'] ?? '' ) );
		if ( false === $expires || $expires <= 0 ) {
			return false;
		}

		$days_left = (int) ceil( ( $expires - time() ) / DAY_IN_SECONDS );
		$reminder  = self::reminder( $days_left );
		if ( null === $reminder ) {
			return true;
		}

		$expires_at = gmdate( 'Y-m-d H:i:s', $expires );
		$sent       = self::sent( $expires_at );
		if ( in_array( $reminder, $sent, true ) ) {
			return true;
		}
		if ( ! $this->limiter->would_allow( EventCatalogue::SITE_SSL_EXPIRING ) ) {
			return true;
		}

		$data = array(
			'domain'     => $host,
			'expires_at' => $expires_at,
			'days_left'  => $days_left,
			'issuer'     => is_string( $certificate['issuer'] ?? null ) ? $certificate['issuer'] : '',
		);
		// The panel says whether it renews the certificate only for a domain it serves.
		if ( is_bool( $certificate['auto_renewal'] ?? null ) ) {
			$data['auto_renewal'] = $certificate['auto_renewal'];
		}

		$result = $this->notifications->dispatch( new NotificationEvent( EventCatalogue::SITE_SSL_EXPIRING, $data ) );

		// Remembered only once the mail went out: a failed or dropped send is tried again at the next run.
		if ( null !== $result && $result->is_sent() ) {
			$sent[] = $reminder;
			NetworkOptions::update(
				self::OPTION,
				array(
					'expires_at'  => $expires_at,
					'sent'        => $sent,
					'notified_at' => gmdate( 'Y-m-d H:i:s' ),
				),
				false
			);
		}

		return true;
	}

	/**
	 * The reminder due with `$days_left` days to go (the closest one reached), or null before the first.
	 */
	public static function reminder( int $days_left ): ?int {
		$due = null;
		foreach ( self::REMINDER_DAYS as $days ) {
			if ( $days_left <= $days ) {
				$due = $days;
			}
		}

		return $due;
	}

	/**
	 * The reminders already sent for the certificate expiring at `$expires_at`: none for another certificate.
	 *
	 * @return int[]
	 */
	private static function sent( string $expires_at ): array {
		$state = NetworkOptions::get( self::OPTION, array() );
		if ( ! is_array( $state ) || ( $state['expires_at'] ?? '' ) !== $expires_at ) {
			return array();
		}
		if ( ! isset( $state['sent'] ) ) {
			return array( self::REMINDER_DAYS[0] );
		}

		return array_values( array_map( 'intval', (array) $state['sent'] ) );
	}

	/**
	 * The host to ask about: the network's own, when the site is served over HTTPS under a name a certificate
	 * authority can issue for. Empty otherwise.
	 *
	 * The network's home is asked about only on a host and port the site has saved
	 * ({@see OriginAuth::url_has_saved_host()}): `WP_HOME` may be built from the request's `Host` header,
	 * and the certificate of a host a visitor named is not the site's. Without a saved one nothing is asked.
	 * The saved host is the main site's, whichever blog's cron tick took the network's turn: a subsite on
	 * a host of its own has saved that host, not the network's.
	 */
	public static function host(): string {
		$url = ScanSites::within(
			ScanSites::main_site_id(),
			static function (): string {
				return OriginAuth::saved_host_url( (string) network_home_url() );
			}
		);
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return '';
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host || false === strpos( $host, '.' ) || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		foreach ( self::UNCHECKABLE_SUFFIXES as $suffix ) {
			if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return '';
			}
		}

		return $host;
	}
}
