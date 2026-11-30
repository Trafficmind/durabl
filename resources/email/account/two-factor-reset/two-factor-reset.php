<?php

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Two-factor authentication was reset for your account', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Two-factor authentication was reset', 'durabl' ),
	'intro'         => sprintf(
		/* translators: %s: the site's host name. */
		__( 'An administrator of %s has reset two-factor authentication for your account. Your authenticator app, your emailed codes and your backup codes no longer work, and you have been signed out everywhere.', 'durabl' ),
		$durabl_host
	) . ' ' . __( 'Sign in with your password and set up two-factor authentication again from Login Security → My 2FA.', 'durabl' ) . ' ' . __( 'If you did not ask for this, contact the site administrator and change your password.', 'durabl' ),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'two-factor authentication was reset for your account on %s', 'durabl' ),
		$durabl_host
	),
	'data'          => array(
		'action_label' => __( 'Open your profile', 'durabl' ),
	),
);
