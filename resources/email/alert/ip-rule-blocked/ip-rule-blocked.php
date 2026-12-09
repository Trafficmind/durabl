<?php
/**
 * Firewall alert: a rule banned an IP address, so all its requests are blocked.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\IpAddressBlockedReport::template()}.
 * An empty request table is left out; its Status column only when a request knows its status. The design has no map.
 */

defined( 'ABSPATH' ) || exit;

$durabl_request_columns = array(
	array(
		'label' => __( 'Last attempt (UTC)', 'durabl' ),
		'width' => 170,
	),
	array(
		'label'  => __( 'Request', 'durabl' ),
		'nowrap' => true,
	),
);
if ( ! empty( $data['requests_status'] ) ) {
	$durabl_request_columns[] = array(
		'label' => __( 'Status', 'durabl' ),
		'width' => 189,
		'align' => 'right',
	);
}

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
			'columns' => $durabl_request_columns,
			'rows'    => (array) ( $data['requests'] ?? array() ),
		),
	),
	'data'          => array(
		'requests_more_url' => ! empty( $data['requests'] ) ? (string) ( $data['requests_url'] ?? '' ) : '',
		'requests_title'    => __( 'Recent requests', 'durabl' ),
		'view_all'          => __( 'View all', 'durabl' ),
		'requests_url'      => (string) ( $data['requests_url'] ?? '' ),
		'blocked_ips_label' => __( 'View blocked IP addresses', 'durabl' ),
		'blocked_ips_url'   => (string) ( $data['blocked_ips_url'] ?? '' ),
		'manage_url'        => (string) ( $data['manage_url'] ?? '' ),
	),
);
