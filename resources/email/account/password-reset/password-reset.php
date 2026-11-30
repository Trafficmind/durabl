<?php

defined( 'ABSPATH' ) || exit;

$durabl_host   = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );
$durabl_reason = $data['compromised']
	/* translators: %s: site's host name. */
	? __( 'Your password for %s was found in a published data breach, so you need to set a new one before you can sign in. This does not necessarily mean your account was accessed.', 'durabl' )
	/* translators: %s: site's host name. */
	: __( 'An administrator of %s requires you to set a new password. You have been signed out, and you can sign in again once the new password is set.', 'durabl' );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Set a new password for your account', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Set a new password', 'durabl' ),
	'intro'         => sprintf( $durabl_reason, $durabl_host ) . ( $data['credentials_removed'] ? ' ' . __( 'Your passkeys, application passwords and API keys were removed as well. Add the ones you need again after signing in.', 'durabl' ) : '' ),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'a new password is required for your account on %s', 'durabl' ),
		$durabl_host
	),
	'data'          => array(
		'action_label' => __( 'Set a new password', 'durabl' ),
	),
);
