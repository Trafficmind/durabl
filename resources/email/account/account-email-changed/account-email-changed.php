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
		/* translators: %s: the new email address. */
		__( 'The email address associated with your account has been changed to %s', 'durabl' ),
		$data['new_address']
	),
	'intro_more'    => (string) $data['warning'],
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'You are receiving this email because your account email address on %s has changed', 'durabl' ),
		$durabl_host
	),
	'data'          => array(
		'setup_action_label' => __( 'Manage verification codes', 'durabl' ),
		'profile_label'      => __( 'Open profile', 'durabl' ),
	),
);
