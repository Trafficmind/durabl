<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Model\ActionLogEvent;
use Durabl\Plugin\Service\ActionLogsService;
use Durabl\Plugin\Tools\ConfigFiles\ConfigFileKind;

defined( 'ABSPATH' ) || exit;

/**
 * Records each run in the audit log as a `quick_action` event: which action, how it
 * ended and what it reported. The quick actions and the settings export/import record
 * through it, whatever the audit log's mode — a run is a change the network must not
 * miss. Who ran it and from where is the request's record, written at shutdown.
 */
class ActionJournal {

	public const STATUS_SUCCESS = 'success';
	public const STATUS_PARTIAL = 'partial';
	public const STATUS_FAILED  = 'failed';

	public const QUICK_ACTION        = 'quick_action';
	public const CONFIG_FILE_EXPORT  = 'config_file_export';
	public const CONFIG_FILE_RESTORE = 'config_file_restore';

	/** @var ActionLogsService */
	private $log;

	public function __construct( ActionLogsService $log ) {
		$this->log = $log;
	}

	/**
	 * Record an action run by the current user.
	 *
	 * @param array<string, mixed> $report What the action reported.
	 * @return array{action: string, status: string, report: array<string, mixed>} The run, as the route answers it.
	 */
	public function record( string $key, string $status, array $report ): array {
		$this->log->record(
			ActionLogsService::CATEGORY_SETTINGS,
			self::QUICK_ACTION,
			$key,
			array(
				'status' => $status,
				'report' => $report,
			)
		);

		return array(
			'action' => $key,
			'status' => $status,
			'report' => $report,
		);
	}

	/**
	 * Record an authorized attempt to export a configuration file, under the audit log's
	 * mode. Only fixed values are kept: the file kind and the result (`exported` or the
	 * error code), never a path, the bytes or anything the request carried.
	 *
	 * @param string $kind   A {@see ConfigFileKind} identifier.
	 * @param string $result `exported` or a fixed `config_file_*` error code.
	 */
	public function config_file_export( string $kind, string $result ): void {
		$this->log->add(
			ActionLogsService::CATEGORY_SETTINGS,
			self::CONFIG_FILE_EXPORT,
			ConfigFileKind::is_valid( $kind ) ? ConfigFileKind::filename( $kind ) : $kind,
			array(
				'kind'   => $kind,
				'result' => $result,
			)
		);
	}

	/**
	 * Record an authorized attempt to replace a configuration file, under the audit log's
	 * mode: every refused check and every restore outcome, never a successful check. Only
	 * fixed values are kept: the file kind and the result (`restored` or the error code),
	 * never a path, the bytes or anything the request carried.
	 *
	 * @param string $kind   A {@see ConfigFileKind} identifier.
	 * @param string $result `restored` or a fixed `config_file_*` error code.
	 */
	public function config_file_restore( string $kind, string $result ): void {
		$this->log->add(
			ActionLogsService::CATEGORY_SETTINGS,
			self::CONFIG_FILE_RESTORE,
			ConfigFileKind::is_valid( $kind ) ? ConfigFileKind::filename( $kind ) : $kind,
			array(
				'kind'   => $kind,
				'result' => $result,
			)
		);
	}

	/** Write this request's record now, so a failure of the log cannot print into a download that follows. */
	public function settle(): void {
		ob_start();
		try {
			$this->log->flush();
		} catch ( \Throwable $e ) {
			// The record is lost, the download is not: nothing of the failure may reach it.
			unset( $e );
		} finally {
			ob_end_clean();
		}
	}

	/**
	 * The label and description of an event, or `[]` for another type.
	 *
	 * @return array{0?: string, 1?: string}
	 */
	public static function texts( ActionLogEvent $event ): array {
		if ( self::CONFIG_FILE_EXPORT === $event->type ) {
			$kind = (string) ( $event->data['kind'] ?? '' );
			$name = ConfigFileKind::is_valid( $kind ) ? ConfigFileKind::filename( $kind ) : $event->subject;
			if ( 'exported' === (string) ( $event->data['result'] ?? '' ) ) {
				/* translators: %s: file name, `.htaccess` or `wp-config.php`. */
				$description = sprintf( __( 'The file %s was exported', 'durabl' ), $name );
			} else {
				/* translators: %s: file name, `.htaccess` or `wp-config.php`. */
				$description = sprintf( __( 'The export of the file %s failed', 'durabl' ), $name );
			}

			return array( __( 'Configuration file export', 'durabl' ), $description );
		}

		if ( self::CONFIG_FILE_RESTORE === $event->type ) {
			$kind = (string) ( $event->data['kind'] ?? '' );
			$name = ConfigFileKind::is_valid( $kind ) ? ConfigFileKind::filename( $kind ) : $event->subject;
			if ( 'restored' === (string) ( $event->data['result'] ?? '' ) ) {
				/* translators: %s: file name, `.htaccess` or `wp-config.php`. */
				$description = sprintf( __( 'The file %s was replaced with an uploaded file', 'durabl' ), $name );
			} else {
				/* translators: %s: file name, `.htaccess` or `wp-config.php`. */
				$description = sprintf( __( 'Replacing the file %s with an uploaded file failed', 'durabl' ), $name );
			}

			return array( __( 'Configuration file restore', 'durabl' ), $description );
		}

		if ( self::QUICK_ACTION !== $event->type ) {
			return array();
		}

		switch ( (string) ( $event->data['status'] ?? '' ) ) {
			case self::STATUS_SUCCESS:
				/* translators: %s: quick action key. */
				$description = sprintf( __( 'The quick action %s completed', 'durabl' ), $event->subject );
				break;
			case self::STATUS_PARTIAL:
				/* translators: %s: quick action key. */
				$description = sprintf( __( 'The quick action %s completed in part', 'durabl' ), $event->subject );
				break;
			default:
				/* translators: %s: quick action key. */
				$description = sprintf( __( 'The quick action %s failed', 'durabl' ), $event->subject );
		}

		return array( __( 'Quick action run', 'durabl' ), $description );
	}
}
