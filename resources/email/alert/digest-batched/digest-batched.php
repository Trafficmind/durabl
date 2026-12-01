<?php
/**
 * Summary of the alerts held back by the hourly limit, for site administrators.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\DigestReport::template()}.
 */

defined( 'ABSPATH' ) || exit;

return array(
	'subject'       => (string) $data['subject'],
	'heading'       => (string) $data['heading'],
	'intro'         => (string) $data['intro'],
	'footer_reason' => (string) $data['footer_reason'],
	'button'        => array(
		'url'   => (string) ( $data['manage_url'] ?? '' ),
		'label' => __( 'Alert settings', 'durabl' ),
		'width' => 'full',
	),
	'tables'        => array(
		'summary' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'tone'  => 'label',
				),
				array(
					'label' => '',
					'align' => 'right',
				),
			),
			'rows'    => (array) ( $data['summary'] ?? array() ),
		),
		'alerts'  => array(
			'columns' => array(
				array(
					'label' => __( 'Time (UTC)', 'durabl' ),
					'width' => 143,
				),
				array(
					'label' => __( 'Event', 'durabl' ),
					'width' => 220,
				),
				array( 'label' => __( 'IP address', 'durabl' ) ),
			),
			'rows'    => (array) ( $data['alerts'] ?? array() ),
		),
	),
	'data'          => array(
		'summary_title' => __( 'Security event summary', 'durabl' ),
		'alerts_title'  => __( 'Grouped alerts', 'durabl' ),
		'note'          => (string) ( $data['note'] ?? '' ),
		'manage_url'    => (string) ( $data['manage_url'] ?? '' ),
	),
);
