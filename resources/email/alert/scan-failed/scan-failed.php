<?php
/**
 * Scan alert for a run that stopped before it checked every file.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\ScanFailedReport::template()}.
 */

defined( 'ABSPATH' ) || exit;

$durabl_rows = array();
if ( '' !== (string) ( $data['requested_at'] ?? '' ) ) {
	$durabl_rows[] = array( __( 'Requested at', 'durabl' ), (string) $data['requested_at'] );
}
$durabl_rows[] = array(
	__( 'Reason', 'durabl' ),
	array(
		'text' => (string) ( $data['reason'] ?? '' ),
		'tone' => 'critical',
	),
);

return array(
	'subject'       => (string) $data['subject'],
	'heading'       => (string) $data['heading'],
	'intro'         => (string) $data['intro'],
	'footer_reason' => (string) $data['footer_reason'],
	'tables'        => array(
		'summary' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 133,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => $durabl_rows,
		),
	),
	'data'          => array(
		'settings_label' => __( 'Scan settings', 'durabl' ),
		'scan_label'     => __( 'Run security scan', 'durabl' ),
		'settings_url'   => (string) ( $data['settings_url'] ?? '' ),
		'scan_url'       => (string) ( $data['scan_url'] ?? '' ),
		'manage_url'     => (string) ( $data['manage_url'] ?? '' ),
	),
);
