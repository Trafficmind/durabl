<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\LoginFailuresConnection;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\LoginAttemptsRepository;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Waf\LoginLimit\LoginLimiter;
use Durabl\Plugin\Waf\LoginLimit\SharedBruteForce;

defined( 'ABSPATH' ) || exit;

/**
 * Shares the IPs behind failed sign-ins with the panel: IP, country, count and
 * first/last time, never the username or the password.
 */
class LoginFailuresReporter {

	public const REPORT_HOOK = DURABL_PREFIX . 'report_login_failures';

	public const OPTION_ENABLED = DURABL_PREFIX . 'login_failures_sharing';

	public const DEFAULT_ENABLED = false;

	/** Id of the last `login_attempts` row already sent. */
	private const OPTION_CURSOR = DURABL_PREFIX . 'login_failures_cursor';

	private const BATCH = 1000;

	/** Tick spacing while the site sends: a failure reaches the panel within about a minute. */
	private const ACTIVE_INTERVAL = MINUTE_IN_SECONDS;

	/** Tick spacing while it cannot send; the chain stays alive, nothing books it again. */
	private const IDLE_INTERVAL = HOUR_IN_SECONDS;

	/** Keep each run within the panel's 30-batches-per-minute installation limit. */
	private const MAX_BATCHES = 25;

	/** @var LoginAttemptsRepository */
	private $repository;
	/** @var LoginFailuresConnection */
	private $connection;

	public function __construct( LoginAttemptsRepository $repository, LoginFailuresConnection $connection ) {
		$this->repository = $repository;
		$this->connection = $connection;
	}

