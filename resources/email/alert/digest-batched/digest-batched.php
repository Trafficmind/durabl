<?php
/**
 * Summary of the alerts held back by the hourly limit, for site administrators.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\DigestReport::template()}.
 */

defined( 'ABSPATH' ) || exit;

$durabl_blocked_url  = (string) ( $data['blocked_url'] ?? '' );
$durabl_lockouts_url = (string) ( $data['lockouts_url'] ?? '' );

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
					'tone'  => 'label',
				),
				array(
					'label' => '',
					'align' => 'right',
					'width' => 120,
				),
			),
			'rows'    => (array) ( $data['summary'] ?? array() ),
		),
		'alerts'  => array(
			'columns' => array(
				array(
					'label' => __( 'Time (UTC)', 'durabl' ),
					'width' => 137,
				),
				array( 'label' => __( 'Alert', 'durabl' ) ),
				array( 'label' => __( 'IP address', 'durabl' ) ),
			),
			'rows'    => (array) ( $data['alerts'] ?? array() ),
		),
	),
	'data'          => array(
		'alerts_title'   => __( 'Alerts', 'durabl' ),
		'note'           => (string) ( $data['note'] ?? '' ),
		'blocked_label'  => __( 'Review blocked IPs', 'durabl' ),
		'blocked_url'    => $durabl_blocked_url,
		'lockouts_label' => __( 'View sign-in activity', 'durabl' ),
		'lockouts_url'   => $durabl_lockouts_url,
		'both_buttons'   => '' !== $durabl_blocked_url && '' !== $durabl_lockouts_url,
		'blocked_only'   => '' !== $durabl_blocked_url && '' === $durabl_lockouts_url,
		'lockouts_only'  => '' === $durabl_blocked_url && '' !== $durabl_lockouts_url,
		'manage_url'     => (string) ( $data['manage_url'] ?? '' ),
	),
);
