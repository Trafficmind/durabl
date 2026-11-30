<?php
/**
 * Firewall alert: a rule banned an IP address, so all its requests are blocked.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\IpAddressBlockedReport::template()}.
 * An empty request table is left out. `graphics` may carry the `map` image from
 * `Notifications\Graphics\EmailGraphics`; without it the email has no map.
 */

defined( 'ABSPATH' ) || exit;

return array(
	'subject'       => (string) $data['subject'],
	'heading'       => (string) $data['heading'],
	'intro'         => (string) $data['intro'],
	'footer_reason' => (string) $data['footer_reason'],
	'tables'        => array(
		'summary'  => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 116,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => (array) ( $data['summary'] ?? array() ),
		),
		'requests' => array(
			'columns' => array(
				array(
					'label' => __( 'Last attempt (UTC)', 'durabl' ),
					'width' => 170,
				),
				array(
					'label'  => __( 'Request', 'durabl' ),
					'nowrap' => true,
				),
			),
			'rows'    => (array) ( $data['requests'] ?? array() ),
		),
	),
	'graphics'      => array(
		'map' => array(
			'alt' => __( 'Map of where the blocked IP address is', 'durabl' ),
		),
	),
	'data'          => array(
		'requests_more_url' => ! empty( $data['requests'] ) ? (string) ( $data['requests_url'] ?? '' ) : '',
		'requests_title'    => __( 'Recent requests from this IP', 'durabl' ),
		'view_all'          => __( 'View all', 'durabl' ),
		'requests_url'      => (string) ( $data['requests_url'] ?? '' ),
		'blocked_ips_label' => __( 'Review blocked IPs', 'durabl' ),
		'blocked_ips_url'   => (string) ( $data['blocked_ips_url'] ?? '' ),
		'manage_url'        => (string) ( $data['manage_url'] ?? '' ),
	),
);
