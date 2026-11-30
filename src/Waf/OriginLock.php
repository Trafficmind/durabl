<?php

namespace Durabl\Plugin\Waf;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\OriginAuthKeys;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Cron\Heartbeat;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Service\DomainSettingsService;
use Durabl\Plugin\Tools\LoopbackDetector;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Refuses requests that reached this server without passing through the
 * Trafficmind edge, told apart by the edge's TM-Origin-Auth signature.
 *
 * Only active while the domain is served through the edge and the zone's keys
 * are here; anything else leaves the site open. Defining
 * DURABL_ORIGIN_LOCK_DISABLED in wp-config.php switches it off.
 */
final class OriginLock {

	public const OPTION_ENABLED = DURABL_PREFIX . 'origin_lock_enabled';

	public const DEFAULT_ENABLED = false;

	public const DISABLE_CONSTANT = 'DURABL_ORIGIN_LOCK_DISABLED';

	public static function enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_ENABLED, self::DEFAULT_ENABLED );
	}

	public static function set_enabled( bool $enabled ): void {
		NetworkOptions::update( self::OPTION_ENABLED, $enabled, true );
	}

	/** Seed the switch, autoloaded, so the request path never pays a SELECT for it. */
	public static function create_defaults(): void {
		// Read first: claim() takes a network lock, and the row is almost always there.
		if ( null === NetworkOptions::get( self::OPTION_ENABLED, null ) ) {
			NetworkOptions::claim( self::OPTION_ENABLED, self::DEFAULT_ENABLED, true );
		}
	}

	/**
	 * Why the lock cannot be switched on from this request, or null when it can.
	 * The request asking is the admin's own, through the edge, so its signature is
	 * the live proof that edge traffic will pass.
	 */
	public static function refusal(): ?string {
		$reason = self::precondition_failure( true );
		if ( null !== $reason ) {
			return $reason;
		}

		$verdict = OriginAuth::verify_current_request();

		return OriginAuth::VALID === $verdict ? null : $verdict;
	}

	/** Why a switched-on lock is not checking requests, or null when it is. */
	public static function inactive_reason(): ?string {
		return self::enabled() ? self::precondition_failure( false ) : null;
	}

	/** Whether requests are being checked right now. */
	public static function active(): bool {
		// The switch first: one primed read, and nothing else is read while it is off.
		return self::enabled() && null === self::precondition_failure( false );
	}

	/**
	 * Switching on needs the edge to serve this blog's host, proven. Staying on needs
	 * only that it is not known to be unserved: a blog that has not computed its own
	 * status yet — a subsite created after the switch, or one whose host just
	 * changed — is checked too. Leaving it open put a whole blog of the network
	 * outside the lock, and the shared users table with it. The refusals keep its
	 * WP-Cron running, which computes the status ({@see self::keep_cron_running()}).
	 */
	private static function precondition_failure( bool $switching_on ): ?string {
		if ( defined( self::DISABLE_CONSTANT ) && constant( self::DISABLE_CONSTANT ) ) {
			return 'disabled_in_config';
		}
		$served = $switching_on
			? AccessGate::domain_proxied()
			: in_array( self::staying_status(), array( DomainState::STATUS_ASSIGNED, DomainState::STATUS_CHECKING ), true );
		if ( ! $served ) {
			return 'not_proxied';
		}
		if ( array() === OriginAuthKeys::keys() ) {
			return 'no_keys';
		}

		return null;
	}

	/**
	 * The assignment status a switched-on lock stays on by. While the panel rejects the
	 * token every entitlement reads as absent ({@see FeaturesState::has_feature_current()}),
	 * so {@see DomainState::status()} answers `not_registered`. Deciding by it would open
	 * the origin to direct traffic until a reconnect, on every locked site at once when
	 * the 401 comes from a panel incident. The lock decides by the stored entitlements,
	 * zone and status instead, as it did before the token was rejected;
	 * {@see DomainSettingsService::refresh_assignment_status()} keeps the status meanwhile.
	 */
	private static function staying_status(): string {
		if ( ! InstallationTokenState::reconnect_required() ) {
			return DomainState::status();
		}
		if ( ! AccessGate::connected() || ! FeaturesState::has_stored_feature( FeaturesState::EDGE ) || '' === DomainState::zone_id() ) {
			return DomainState::STATUS_NOT_REGISTERED;
		}

		$stored = (string) get_option( DomainState::OPTION_STATUS, '' );
		return '' !== $stored ? $stored : DomainState::STATUS_CHECKING;
	}

	public static function inspect(): void {
		if ( self::should_block() ) {
			self::keep_cron_running();
			self::deny();
		}
	}

	public static function should_block(): bool {
		if ( ! self::active() || self::exempt() ) {
			return false;
		}

		// Only valid passes. future is blocked too: OriginAuth::FUTURE_WINDOW already
		// absorbs clock skew, and past it a header could be minted to stay replayable
		// for as far ahead as its t reaches.
		$verdict = OriginAuth::verify_current_request();
		if ( OriginAuth::VALID === $verdict ) {
			return false;
		}

		if ( OriginAuth::BAD_SIGNATURE === $verdict || OriginAuth::UNKNOWN_KID === $verdict ) {
			self::refresh_keys();
		}

		// Last two, as they read the body or the users table: the panel's signed
		// webhooks must get through even when the edge does not, e.g. to report the
		// domain is no longer proxied, and so must the administrator who can switch
		// this lock off.
		return ! WafExemptions::is_webhook_request( Request::instance() ) && ! self::is_network_admin_request();
	}

	// A kid the edge signs with that is not here, or one whose signature does not
	// verify, is what keys out of step look like: the panel reissued a kid with a new
	// secret, or rotated. It only sends keys when the kids the heartbeat reports
	// differ from its own, so the plugin asks for the set — and asks now, since every
	// request of the site may be refused until it arrives. Throttled in
	// OriginAuthKeys, so a forged header costs at most one heartbeat per interval.
	private static function refresh_keys(): void {
		if ( ! OriginAuthKeys::request_refresh() ) {
			return;
		}

		Heartbeat::release_network_lease();
		wp_schedule_single_event( time(), Heartbeat::HEARTBEAT_HOOK );
	}

	// A logged-in network administrator (the site administrator on a single site)
	// passes, so a lock the edge cannot satisfy — its copy of the key lost, a
	// health check or a host it does not sign for — can be switched off from the
	// admin rather than only from wp-config.php. They are the one user it was
	// switched on by. Read from the cookie, as WafExemptions does: the user API
	// is not set up at plugins_loaded -10.
	private static function is_network_admin_request(): bool {
		$user_id = wp_validate_auth_cookie( '', 'logged_in' );

		return false !== $user_id && user_can( $user_id, Scope::capability( Scope::NETWORK ) );
	}

	// A refused request exits before wp_loaded, where WordPress spawns WP-Cron. If
	// every request is refused (DNS left the edge, the edge signs with a key not
	// here yet) the heartbeat that would fix it never runs, so spawn it from here.
	// The doing_cron lock keeps this to one spawn a minute.
	//
	// This runs at plugins_loaded, earlier than WordPress expects a spawn: the
	// lock timeout is not defined yet (WordPress defines it later, only if absent,
	// to this same default), and the filter that tags the spawn with X-TM-Cron —
	// what lets it through this lock — is only added at priority 10.
	private static function keep_cron_running(): void {
		DomainSettingsService::schedule_refused_recheck();

		if ( ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) || ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) ) {
			return;
		}

		if ( ! defined( 'WP_CRON_LOCK_TIMEOUT' ) ) {
			define( 'WP_CRON_LOCK_TIMEOUT', MINUTE_IN_SECONDS );
		}
		LoopbackDetector::register_hooks();

		// A blog with no status of its own is refused (precondition_failure()) until
		// its tick computes one; book that tick now rather than in up to an hour.
		DomainSettingsService::schedule_assignment_catch_up();

		Cron::spawn_due_events();
	}

	// The server's own requests: WP-Cron and the plugin's loopbacks are tagged. A
	// loopback peer is not exempt: behind a reverse proxy on this host every direct
	// request arrives from 127.0.0.1, so trusting the address would open the site.
	// A CLI run such as `php wp-cron.php` from a crontab is no HTTP request at all.
	private static function exempt(): bool {
		if ( 'cli' === PHP_SAPI && ! isset( $_SERVER['REQUEST_METHOD'] ) ) {
			return true;
		}

		return WafExemptions::is_self_request();
	}

	private static function deny(): void {
		status_header( 403 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'Forbidden';
		exit;
	}
}
