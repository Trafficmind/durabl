<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Service\ScanResultsService;

defined( 'ABSPATH' ) || exit;

class ScanLogViewHandler extends AbstractViewHandler {

	/** @var ScanResultsService */
	private $results;

	public function __construct( ScanResultsService $results ) {
		$this->results = $results;
	}

	protected function ajax_action(): string {
		return 'durabl_view_scan_log';
	}

	protected function nav_label(): string {
		return __( 'Scan Activity Log', 'durabl' );
	}

	protected function id_param(): string {
		return 'run_id';
	}

	protected function invalid_id_message(): string {
		return __( 'The requested security scan run ID is invalid', 'durabl' );
	}

	/**
	 * Load the activity log entries of the requested scan run.
	 *
	 * @return array{run_id: int, logs: array<int, \Durabl\Plugin\Model\ScanLog>}|\WP_Error
	 */
	protected function fetch_data( int $run_id ) {
		$logs = $this->results->get_all_logs( $run_id );
		if ( is_wp_error( $logs ) ) {
			return $logs;
		}

		return array(
			'run_id' => $run_id,
			'logs'   => $logs,
		);
	}

	/**
	 * Renders the scan activity log page.
	 *
	 * @param array<string, mixed> $data What {@see self::fetch_data()} returned. Reads
	 *                                   `run_id` (int) and `logs`
	 *                                   (\Durabl\Plugin\Model\ScanLog[]).
	 */
	protected function render( array $data ): void {
		$run_id     = (int) $data['run_id'];
		$logs       = $data['logs'];
		$count      = count( $logs );
		$first_time = $count > 0 ? $logs[0]->created_at : '—';
		$last_time  = $count > 0 ? $logs[ $count - 1 ]->created_at : '—';

		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Durabl &middot; <?php esc_html_e( 'Scan Activity Log', 'durabl' ); ?></title>
		<?php $this->print_styles( array( self::STYLE_VIEWER, self::STYLE_SCAN_LOG ) ); ?>
</head>
<body>
		<?php $this->render_nav(); ?>
<div class="tm-wrap">
	<div class="tm-info">
		<div class="tm-path"><?php esc_html_e( 'Scan Activity Log', 'durabl' ); ?></div>
		<div class="tm-fields">
			<div>
				<span class="tm-field-label"><?php esc_html_e( 'Scan Run', 'durabl' ); ?></span>
				<span class="tm-field-value">#<?php echo esc_html( (string) $run_id ); ?></span>
			</div>
			<div>
				<span class="tm-field-label"><?php esc_html_e( 'Entries', 'durabl' ); ?></span>
				<span class="tm-field-value"><?php echo esc_html( (string) $count ); ?></span>
			</div>
			<div>
				<span class="tm-field-label"><?php esc_html_e( 'First Entry', 'durabl' ); ?></span>
				<span class="tm-field-value"><?php echo esc_html( $first_time ); ?></span>
			</div>
			<div>
				<span class="tm-field-label"><?php esc_html_e( 'Last Entry', 'durabl' ); ?></span>
				<span class="tm-field-value"><?php echo esc_html( $last_time ); ?></span>
			</div>
		</div>
		<p class="tm-log-desc"><?php esc_html_e( 'This page shows the structured activity recorded for the selected scan run.', 'durabl' ); ?></p>
	</div>
	<div class="tm-log-wrap">
		<?php if ( empty( $logs ) ) : ?>
	<div class="tm-empty"><?php esc_html_e( 'No activity has been logged for this scan run', 'durabl' ); ?></div>
		<?php else : ?>
	<table class="tm-log-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Time', 'durabl' ); ?></th>
				<th><?php esc_html_e( 'Activity', 'durabl' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $logs as $log ) : ?>
			<tr class="tm-log-level-<?php echo esc_attr( $log->level ); ?>">
				<td class="tm-log-time"><?php echo esc_html( $log->created_at ); ?></td>
				<td class="tm-log-message"><?php echo esc_html( $log->message ); ?></td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
		<?php endif; ?>
	</div>
</div>
</body>
</html>
		<?php
	}
}
