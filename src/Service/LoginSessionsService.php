<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\ActionLog\AuthEvents;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\LoginSecurity\ManagedAccount;
use Durabl\Plugin\LoginSecurity\NetworkAccounts;
use Durabl\Plugin\LoginSecurity\SessionActivity;
use Durabl\Plugin\LoginSecurity\SessionStore;
use Durabl\Plugin\Repository\LoginSessionsRepository;
use Durabl\Plugin\Tools\BackgroundStep;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security → Activity → Logged-in users: every open WordPress session of the
 * current network's accounts ({@see NetworkAccounts}; every account of an installation
 * with one network), one row per session, the most recently active first, and the
 * administrator's action of ending one of them.
 *
 * A session is named to the client by its account and its verifier
 * ({@see SessionStore}), never by its token. Only the accounts that hold a stored session
 * are read: at most {@see self::MAX_ACCOUNTS} of those with a live session are listed, and
 * one listing reads at most {@see self::MAX_ROWS} stored records within the time budget
 * of one background step; a page loads its own accounts only (`cache_users()`).
 */
class LoginSessionsService {

	/**
	 * Accounts with a live session listed at most; past it the answer is marked
	 * `truncated`. An account whose sessions have all expired is not counted: core
	 * keeps that record until the account signs in again.
	 */
	public const MAX_ACCOUNTS = 10000;

	/**
	 * Stored session records one listing reads at most, live or not; past it the answer is
	 * marked `truncated`. Core keeps the record of an account whose sessions have all
	 * expired, so on a large site most of them can be of that kind, and each one read is
	 * unserialized.
	 */
	public const MAX_ROWS = 50000;

	/** Session rows one statement reads. */
	private const CHUNK = 500;

	/** Accounts with a live session one Log out all users batch reaches at most. */
	private const END_BATCH_ACCOUNTS = 500;

	/**
	 * Session rows one Log out all users batch reads at most, so a long run of accounts
	 * whose sessions have all expired is crossed in bounded steps too.
	 */
	private const END_BATCH_ROWS = 5000;

	/** Activity rows one hourly sweep reads at most; the next sweep reads on from there. */
	private const SWEEP_MAX_ROWS = 10000;

	/** Where the activity sweep reads on from: the last `umeta_id` it read, 0 to start over. */
	private const OPTION_SWEEP_CURSOR = DURABL_PREFIX . 'session_activity_sweep_cursor';

	/** The `ua` a session keeps is the browser's whole header; the parser reads this much. */
	private const MAX_USER_AGENT_CHARS = 500;

	/** @var LoginSessionsRepository */
	private $repository;

