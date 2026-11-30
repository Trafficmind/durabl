<?php

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Verification codes now go to a different address', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Your verification codes go to a new address', 'durabl' ),
	'intro'         => sprintf(
		/* translators: 1: the site's host name, 2: the new email address. */
		__( 'Your two-factor verification codes for %1$s are now sent to %2$s instead of this address.', 'durabl' ),
		$durabl_host,
		$data['new_address']
	) . ' ' . $data['warning'],
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'verification codes for your account on %s were moved to a new address', 'durabl' ),
		$durabl_host
	),
	'data'          => array(
		'action_label' => __( 'Open your profile', 'durabl' ),
	),
);
