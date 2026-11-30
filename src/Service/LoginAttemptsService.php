<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\NetworkAccounts;
use Durabl\Plugin\Model\LoginAttempt;
use Durabl\Plugin\Repository\LoginAttemptsRepository;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\UserAgent\UserAgentParser;
use Durabl\Plugin\Tools\Utf8;
use Durabl\Plugin\Waf\LoginLimit\LockoutIndex;

defined( 'ABSPATH' ) || exit;

class LoginAttemptsService {

	public const PURGE_HOOK = DURABL_PREFIX . 'purge_login_attempts';

	public const MAX_AGE_DAYS = 30;

	private const PURGE_BATCH = 5000;

	private const PURGE_MAX_BATCHES = 20;

	/** A distributed attack can outrun the age purge; the table never holds more than this. */
	public const MAX_ROWS = 100000;

	/** `wp_users.user_login`'s width; a failed attempt's name is whatever was typed. */
	private const MAX_USERNAME_CHARS = 60;

	/** The `user_agent` column's width. */
	private const MAX_USER_AGENT_CHARS = 500;

	/** @var LoginAttemptsRepository */
	private $repository;

	public function __construct( LoginAttemptsRepository $repository ) {
		$this->repository = $repository;
	}

	public function record( string $status, string $username, bool $credential_failure = false, string $reason = '' ): void {
		$request = Request::instance();

		$this->repository->insert( $status, self::stored_name( $username ), $request->get_ip(), self::country( $request->get_country() ), self::site(), ActionLogsService::origin(), $credential_failure, $reason, self::stored_user_agent( $request->get_user_agent() ) );

		if ( ActionLogsService::MODE_DISABLED !== ActionLogsService::mode() ) {
			ActionLogsShipper::schedule_soon();
		}
	}

	/**
	 * Whether a failure may contribute shared credential evidence.
	 */
	public static function is_credential_failure( string $error_code, string $ip, bool $vouched, bool $shared ): bool {
		return in_array( $error_code, array( 'incorrect_password', 'invalid_username', 'invalid_email' ), true )
			&& IpUtil::is_public_unicast( $ip )
			&& $vouched
			&& ! $shared;
	}

	/**
	 * The resolved ISO 3166-1 alpha-2 code, or `''` for anything else. The column is
	 * `char(2)`: a malformed lookup result would fail the insert under strict mode, and
	 * that failure is suppressed inside the sign-in, so the attempt would go unrecorded.
	 */
	public static function country( string $code ): string {
		return 1 === preg_match( '/^[A-Z]{2}$/', $code ) ? $code : '';
	}

	/**
	 * The blog the attempt was made on, as `host/path` from its own `home_url()` —
	 * not the `Host` header, which the client sets, and which a path network
	 * shares between every blog.
	 */
	private static function site(): string {
		$url  = wp_parse_url( home_url() );
		$site = ( $url['host'] ?? '' ) . untrailingslashit( $url['path'] ?? '' );

		return (string) substr( $site, 0, 255 );
	}

	/**
	 * A username the way the table holds it — also what a lookup by name has to match.
	 * Core's `sanitize_user()` leaves control characters in a typed name, so they go here.
	 */
	public static function stored_name( string $username ): string {
		return mb_substr( trim( Utf8::bmp( Utf8::clean( $username ) ) ), 0, self::MAX_USERNAME_CHARS, 'UTF-8' );
	}

