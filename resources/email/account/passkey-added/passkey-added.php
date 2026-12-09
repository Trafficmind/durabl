<?php
/**
 * "Passkey added" email with the registration context of the new credential.
 *
 * Expects `$data` with `site`, `account`, `passkey_name`, `added`, `ip`,
 * `country_code`, `location`, `device`, `passkey_count` and an optional `passkeys_url`. Optional context with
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
	'intro'         => __( 'A new passkey has been registered for your account', 'durabl' ),
	// The design's advice is a paragraph of its own under the details, 24px above the button.
	'paragraphs'    => array(
		\Durabl\Plugin\Tools\Sentences::close( __( 'If you did not authorize this change, remove the passkey and change your password immediately', 'durabl' ) ),
	),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'You are receiving this email because your account security settings on %s have changed', 'durabl' ),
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
	'button'        => array(
		'url'   => (string) ( $data['passkeys_url'] ?? '' ),
		'label' => __( 'Manage passkeys', 'durabl' ),
		'width' => 'full',
	),
);
