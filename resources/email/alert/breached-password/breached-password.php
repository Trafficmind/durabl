<?php
/**
 * Breached password alert for site administrators: an account signed in with a
 * password that appears in a known data breach, so its sign-ins are blocked
 * until the password is reset.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\LeakedPasswordSignInReport::template()}.
 */

defined( 'ABSPATH' ) || exit;

return array(
	'subject'       => (string) $data['subject'],
	'heading'       => (string) $data['heading'],
	'intro'         => (string) $data['intro'],
	'footer_reason' => (string) $data['footer_reason'],
	'tables'        => array(
		'details' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 207,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => (array) ( $data['details'] ?? array() ),
		),
	),
	'data'          => array(
		'note'         => __( 'Attackers try leaked passwords on many sites, so check the account for changes you don’t recognize', 'durabl' ),
		'policy_label' => __( 'Password policy settings', 'durabl' ),
		'user_label'   => __( 'View user', 'durabl' ),
	),
);