	public function __construct( LoginSessionsRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * One page of open sessions, in the plugin's pagination envelope, plus `supported`
	 * (false while another plugin manages sessions, with no rows) and `truncated`
	 * (true when the listing stopped before the last stored record: at
	 * {@see self::MAX_ACCOUNTS} accounts with a live session, {@see self::MAX_ROWS} records
	 * or the time budget). `null` when a query failed, so the screen does not read it as
	 * "nobody is signed in".
	 *
	 * @return array{data: array<int, array<string, mixed>>, total: int, pages: int, page: int, per_page: int, supported: bool, truncated: bool}|null
	 */
	public function page( int $page, int $per_page, \WP_User $actor ): ?array {
		$page     = max( 1, $page );
		$per_page = max( 1, $per_page );

		if ( ! SessionStore::supported() ) {
			return self::envelope( array(), 0, $page, $per_page, false, false );
		}

		$scanned = $this->sessions();
		if ( null === $scanned ) {
			return null;
		}

		$current  = SessionStore::verifier( (string) wp_get_session_token() );
		$now      = time();
		$sessions = $scanned['sessions'];
		foreach ( $sessions as $i => $session ) {
			// The request reading the list is the current session's activity.
			if ( $session['user_id'] === (int) $actor->ID && '' !== $current && $session['verifier'] === $current ) {
				$sessions[ $i ]['current']     = true;
				$sessions[ $i ]['last_active'] = $now;
			}
		}

		usort(
			$sessions,
			static function ( array $a, array $b ): int {
				return array( $b['last_active'], $b['login'], $a['user_id'], $a['verifier'] )
					<=> array( $a['last_active'], $a['login'], $b['user_id'], $b['verifier'] );
			}
		);

		// A page past the end is empty. Checked before multiplying: a huge page number
		// would overflow the offset to a float, which `array_slice()` refuses.
		$total = count( $sessions );
		$slice = $page > (int) ceil( $total / $per_page ) ? array() : array_slice( $sessions, ( $page - 1 ) * $per_page, $per_page );

		return self::envelope( $this->rows( $slice, $actor ), $total, $page, $per_page, true, $scanned['truncated'] );
	}

	/**
	 * Ends one session of an account.
	 *
	 * The administrator's own current session is refused — signing out is how that one
	 * ends. Their other sessions may be ended; another account's only where
	 * {@see ManagedAccount::manages()} allows acting on that account and, on an
	 * installation with several networks, the account belongs to this one
	 * ({@see NetworkAccounts}).
	 *
	 * @return array{ended: bool}|\WP_Error
	 */
	public function end( \WP_User $target, string $verifier, \WP_User $actor ) {
		if ( ! SessionStore::supported() ) {
			return ApiError::precondition(
				'login_sessions_unsupported',
				__( 'Sessions on this site are managed by another plugin, so they cannot be ended here', 'durabl' )
			);
		}

		// An account of another network is not listed here, nor ended from here.
		if ( ! self::may_end( $actor, $target, $verifier ) || ! NetworkAccounts::belongs( (int) $target->ID ) ) {
			return (int) $actor->ID === (int) $target->ID
				? ApiError::permission(
					'login_session_current',
					__( 'You cannot end the session you are using. Log out instead.', 'durabl' )
				)
				: ApiError::permission(
					'login_session_forbidden',
					__( 'You do not have permission to end the sessions of this account', 'durabl' )
				);
		}

		if ( ! SessionStore::end( (int) $target->ID, $verifier ) ) {
			return ApiError::not_found( 'login_session_not_found', __( 'This session has already ended', 'durabl' ) );
		}

		do_action( AuthEvents::HOOK, AuthEvents::SESSION_ENDED, $target, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return array( 'ended' => true );
	}

	/**
	 * One batch of Logged-in users → Log out all users: ends the sessions of the accounts
	 * stored after the `session_tokens` row `$after`, except the caller's current one,
	 * and answers the row to continue from in `next` (`null` once every account has been
	 * reached). The client calls again until `next` is `null`, so the run reaches every
	 * account however many there are, while one request does a bounded amount of work:
	 * at most {@see self::END_BATCH_ACCOUNTS} accounts with a live session and
	 * {@see self::END_BATCH_ROWS} rows, within the time budget of one background step.
	 *
	 * The caller's other sessions end; another account's end only where
	 * {@see ManagedAccount::manages()} allows acting on it, and the rest are counted in
	 * `skipped`. Sessions end through the public `WP_Session_Tokens` API, so the end is
	 * the manager's own write, and the accounts' activity entries go with them. Each
	 * batch that reached an account records its own audit-log event, so a run cut short
	 * still has an entry for what it ended.
	 *
	 * @return array{ended_sessions: int, accounts: int, skipped: int, next: int|null}|\WP_Error|null `null` when a query failed before this batch ended anything.
	 */
	public function end_all( \WP_User $actor, int $after = 0 ) {
		if ( ! SessionStore::supported() ) {
			return ApiError::precondition(
				'login_sessions_unsupported',
				__( 'Sessions on this site are managed by another plugin, so they cannot be ended here', 'durabl' )
			);
		}

		// A batch the browser stops waiting for still finishes and records what it ended.
		ignore_user_abort( true );

		$deadline = microtime( true ) + BackgroundStep::budget();
		$token    = (string) wp_get_session_token();
		$current  = SessionStore::verifier( $token );
		$next     = max( 0, $after );
		$read     = 0;
		$ended    = 0;
		$reached  = 0;
		$skipped  = 0;
		$seen     = array();
		$done     = false;

		while ( ! $done ) {
			$rows = $this->repository->rows_after( $next, self::CHUNK );
			if ( null === $rows ) {
				if ( 0 === $reached + $skipped ) {
					return null;
				}
				// What this batch ended is kept and recorded; the next call reads on from here.
				break;
			}

			$read += count( $rows );
			$done  = self::CHUNK !== count( $rows );

			$held = array();
			foreach ( $rows as $row ) {
				// Core reads the first row of a key; a duplicate is never used.
				if ( isset( $seen[ $row['user_id'] ] ) ) {
					continue;
				}
				$seen[ $row['user_id'] ] = true;

				$live = SessionStore::live( $row['value'] );
				if ( array() !== $live ) {
					$held[ $row['id'] ] = array( $row['user_id'], array_map( 'strval', array_keys( $live ) ) );
				}
			}
			// Another network's accounts are not this administrator's to sign out.
			$members = array_flip( NetworkAccounts::of_network( array_values( array_unique( array_column( $held, 0 ) ) ) ) );
			cache_users( array_keys( $members ) );

			foreach ( $rows as $row ) {
				if ( $reached + $skipped >= self::END_BATCH_ACCOUNTS || microtime( true ) >= $deadline ) {
					$done = false;
					break 2;
				}
				$next = $row['id'];
				if ( ! isset( $held[ $row['id'] ], $members[ $held[ $row['id'] ][0] ] ) ) {
					continue;
				}

				list( $user_id, $verifiers ) = $held[ $row['id'] ];
				$user                        = get_userdata( $user_id );
				if ( ! $user instanceof \WP_User ) {
					// The sessions of a deleted account sign nobody in.
					continue;
				}

				if ( (int) $actor->ID === $user_id ) {
					$others = array_values( array_diff( $verifiers, array( $current ) ) );
					if ( array() === $others ) {
						continue;
					}
					if ( '' === $token ) {
						\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
						SessionActivity::forget_all( $user_id );
					} else {
						\WP_Session_Tokens::get_instance( $user_id )->destroy_others( $token );
						SessionActivity::forget_all( $user_id, $current );
					}
					$ended += count( $others );
					++$reached;
					continue;
				}

				if ( ! ManagedAccount::manages( $actor, $user ) ) {
					++$skipped;
					continue;
				}

				\WP_Session_Tokens::get_instance( $user_id )->destroy_all();
				SessionActivity::forget_all( $user_id );
				$ended += count( $verifiers );
				++$reached;
			}

			if ( ! $done && $read >= self::END_BATCH_ROWS ) {
				break;
			}
		}

		$result = array(
			'ended_sessions' => $ended,
			'accounts'       => $reached,
			'skipped'        => $skipped,
		);

		if ( $reached + $skipped > 0 ) {
			do_action( AuthEvents::HOOK, AuthEvents::ALL_SESSIONS_ENDED, $actor, $result ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}

		$result['next'] = $done ? null : $next;

		return $result;
	}

	/**
	 * The hourly sweep of the activity entries ({@see SessionActivity}) whose sessions are
	 * no longer live — ended without the plugin (another device's "Log Out Everywhere
	 * Else", a password change) or expired — so the IP address and last-active time of a
	 * session do not outlive it when the account never signs in again. Runs on the hourly
	 * login-attempts purge event, once per network per hour. It reads at most
	 * {@see self::SWEEP_MAX_ROWS} accounts per run, in `umeta_id` order, and the next run
	 * reads on from where it stopped, so every account is reached in turn.
	 *
	 * While another plugin manages sessions ({@see SessionStore::supported()} is false),
	 * the live sessions cannot be read and nothing new is recorded, so the entries this
	 * run reads are deleted whole.
	 */
	public function sweep_activity(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_SESSION_ACTIVITY_SWEEP,
			HOUR_IN_SECONDS - 5 * MINUTE_IN_SECONDS,
			function (): void {
				$supported = SessionStore::supported();
				$after     = (int) NetworkOptions::get( self::OPTION_SWEEP_CURSOR, 0 );
				for ( $read = 0; $read < self::SWEEP_MAX_ROWS; $read += self::CHUNK ) {
					$rows = $this->repository->rows_after( $after, self::CHUNK, SessionActivity::META_KEY );
					if ( null === $rows ) {
						// The repository has logged the cause; the next run starts here again.
						return;
					}

					$sessions = ! $supported || array() === $rows ? array() : $this->repository->sessions_of( array_column( $rows, 'user_id' ) );
					if ( null === $sessions ) {
						return;
					}

					foreach ( $rows as $row ) {
						$after = $row['id'];
						// Pruning needs the live sessions, which only core's manager lets this read.
						if ( ! $supported ) {
							delete_user_meta( $row['user_id'], SessionActivity::META_KEY );
							continue;
						}

						$ended = array_diff_key( SessionActivity::entries( $row['value'] ), SessionStore::live( $sessions[ $row['user_id'] ] ?? '' ) );
						if ( array() !== $ended ) {
							SessionActivity::prune( $row['user_id'] );
						}
					}

					if ( self::CHUNK !== count( $rows ) ) {
						$after = 0;
						break;
					}
				}

				NetworkOptions::update( self::OPTION_SWEEP_CURSOR, $after );
			}
		);
	}

	/**
	 * Whether `$actor` may end the session `$verifier` of `$target` — what a row's
	 * `can_manage` says and the route enforces.
	 */
	private static function may_end( \WP_User $actor, \WP_User $target, string $verifier ): bool {
		if ( (int) $actor->ID <= 0 ) {
			return false;
		}

		if ( (int) $actor->ID === (int) $target->ID ) {
			$current = SessionStore::verifier( (string) wp_get_session_token() );

			return '' !== $verifier && $verifier !== $current;
		}

		return ManagedAccount::manages( $actor, $target );
	}

	/**
	 * Every live session of the accounts holding one, compact: what a row needs before
	 * its account is loaded, with the activity {@see SessionActivity} recorded for it.
	 * The read stops at {@see self::MAX_ACCOUNTS} accounts with a live session,
	 * {@see self::MAX_ROWS} records or the time budget of one background step, and then
	 * says `truncated`. `null` when a query failed.
	 *
	 * @return array{sessions: array<int, array<string, mixed>>, truncated: bool}|null
	 */
	private function sessions(): ?array {
		$sessions  = array();
		$seen      = array();
		$listed    = array();
		$after     = 0;
		$truncated = false;
		$scanned   = 0;
		$deadline  = microtime( true ) + BackgroundStep::budget();

		do {
			$rows = $this->repository->rows_after( $after, self::CHUNK );
			if ( null === $rows ) {
				return null;
			}

			$read     = count( $rows );
			$scanned += $read;

			$held = array();
			foreach ( $rows as $row ) {
				// Core reads the first row of a key; a duplicate is never used.
				if ( isset( $seen[ $row['user_id'] ] ) ) {
					continue;
				}
				$seen[ $row['user_id'] ] = true;

				$live = SessionStore::live( $row['value'] );
				if ( array() !== $live ) {
					$held[ $row['user_id'] ] = $live;
				}
			}
			$members = array_flip( NetworkAccounts::of_network( array_keys( $held ) ) );

			foreach ( $rows as $row ) {
				$after = $row['id'];
				if ( ! isset( $held[ $row['user_id'] ], $members[ $row['user_id'] ] ) ) {
					continue;
				}
				if ( count( $listed ) >= self::MAX_ACCOUNTS ) {
					$truncated = true;
					break 2;
				}
				$listed[ $row['user_id'] ] = true;

				foreach ( $held[ $row['user_id'] ] as $verifier => $session ) {
					$sessions[] = array(
						'user_id'  => $row['user_id'],
						'verifier' => $verifier,
						'login'    => (int) ( $session['login'] ?? 0 ),
						'ip'       => self::address( $session['ip'] ?? null ),
						'ua'       => is_string( $session['ua'] ?? null ) ? mb_substr( Utf8::clean( $session['ua'] ), 0, self::MAX_USER_AGENT_CHARS, 'UTF-8' ) : '',
						'current'  => false,
					);
				}
				// A duplicate row of a listed account is not read twice.
				unset( $held[ $row['user_id'] ] );
			}

			if ( self::CHUNK === $read && ( $scanned >= self::MAX_ROWS || microtime( true ) >= $deadline ) ) {
				$truncated = true;
				break;
			}
		} while ( self::CHUNK === $read );

		$activity = array() === $listed ? array() : $this->repository->activity_of( array_keys( $listed ) );
		if ( null === $activity ) {
			return null;
		}

		$entries = array();
		foreach ( $activity as $user_id => $stored ) {
			$entries[ $user_id ] = SessionActivity::entries( $stored );
		}
		foreach ( $sessions as $i => $session ) {
			$entry = $entries[ $session['user_id'] ][ $session['verifier'] ] ?? array();
			// A session without an entry was last seen signing in, from the address core kept.
			$sessions[ $i ]['last_active'] = max( $session['login'], $entry['last_active'] ?? 0 );
			if ( isset( $entry['ip'] ) ) {
				$sessions[ $i ]['ip'] = $entry['ip'];
			}
		}

		return array(
			'sessions'  => $sessions,
			'truncated' => $truncated,
		);
	}

	/**
	 * The page's rows as the route answers them.
	 *
	 * @param array<int, array<string, mixed>> $sessions
	 * @return array<int, array<string, mixed>>
	 */
	private function rows( array $sessions, \WP_User $actor ): array {
		if ( array() === $sessions ) {
			return array();
		}

		cache_users( array_values( array_unique( array_column( $sessions, 'user_id' ) ) ) );
		$names = wp_roles()->get_names();

		$rows = array();
		foreach ( $sessions as $session ) {
			$user = get_userdata( $session['user_id'] );
			$user = $user instanceof \WP_User ? $user : null;

			$rows[] = array(
				'user_id'        => $session['user_id'],
				'verifier'       => $session['verifier'],
				'user'           => null === $user ? null : array(
					// Core stores the name HTML-escaped; the screen escapes what it renders.
					'name'  => wp_specialchars_decode( (string) $user->display_name, ENT_QUOTES ),
					'email' => (string) $user->user_email,
				),
				'role'           => null === $user ? null : LoginSecurityUsersService::role_label( (array) $user->roles, $names ),
				'ip'             => $session['ip'],
				'country'        => '' === $session['ip'] ? '' : LoginAttemptsService::country( GeoIpResolver::country_for( $session['ip'] ) ),
				'device'         => LoginAttemptsService::device( $session['ua'] ),
				'logged_in_at'   => self::iso( $session['login'] ),
				'last_active_at' => self::iso( $session['last_active'] ),
				'current'        => $session['current'],
				'can_manage'     => null !== $user && true !== $session['current'] && self::may_end( $actor, $user, $session['verifier'] ),
			);
		}

		return $rows;
	}

	/**
	 * The address core stored with the session, its `REMOTE_ADDR`: the fallback for a
	 * session without the resolved one ({@see SessionActivity}). `''` for none.
	 *
	 * @param mixed $ip
	 */
	private static function address( $ip ): string {
		return is_string( $ip ) && false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	private static function iso( int $time ): ?string {
		return $time > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $time ) : null;
	}

	/**
	 * The plugin's pagination envelope around one page of rows.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @return array{data: array<int, array<string, mixed>>, total: int, pages: int, page: int, per_page: int, supported: bool, truncated: bool}
	 */
	private static function envelope( array $rows, int $total, int $page, int $per_page, bool $supported, bool $truncated ): array {
		return array(
			'data'      => $rows,
			'total'     => $total,
			'pages'     => (int) ceil( $total / $per_page ),
			'page'      => $page,
			'per_page'  => $per_page,
			'supported' => $supported,
			'truncated' => $truncated,
		);
	}
}
