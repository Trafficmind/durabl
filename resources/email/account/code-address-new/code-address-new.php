<?php

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Verification codes will now go to this address', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Your verification codes go to a new address', 'durabl' ),
	'intro'         => __( 'This email address has been confirmed for receiving two-factor authentication codes for your account', 'durabl' ),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'You are receiving this email because your verification email address on %s has been confirmed', 'durabl' ),
		$durabl_host
	),
);