	/** The User-Agent as the `user_agent` column stores it. */
	public static function stored_user_agent( string $user_agent ): string {
		return mb_substr( Utf8::bmp( Utf8::clean( $user_agent ) ), 0, self::MAX_USER_AGENT_CHARS, 'UTF-8' );
	}

	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::PURGE_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::PURGE_HOOK );
	}

	public function purge_expired(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_LOGIN_ATTEMPTS_PURGE,
			HOUR_IN_SECONDS - 5 * MINUTE_IN_SECONDS,
			function (): void {
				// The active-lockout list holds the same kind of data (an address, a
				// username) and the privacy text promises it the same hourly pass.
				LockoutIndex::prune();

				$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS );

				// A backlog is drained over the next hours rather than in one long run.
				for ( $i = 0; $i < self::PURGE_MAX_BATCHES; $i++ ) {
					$deleted = $this->repository->delete_older_than( $cutoff, self::PURGE_BATCH );
					if ( null === $deleted ) {
						Logger::log_error( '[login_attempts] Age retention query failed.' );
					}
					if ( self::PURGE_BATCH !== $deleted ) {
						break;
					}
				}

				for ( $i = 0; $i < self::PURGE_MAX_BATCHES; $i++ ) {
					$deleted = $this->repository->delete_beyond_newest( self::MAX_ROWS, self::PURGE_BATCH );
					if ( null === $deleted ) {
						Logger::log_error( '[login_attempts] Row cap query failed.' );
					}
					if ( self::PURGE_BATCH !== $deleted ) {
						return;
					}
				}
			}
		);
	}

	/**
	 * One page of `$status` attempts — of every status when it is `null` — newest first,
	 * in the plugin's pagination envelope. `null` when the query failed, so the screen
	 * does not read it as "none yet".
	 *
	 * Each row adds the account the typed name belongs to (`user`, its `role` on this
	 * blog) — `null` for a name no account of this network has — and the `device` its User-Agent
	 * names, `null` for a row recorded without one.
	 *
	 * @return array{data: array<int, array<string, mixed>>, total: int, pages: int, page: int, per_page: int}|null
	 */
	public function list( ?string $status, int $page, int $per_page ): ?array {
		$result = $this->repository->find_page( $status, $page, $per_page );
		if ( null === $result ) {
			return null;
		}

		$accounts = array();
		$ids      = array();
		foreach ( $result['data'] as $attempt ) {
			if ( ! array_key_exists( $attempt->username, $accounts ) ) {
				$accounts[ $attempt->username ] = self::account( $attempt->username );
				if ( null !== $accounts[ $attempt->username ] ) {
					$ids[] = (int) $accounts[ $attempt->username ]->ID;
				}
			}
		}

		// Another network's account is not this administrator's to see: its rows read as a
		// name no account here has.
		$members = array_flip( NetworkAccounts::of_network( array_values( array_unique( $ids ) ) ) );

		$names = wp_roles()->get_names();
		$rows  = array();
		foreach ( $result['data'] as $attempt ) {
			$user = $accounts[ $attempt->username ];
			if ( null !== $user && ! isset( $members[ (int) $user->ID ] ) ) {
				$user = null;
			}

			$rows[] = array_merge(
				$attempt->jsonSerialize(),
				array(
					'user'   => null === $user ? null : array(
						// Core stores the name HTML-escaped; the screen escapes what it renders.
						'name'  => wp_specialchars_decode( (string) $user->display_name, ENT_QUOTES ),
						'email' => (string) $user->user_email,
					),
					'role'   => null === $user ? null : LoginSecurityUsersService::role_label( (array) $user->roles, $names ),
					'device' => self::device( $attempt->user_agent ),
				)
			);
		}

		return array(
			'data'     => $rows,
			'total'    => $result['total'],
			'pages'    => (int) ceil( $result['total'] / max( 1, $per_page ) ),
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * The account a typed name signs in as — by login, then by email, as core's
	 * sign-in form accepts either. `null` when no account has it.
	 */
	private static function account( string $username ): ?\WP_User {
		if ( '' === $username ) {
			return null;
		}

		$user = get_user_by( 'login', $username );
		if ( ! $user instanceof \WP_User && false !== is_email( $username ) ) {
			$user = get_user_by( 'email', $username );
		}

		return $user instanceof \WP_User ? $user : null;
	}

	/**
	 * The browser and operating system a User-Agent names, as the request log buckets
	 * them (`chrome`, `macos`, `unknown` …). `null` for a row recorded without one.
	 *
	 * @return array{browser: string, os: string}|null
	 */
	public static function device( string $user_agent ): ?array {
		if ( '' === $user_agent ) {
			return null;
		}

		$parsed = UserAgentParser::parse( $user_agent );

		return array(
			'browser' => $parsed->browser,
			'os'      => $parsed->os,
		);
	}
}
