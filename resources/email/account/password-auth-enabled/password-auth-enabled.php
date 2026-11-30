<?php

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Password sign-in was turned back on', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Password sign-in was turned back on', 'durabl' ),
	'intro'         => sprintf(
		/* translators: %s: the site's host name. */
		__( 'An administrator of %s has turned password sign-in back on for your account, so it signs in with its password as well as a passkey. You have been signed out everywhere.', 'durabl' ),
		$durabl_host
	) . ' ' . __( 'You can turn password sign-in off again from Login Security → Passkeys.', 'durabl' ) . ' ' . __( 'If you did not ask for this, contact the site administrator and change your password.', 'durabl' ),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'password sign-in was turned back on for your account on %s', 'durabl' ),
		$durabl_host
	),
	'data'          => array(
		'action_label' => __( 'Open your profile', 'durabl' ),
	),
);
