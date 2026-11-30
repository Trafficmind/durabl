<?php
/**
 * Scan alert: a scan, findings added after it, or background monitoring found issues not announced before.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\ScanIssuesReport::template()}.
 * An empty issue table is left out.
 */

defined( 'ABSPATH' ) || exit;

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
					'width' => 167,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => (array) ( $data['summary'] ?? array() ),
		),
		'issues'  => array(
			'columns' => array(
				array(
					'label' => __( 'Severity', 'durabl' ),
					'width' => 110,
				),
				array(
					'label'    => __( 'Finding', 'durabl' ),
					'regular'  => true,
					'truncate' => true,
				),
			),
			'rows'    => (array) ( $data['issues'] ?? array() ),
		),
	),
	'data'          => array(
		'issues_title'   => __( 'New issues', 'durabl' ),
		'issues_note'    => (string) ( $data['issues_note'] ?? '' ),
		'settings_label' => __( 'Scan settings', 'durabl' ),
		'settings_url'   => (string) ( $data['settings_url'] ?? '' ),
		'issues_label'   => __( 'Review issues', 'durabl' ),
		'issues_url'     => (string) ( $data['issues_url'] ?? '' ),
		'manage_url'     => (string) ( $data['manage_url'] ?? '' ),
	),
);
