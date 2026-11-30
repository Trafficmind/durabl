<?php

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Your account email address was changed', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Your account email address was changed', 'durabl' ),
	'intro'         => sprintf(
		/* translators: 1: the site's host name, 2: the new email address. */
		__( 'The email address of your account on %1$s was changed to %2$s. Your two-factor verification codes are still sent to this address.', 'durabl' ),
		$durabl_host,
		$data['new_address']
	) . ( ! empty( $data['setup_text'] ) ? ' ' . $data['setup_text'] : '' ) . ' ' . $data['warning'],
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'the email address of your account on %s was changed', 'durabl' ),
		$durabl_host
	),
	'data'          => array(
		'setup_action_label' => __( 'Manage verification codes', 'durabl' ),
		'profile_label'      => __( 'Open your profile', 'durabl' ),
	),
);
