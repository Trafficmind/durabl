<?php

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Confirm your sign-in', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Confirm your sign-in', 'durabl' ),
	'intro'         => sprintf(
		/* translators: %s: the site's host name. */
		__( 'Someone entered the correct password for your account on %s, but the sign-in could not be confirmed automatically.', 'durabl' ),
		$durabl_host
	) . ' ' . __( 'If this was you, open this link and sign in again.', 'durabl' ) . ' ' . __( 'If you did not just sign in, someone else knows your password. Change it as soon as possible.', 'durabl' ),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'a sign-in to your account on %s needs confirmation', 'durabl' ),
		$durabl_host
	),
	'tables'        => array(
		'details' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 118,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => array(
				array( __( 'Time', 'durabl' ), $data['time'] ),
				array( __( 'IP address', 'durabl' ), $data['ip'] ),
			),
		),
	),
	'data'          => array(
		'action_label' => __( 'Confirm your sign-in', 'durabl' ),
	),
);
