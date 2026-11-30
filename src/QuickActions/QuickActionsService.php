<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Runs a quick action by key and records every run in the journal, failures included.
 */
class QuickActionsService {

	/** @var ActionJournal */
	private $journal;

	/** @var array<string, QuickAction> */
	private $actions = array();

	public function __construct( ActionJournal $journal, LogOutEveryone $log_out_everyone, ResetPasswords $reset_passwords, ReinstallPlugins $reinstall_plugins, RunScan $run_scan, PurgeEdgeCache $purge_edge_cache, ReinstallCore $reinstall_core ) {
		$this->journal = $journal;

		foreach ( array( $log_out_everyone, $reset_passwords, $reinstall_plugins, $run_scan, $purge_edge_cache, $reinstall_core ) as $action ) {
			$this->actions[ $action->key() ] = $action;
		}
	}

	/**
	 * Keys of the registered actions.
	 *
	 * @return string[]
	 */
	public function keys(): array {
		return array_keys( $this->actions );
	}

	/**
	 * Run an action and record the run in the journal.
	 *
	 * @param array<string, mixed> $args The action's own arguments, unvalidated.
	 * @return array{action: string, status: string, report: array<string, mixed>}|\WP_Error
	 */
	public function run( string $key, array $args ) {
		if ( ! isset( $this->actions[ $key ] ) ) {
			return ApiError::not_found( 'quick_action_unknown', __( 'The selected WordPress quick action is not recognized', 'durabl' ) );
		}

		$actor = wp_get_current_user();

		try {
			$result = $this->actions[ $key ]->run( $args, $actor );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'[quick_actions] Action failed.',
				array(
					'action' => $key,
					'error'  => $e->getMessage(),
				)
			);
			$result = ApiError::internal( 'quick_action_failed' );
		}

		if ( is_wp_error( $result ) ) {
			$report = array( 'error' => $result->get_error_code() );
			$data   = $result->get_error_data();
			// The cause an action names beside its code (core's upgrader code, say) is kept
			// for whoever reads the journal; the answer itself carries only a fixed sentence.
			if ( is_array( $data ) && isset( $data['reason'] ) && is_string( $data['reason'] ) ) {
				$report['reason'] = $data['reason'];
			}
			$this->journal->record( $key, ActionJournal::STATUS_FAILED, $report );
			return $result;
		}

		return $this->journal->record( $key, $result['status'], $result['report'] );
	}
}
