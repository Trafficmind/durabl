<?php

namespace Durabl\Plugin\Notifications\Events\Site;

use Durabl\Plugin\Container;
use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Service\DatabaseOperationsService;
use Durabl\Plugin\Tools\Database\BackupStore;
use Durabl\Plugin\Tools\Database\OperationFailure;

defined( 'ABSPATH' ) || exit;

/**
 * `site.backup_failed`: a **scheduled** database backup did not complete.
 *
 * The source is {@see DatabaseOperationsService::BACKUP_FAILED_HOOK}, fired with the fixed sentence the
 * operation was failed with and a cause code — by a step that failed or stalled, and by the scheduled tick when the backup
 * could not even start (not a busy lock: that one is retried). A manual backup is the administrator's own
 * action and reports on the screen, so it is not an event.
 *
 * The `reason` is the cause code, never the sentence: the data is worded by each template in its own language
 * (a translated sentence would reach the panel's English email), and what the server said (an SQL error, a
 * path) stays in the backup's own log. It is queued for the end of the request — the failing step is a background request that
 * must not wait for a mail server.
 */
final class BackupFailureNotifier {

	/** The reasons the contract allows. */
	private const REASONS = array(
		OperationFailure::CODE_DISK_FULL,
		OperationFailure::CODE_WRITE_FAILED,
		OperationFailure::CODE_STALLED,
		OperationFailure::CODE_CRON_NOT_RUNNING,
		OperationFailure::CODE_UNEXPECTED,
	);

	public static function register(): void {
		add_action( DatabaseOperationsService::BACKUP_FAILED_HOOK, array( self::class, 'on_failed' ), 10, 2 );
	}

	/**
	 * `BACKUP_FAILED_HOOK`.
	 *
	 * @param mixed $message The sentence the operation failed with (not sent).
	 * @param mixed $code    The cause code.
	 */
	public static function on_failed( $message = '', $code = '' ): void {
		if ( ! EventSettings::is_enabled( EventCatalogue::SITE_BACKUP_FAILED ) ) {
			return;
		}

		unset( $message );
		$reason = is_string( $code ) && in_array( $code, self::REASONS, true ) ? $code : OperationFailure::CODE_UNEXPECTED;
		$data   = array(
			'backup_type' => 'database',
			'reason'      => $reason,
			'occurred_at' => current_time( 'mysql', true ),
		);
		// The Database screen's last backup: the newest one that is not a restore's safety copy.
		foreach ( ( new Container() )->make( BackupStore::class )->all() as $backup ) {
			if ( BackupStore::TYPE_SAFETY === $backup['type'] ) {
				continue;
			}
			$last = (string) $backup['created_at'];
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $last ) ) {
				$data['last_success'] = $last;
			}
			break;
		}

		DeferredDispatch::queue( new NotificationEvent( EventCatalogue::SITE_BACKUP_FAILED, $data ) );
	}
}
