<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\PendingMessage;
use Durabl\Plugin\QuickActions\PasswordResetMessage;
use Durabl\Plugin\Repository\PendingMessagesRepository;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Waf\LoginLimit\LockoutUnlockMessage;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the emails {@see MessageQueue} queued.
 *
 * A one-shot tick re-booked every {@see self::TICK_INTERVAL} (WordPress has no such
 * interval and the plugin adds no `cron_schedules` filter) and pulled forward to "now"
 * when something is queued. An idle tick costs one indexed read. Booked on every blog
 * like the other network jobs; one network lock lets a single sender run at a time, and
 * it sends as the main site, whichever blog's tick won: the sender address and any SMTP
 * setup are per blog, and the network admin who queued the mail set the main site's.
 *
 * A message is claimed with its attempt already counted, so one that kills the process
 * still runs out of attempts: the next run finds it left `sending` and treats it as a
 * failed attempt. Failed ones are retried after {@see self::RETRY_AFTER}, then given up
 * on with a log line and dropped after {@see self::KEEP_FAILED}.
 */
class MessageSender {

	public const TICK_HOOK = DURABL_PREFIX . 'message_sender';

	private const TICK_INTERVAL = 5 * MINUTE_IN_SECONDS;

	private const LOCK = 'message_sender';

	private const BATCH = 20;

	/** Seconds one run may spend, inside a default 30 s `max_execution_time`. */
	private const BUDGET_SECONDS = 20;

	/** Seconds to wait before attempt 2, 3 and 4; there is no attempt 5. */
	private const RETRY_AFTER = array(
		1 => 5 * MINUTE_IN_SECONDS,
		2 => 15 * MINUTE_IN_SECONDS,
		3 => HOUR_IN_SECONDS,
	);

	private const KEEP_FAILED = 7 * DAY_IN_SECONDS;

	/** @var PendingMessagesRepository */
	private $messages;

	/** @var array<string, QueuedMessage> */
	private $kinds = array();

	public function __construct( PendingMessagesRepository $messages, PasswordResetMessage $password_reset, LockoutUnlockMessage $lockout_unlock ) {
		$this->messages = $messages;

		foreach ( array( $password_reset, $lockout_unlock ) as $kind ) {
			$this->kinds[ $kind->kind() ] = $kind;
		}
	}

	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::TICK_HOOK ) ) {
			wp_schedule_single_event( time() + self::TICK_INTERVAL, self::TICK_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::TICK_HOOK );
	}

	/**
	 * Move the next tick to now. The booked one goes first: WordPress refuses a second
	 * event of the same hook within ten minutes of it.
	 */
	public static function run_soon(): void {
		Cron::unschedule_hook( self::TICK_HOOK );
		wp_schedule_single_event( time(), self::TICK_HOOK );
	}

	/** One tick. Re-books the next one first, so a fatal cannot end the chain. */
	public function run(): void {
		$started = microtime( true );

		self::schedule();

		// Before the early return: a queue with nothing due would keep failed rows for good.
		$this->messages->purge_failed( gmdate( 'Y-m-d H:i:s', time() - self::KEEP_FAILED ) );

		if ( ! $this->messages->has_work() ) {
			return;
		}

		$work = function () use ( $started ): bool {
			return ScanSites::within(
				ScanSites::main_site_id(),
				function () use ( $started ): bool {
					return $this->work( $started );
				}
			);
		};

		$finished = NamedLock::with_network( self::LOCK, 0, $work );
		// A database without advisory locks refuses every lock and nobody holds this one:
		// without this the queue would never be sent there.
		if ( null === $finished && ! NamedLock::held_network( self::LOCK ) ) {
			$finished = $work();
		}

		if ( false === $finished ) {
			self::run_soon();
		}
	}

	/** Whether the queue was emptied of what is due, rather than stopped by the budget. */
	private function work( float $started ): bool {
		foreach ( $this->messages->interrupted() as $message ) {
			$this->failed( $message, 'interrupted' );
		}

		while ( true ) {
			$batch = $this->messages->claim_due( self::BATCH );
			if ( array() === $batch ) {
				return true;
			}

			foreach ( $batch as $i => $message ) {
				// Checked per message: one slow mail server can spend the budget inside a
				// batch, and a run PHP kills leaves the rest claimed with an attempt spent.
				if ( $this->out_of_time( $started ) ) {
					$this->messages->release( array_column( array_slice( $batch, $i ), 'id' ) );
					return false;
				}
				$this->deliver( $message );
			}
		}
	}

	protected function out_of_time( float $started ): bool {
		return microtime( true ) - $started >= self::BUDGET_SECONDS;
	}

	private function deliver( PendingMessage $message ): void {
		$kind = $this->kinds[ $message->kind ] ?? null;
		if ( null === $kind ) {
			$this->messages->delete( $message->id );
			Logger::log_warning( '[messages] Dropped a queued email of an unknown kind.', array( 'kind' => $message->kind ) );
			return;
		}

		try {
			$result = $kind->send( $message );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'[messages] A queued email could not be built.',
				array(
					'kind'  => $message->kind,
					'error' => get_class( $e ),
				)
			);
			$result = QueuedMessage::FAILED;
		}

		if ( QueuedMessage::FAILED === $result ) {
			$this->failed( $message, 'send_failed' );
			return;
		}

		$this->messages->delete( $message->id );
	}

	private function failed( PendingMessage $message, string $error ): void {
		$delay = self::RETRY_AFTER[ $message->attempts ] ?? null;
		if ( null !== $delay ) {
			$this->messages->retry( $message->id, gmdate( 'Y-m-d H:i:s', time() + $delay ), $error );
			return;
		}

		$this->messages->fail( $message->id, $error );
		Logger::log_warning(
			'[messages] Gave up on a queued email.',
			array(
				'kind'   => $message->kind,
				'reason' => $error,
			)
		);
	}
}
