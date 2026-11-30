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
	'intro'         => sprintf(
		/* translators: %s: the site's host name. */
		__( 'This address now receives your two-factor verification codes for %s.', 'durabl' ),
		$durabl_host
	),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'this address was confirmed for verification codes for your account on %s', 'durabl' ),
		$durabl_host
	),
);