	/** The stored switch; the brute force master switch gates it too. */
	public static function is_enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_ENABLED, self::DEFAULT_ENABLED );
	}

	/**
	 * Switching sharing on moves the cursor past every failure already recorded: rows
	 * are kept whatever the switch says, and those from before the consent must never be
	 * sent. The cursor moves before the switch, so a run in between sends nothing old;
	 * when the last id cannot be read, sharing stays off.
	 *
	 * @param LoginAttemptsRepository|null $attempts Where the last failure id is read; the default repository when null.
	 */
	public static function save_enabled( bool $enabled, ?LoginAttemptsRepository $attempts = null ): void {
		if ( $enabled && ! self::is_enabled() ) {
			$last_id = ( $attempts ?? new LoginAttemptsRepository() )->find_last_failed_id();
			if ( null === $last_id ) {
				return;
			}

			NetworkOptions::update( self::OPTION_CURSOR, $last_id );
		}

		$was_enabled = self::is_enabled();
		NetworkOptions::update( self::OPTION_ENABLED, $enabled ? 1 : 0, false );

		// The same switch takes part in the shared brute-force list: leaving it lifts
		// the lockouts the list alone caused.
		if ( ! $enabled && $was_enabled ) {
			SharedBruteForce::withdraw();
		}

		if ( $enabled && ! $was_enabled ) {
			self::wake();
		}
	}

	/**
	 * Moves the cursor past every failure recorded so far while sharing is on. Called
	 * before brute force protection is switched back on and before the site connects:
	 * failures are recorded while either gate is shut, and none of them may be sent once
	 * it opens. When the last id cannot be read, sharing is switched off instead. With
	 * sharing off there is nothing to do; {@see self::save_enabled()} moves the cursor.
	 *
	 * @param LoginAttemptsRepository|null $attempts Where the last failure id is read; the default repository when null.
	 */
	public static function skip_recorded( ?LoginAttemptsRepository $attempts = null ): void {
		if ( ! self::is_enabled() ) {
			return;
		}

		$last_id = ( $attempts ?? new LoginAttemptsRepository() )->find_last_failed_id();
		if ( null === $last_id ) {
			NetworkOptions::update( self::OPTION_ENABLED, 0, false );
			return;
		}

		NetworkOptions::update( self::OPTION_CURSOR, $last_id );
	}

	public static function schedule(): void {
		$event = Cron::get_scheduled_event( self::REPORT_HOOK );
		if ( false !== $event && isset( $event->schedule ) && 'hourly' === $event->schedule ) {
			Cron::unschedule_hook( self::REPORT_HOOK );
		}

		self::schedule_next_tick( self::may_send() ? self::ACTIVE_INTERVAL : self::IDLE_INTERVAL );
	}

	private static function schedule_next_tick( int $interval ): void {
		if ( false === Cron::get_scheduled_event( self::REPORT_HOOK ) ) {
			wp_schedule_single_event( time() + $interval, self::REPORT_HOOK );
		}
	}

	/** Pulls an idle tick forward, so a site that starts sharing does not wait out the hour. */
	private static function wake(): void {
		$event = Cron::get_scheduled_event( self::REPORT_HOOK );
		if ( false !== $event && isset( $event->timestamp ) && (int) $event->timestamp <= time() + self::ACTIVE_INTERVAL ) {
			return;
		}

		Cron::unschedule_hook( self::REPORT_HOOK );
		self::schedule_next_tick( self::ACTIVE_INTERVAL );
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::REPORT_HOOK );
	}

	public function report(): void {
		$active = self::may_send();
		self::schedule_next_tick( $active ? self::ACTIVE_INTERVAL : self::IDLE_INTERVAL );
		if ( ! $active ) {
			return;
		}

		if ( is_multisite() ) {
			$this->report_locked();
			return;
		}

		NamedLock::with_network(
			'login_failures_report',
			0,
			function (): void {
				$this->report_locked();
			}
		);
	}

	private function report_locked(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_LOGIN_FAILURES_REPORT,
			0,
			function (): void {
				for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
					// Read past this request's cache: sharing, brute force protection or the
					// connection may have been switched off, or sharing back on with the cursor
					// moved, by another request since the last batch.
					NetworkOptions::flush_cache( self::OPTION_ENABLED );
					NetworkOptions::flush_cache( LoginLimiter::OPTION_ENABLED );
					NetworkOptions::flush_cache( InstallationTokenState::OPTION_TOKEN );
					NetworkOptions::flush_cache( self::OPTION_CURSOR );
					if ( ! self::may_send() ) {
						return;
					}

					$rows = $this->repository->find_failed_after( (int) NetworkOptions::get( self::OPTION_CURSOR, 0 ), self::BATCH );
					if ( null === $rows || array() === $rows ) {
						return;
					}

					$failures = self::group_by_ip( $rows );
					if ( array() !== $failures ) {
						try {
							$this->connection->report( $failures );
						} catch ( ApiException $e ) {
							// The cursor stays put, so the next run sends the same rows.
							Logger::log_warning( '[login_failures] Report failed.', array( 'status' => $e->status ) );
							return;
						}
					}

					// Forward only: a cursor moved by save_enabled() during the send stays put.
					NetworkOptions::flush_cache( self::OPTION_CURSOR );
					NetworkOptions::update( self::OPTION_CURSOR, max( (int) NetworkOptions::get( self::OPTION_CURSOR, 0 ), (int) end( $rows )['id'] ) );

					if ( count( $rows ) < self::BATCH ) {
						return;
					}
				}
			}
		);
	}

	/** Every gate sending needs: brute force protection, the sharing switch and a connection. */
	private static function may_send(): bool {
		return LoginLimiter::is_enabled() && self::is_enabled() && AccessGate::connected();
	}

	/**
	 * One entry per public IP, sent as base64 of its packed bytes (4 for IPv4, 16 for
	 * IPv6); private and reserved addresses are left out.
	 *
	 * @param array<int, array{ip: string, country: string, created_at: string, credential_failure: bool}> $rows In id order, which need not be time order.
	 * @return array<int, array{ip: string, country: string, attempts: int, first_seen: string, last_seen: string, credential_last_seen?: string}>
	 */
	private static function group_by_ip( array $rows ): array {
		$failures = array();

		foreach ( $rows as $row ) {
			$ip = $row['ip'];
			if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				continue;
			}

			$time = gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['created_at'] . ' UTC' ) );

			if ( ! isset( $failures[ $ip ] ) ) {
				$failures[ $ip ] = array(
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the wire format: packed address bytes, as Wordfence sends them.
					'ip'         => base64_encode( (string) inet_pton( $ip ) ),
					'country'    => $row['country'],
					'attempts'   => 0,
					'first_seen' => $time,
					'last_seen'  => $time,
				);
			}

			++$failures[ $ip ]['attempts'];
			$failures[ $ip ]['first_seen'] = min( $failures[ $ip ]['first_seen'], $time );
			$failures[ $ip ]['last_seen']  = max( $failures[ $ip ]['last_seen'], $time );
			if ( '' !== $row['country'] ) {
				$failures[ $ip ]['country'] = $row['country'];
			}
			if ( ! empty( $row['credential_failure'] ) ) {
				$failures[ $ip ]['credential_last_seen'] = max( $failures[ $ip ]['credential_last_seen'] ?? '', $time );
			}
		}

		return array_values( $failures );
	}
}
