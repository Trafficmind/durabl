<?php
/**
 * Firewall alert: the Web Firewall was turned off.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\FirewallTurnedOffReport::template()}.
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
					'width' => 124,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => (array) ( $data['summary'] ?? array() ),
		),
	),
	'data'          => array(
		'note'           => (string) ( $data['note'] ?? '' ),
		'audit_label'    => __( 'View audit log', 'durabl' ),
		'audit_url'      => (string) ( $data['audit_url'] ?? '' ),
		'firewall_label' => (string) ( $data['firewall_label'] ?? '' ),
		'firewall_url'   => (string) ( $data['firewall_url'] ?? '' ),
		'manage_url'     => (string) ( $data['manage_url'] ?? '' ),
	),
);
