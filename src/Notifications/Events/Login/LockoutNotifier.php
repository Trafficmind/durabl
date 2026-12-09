<?php

namespace Durabl\Plugin\Notifications\Events\Login;

use Durabl\Plugin\Container;
use Durabl\Plugin\Notifications\Events\AlertLimiter;
use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Notifications\Report\ReportFormat;
use Durabl\Plugin\Repository\LoginAttemptsRepository;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;
use Durabl\Plugin\Waf\LoginLimit\LoginLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * `login.ip_locked_out`: an address reached the failed sign-in limit.
 *
 * Source is {@see LoginLimiter::LOCKOUT_HOOK}, fired once per lockout on the attempt that locked
 * (never on the refusals after it), outside the limiter's lock. It runs on the sign-in form, so
 * the email waits for the end of the request. A flood of locked addresses is bounded by the alert
 * limit, which is asked before anything is queued. The proxied-domain case needs nothing: the
 * limiter stays on behind the edge.
 *
 * `username` is the last name tried, and only when it names an account: what the limiter keeps can be
 * a password typed into the wrong field, and the email and the panel must never carry one.
 *
 * `attempts` includes the attempt that locked. A lock installed by a failed sign-in fires inside
 * `wp_login_failed` (the limiter's callback, priority 10), before that attempt's row is written
 * (`Plugin::record_login_failure()`, priority 20). Such a lockout is kept until this hook's last
 * subscribers run ({@see self::flush_pending()}) and its history is read only then; a lock installed
 * anywhere else (a password reset request) is built at once.
 */
final class LockoutNotifier {

	/** @var AlertLimiter|null */
	private static $limiter;

	/**
	 * Lockouts raised inside `wp_login_failed`, each its address and the facts known when it locked.
	 *
	 * @var array<int,array{0:string,1:array<string,mixed>}>
	 */
	private static $pending = array();

	public static function register(): void {
		add_action( LoginLimiter::LOCKOUT_HOOK, array( self::class, 'on_lockout' ), 20, 4 );
		add_action( 'wp_login_failed', array( self::class, 'flush_pending' ), PHP_INT_MAX - 1, 0 );
	}

	/**
	 * `LOCKOUT_HOOK`.
	 *
	 * @param mixed $ip       The client address.
	 * @param mixed $reason   One of `LoginLimiter::REASON_*`.
	 * @param mixed $lockout  Seconds the lock lasts.
	 * @param mixed $username The name as entered, clipped.
	 */
	public static function on_lockout( $ip = '', $reason = '', $lockout = 0, $username = '' ): void {
		if ( ! is_string( $ip ) || ! EventSettings::is_enabled( EventCatalogue::LOGIN_IP_LOCKED_OUT ) ) {
			return;
		}
		if ( ! self::limiter()->would_allow( EventCatalogue::LOGIN_IP_LOCKED_OUT ) ) {
			return;
		}

		$reason = is_string( $reason ) ? $reason : '';
		$data   = array(
			'ip'               => LoginEventFacts::ip( $ip ),
			'reason'           => $reason,
			'username'         => self::account_name( $username ),
			'duration_minutes' => max( 1, (int) ceil( (int) $lockout / MINUTE_IN_SECONDS ) ),
			'occurred_at'      => LoginEventFacts::now(),
		);
		// Looked up on the real address; the anonymised one names no country or network reliably.
		$country = GeoIpResolver::country_for( $ip );
		if ( '' !== $country ) {
			$data['country'] = strtoupper( $country );
		}
		$network = ReportFormat::network( $ip );
		if ( '' !== $network ) {
			$data['network'] = $network;
		}
		// The limit that was reached, for "20 failed sign-ins in 4 hours"; the other reasons lock at once.
		if ( LoginLimiter::REASON_FAILURES === $reason || LoginLimiter::REASON_RESETS === $reason ) {
			$data['limit']          = LoginLimiter::REASON_FAILURES === $reason ? LoginLimiter::max_attempts() : LoginLimiter::max_resets();
			$data['window_seconds'] = LoginLimiter::count_window_minutes() * MINUTE_IN_SECONDS;
		}

		if ( doing_action( 'wp_login_failed' ) ) {
			self::$pending[] = array( $ip, $data );

			return;
		}
		self::queue( $ip, $data );
	}

	/**
	 * `wp_login_failed`, after every other subscriber but the last: queue the lockouts this failure
	 * raised, now that its row is written.
	 */
	public static function flush_pending(): void {
		$pending       = self::$pending;
		self::$pending = array();

		foreach ( $pending as $lockout ) {
			self::queue( $lockout[0], $lockout[1] );
		}
	}

	/**
	 * Queue the event with the address's failed sign-ins as they are now.
	 *
	 * @param string               $ip   The client address.
	 * @param array<string,mixed> $data The facts known when the address was locked.
	 */
	private static function queue( string $ip, array $data ): void {
		$attempts = self::attempts( $ip );
		if ( array() !== $attempts ) {
			$data['attempts'] = $attempts;
		}

		DeferredDispatch::queue( ( new NotificationEvent( EventCatalogue::LOGIN_IP_LOCKED_OUT, $data ) )->with_addresses( array( '' => $ip ) ) );
	}

	/**
	 * Failed sign-ins from the address in the last 24 hours, one row per account. Names that
	 * are no account are aggregated in one last row without their raw text: it can be a
	 * mistyped password.
	 *
	 * @return array<int,array{username?:string,attempts:int,user_exists:bool,last_attempt:string}>
	 */
	private static function attempts( string $ip ): array {
		$now      = time();
		$rows     = ( new Container() )->make( LoginAttemptsRepository::class )->failed_by_username_for_ip(
			$ip,
			gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', $now ),
			50
		);
		$accounts = array();
		$other    = array(
			'attempts'     => 0,
			'user_exists'  => false,
			'last_attempt' => '',
		);

		foreach ( (array) $rows as $row ) {
			$login    = self::account_name( $row['username'] ?? '' );
			$attempts = (int) ( $row['attempts'] ?? 0 );
			$last     = (string) ( $row['last_attempt'] ?? '' );
			if ( '' === $login ) {
				$other['attempts']    += $attempts;
				$other['last_attempt'] = max( $other['last_attempt'], $last );
				continue;
			}
			if ( ! isset( $accounts[ $login ] ) ) {
				$accounts[ $login ] = array(
					'username'     => $login,
					'attempts'     => 0,
					'user_exists'  => true,
					'last_attempt' => '',
				);
			}
			$accounts[ $login ]['attempts']    += $attempts;
			$accounts[ $login ]['last_attempt'] = max( $accounts[ $login ]['last_attempt'], $last );
		}

		usort(
			$accounts,
			static function ( array $a, array $b ): int {
				$order = $b['attempts'] <=> $a['attempts'];

				return 0 !== $order ? $order : strcmp( $b['last_attempt'], $a['last_attempt'] );
			}
		);
		if ( $other['attempts'] <= 0 ) {
			return array_slice( $accounts, 0, 10 );
		}
		$out   = array_slice( $accounts, 0, 9 );
		$out[] = $other;

		return $out;
	}

	/**
	 * The name tried when an account carries it (as its login, or as its email at sign-in), else ''.
	 *
	 * @param mixed $username The name as entered, clipped.
	 */
	private static function account_name( $username ): string {
		if ( ! is_string( $username ) || '' === $username ) {
			return '';
		}
		$account = get_user_by( 'login', $username );
		if ( ! $account instanceof \WP_User && false !== strpos( $username, '@' ) ) {
			$account = get_user_by( 'email', $username );
		}

		return $account instanceof \WP_User ? LoginEventFacts::login( $account ) : '';
	}

	/** Replace the alert limiter and forget the pending lockouts. For tests. */
	public static function use_limiter_for_tests( ?AlertLimiter $limiter ): void {
		self::$limiter = $limiter;
		self::$pending = array();
	}

	private static function limiter(): AlertLimiter {
		if ( null === self::$limiter ) {
			self::$limiter = ( new Container() )->make( AlertLimiter::class );
		}

		return self::$limiter;
	}
}
