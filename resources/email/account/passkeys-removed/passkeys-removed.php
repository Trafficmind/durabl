<?php

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Your passkeys were removed', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Your passkeys were removed', 'durabl' ),
	'intro'         => sprintf(
		/* translators: %s: the site's host name. */
		__( 'An administrator of %s has removed the passkeys registered for your account. They no longer sign you in to this site, even if your devices still offer them, and you have been signed out everywhere.', 'durabl' ),
		$durabl_host
	) . ' ' . __( 'Sign in with your password. You can add a passkey again from Login Security → Passkeys.', 'durabl' ) . ' ' . __( 'If you did not ask for this, contact the site administrator and change your password.', 'durabl' ),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'the passkeys for your account on %s were removed', 'durabl' ),
		$durabl_host
	),
	'data'          => array(
		'action_label' => __( 'Open your profile', 'durabl' ),
	),
);
