<?php
/**
 * IP address blocked alert for site administrators: Durabl stopped sign-ins
 * from an IP address after it reached the failed sign-in limit.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\SignInLockoutReport::template()}.
 */

defined( 'ABSPATH' ) || exit;

return array(
	'subject'       => (string) $data['subject'],
	'heading'       => (string) $data['heading'],
	'intro'         => (string) $data['intro'],
	'footer_reason' => (string) $data['footer_reason'],
	'tables'        => array(
		'details'  => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 116,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => (array) ( $data['details'] ?? array() ),
		),
		'sign_ins' => array(
			'columns' => array(
				array( 'label' => __( 'Username', 'durabl' ) ),
				array(
					'label' => __( 'Attempts', 'durabl' ),
					'align' => 'right',
				),
				array(
					'label' => __( 'User exists', 'durabl' ),
					'align' => 'right',
					'muted' => true,
				),
				array(
					'label' => __( 'Last attempt (UTC)', 'durabl' ),
					'align' => 'right',
					'width' => 170,
				),
			),
			'rows'    => (array) ( $data['sign_ins'] ?? array() ),
		),
	),
	'data'          => array(
		'sign_ins_more_url' => ! empty( $data['sign_ins'] ) ? (string) ( $data['sign_ins_url'] ?? '' ) : '',
		'sign_ins_title'    => __( 'Failed sign-ins from this IP in the last 24 hours', 'durabl' ),
		'view_all'          => __( 'View all', 'durabl' ),
		'release_label'     => __( 'Release this lockout', 'durabl' ),
		'lockouts_label'    => __( 'View lockouts', 'durabl' ),
	),
);
