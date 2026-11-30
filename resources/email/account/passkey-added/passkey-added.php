<?php
/**
 * "Passkey added" email with the registration context of the new credential.
 *
 * Expects `$data` with `site`, `account`, `passkey_name`, `added`, `ip`,
 * `country_code`, `location`, `device` and `passkey_count`. Optional context with
 * no reliable value is left out. An account email: no Manage notifications /
 * Unsubscribe line. `graphics` may carry the `map` image.
 */

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );
$durabl_rows = array(
	array( __( 'Account', 'durabl' ), $data['account'] ),
	array( __( 'Passkey name', 'durabl' ), $data['passkey_name'] ),
);

if ( '' !== (string) ( $data['added'] ?? '' ) ) {
	$durabl_rows[] = array( __( 'Added', 'durabl' ), $data['added'] );
}
if ( '' !== (string) ( $data['ip'] ?? '' ) ) {
	$durabl_rows[] = array( __( 'IP address', 'durabl' ), $data['ip'] );
}
if ( '' !== (string) ( $data['location'] ?? '' ) ) {
	$durabl_rows[] = array(
		__( 'Location', 'durabl' ),
		array(
			'text' => $data['location'],
			'flag' => (string) ( $data['country_code'] ?? '' ),
		),
	);
}
if ( '' !== (string) ( $data['device'] ?? '' ) ) {
	$durabl_rows[] = array( __( 'Device', 'durabl' ), $data['device'] );
}

$durabl_rows[] = array( __( 'Passkeys on this account', 'durabl' ), number_format_i18n( (int) $data['passkey_count'] ) );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] New passkey added to your account', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'A passkey was added to your account', 'durabl' ),
	'intro'         => sprintf(
		/* translators: %s: the site's host name. */
		__( 'A new passkey can now be used to sign in to your account on %s. If you did not add it, remove it immediately, change your password and contact your site administrator', 'durabl' ),
		$durabl_host
	),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'a passkey was added to your account on %s', 'durabl' ),
		$durabl_host
	),
	'tables'        => array(
		'details' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 224,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => $durabl_rows,
		),
	),
	'graphics'      => array(
		'map' => array(
			'alt' => '' !== (string) ( $data['location'] ?? '' )
				? sprintf(
					/* translators: %s: a country name. */
					__( 'Map of where the passkey was added: %s', 'durabl' ),
					(string) $data['location']
				)
				: __( 'Map of where the passkey was added', 'durabl' ),
		),
	),
	'data'          => array(
		'passkeys_label' => __( 'Review your passkeys', 'durabl' ),
	),
);
