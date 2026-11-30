<?php
/**
 * Verification code for signing in or confirming another account action.
 *
 * Expects `$data` with `site`, `purpose`, `code`, `intro`, `requested_at`, `ip` and `expires`.
 * The code is shown as two groups of three. An account email: no Manage notifications /
 * Unsubscribe line.
 */

defined( 'ABSPATH' ) || exit;

$durabl_code = (string) $data['code'];
$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );
$durabl_rows = array();

if ( '' !== (string) ( $data['requested_at'] ?? '' ) ) {
	$durabl_rows[] = array( __( 'Requested', 'durabl' ), $data['requested_at'] );
}
if ( '' !== (string) ( $data['ip'] ?? '' ) ) {
	$durabl_rows[] = array( __( 'IP address', 'durabl' ), $data['ip'] );
}

$durabl_texts = array(
	'sign_in'        => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your sign-in verification code', 'durabl' ),
		'heading' => __( 'Your sign-in code', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'a sign-in code was requested for your account on %s', 'durabl' ),
	),
	'setup'          => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your code to confirm this address', 'durabl' ),
		'heading' => __( 'Confirm your email address', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'an email address verification code was requested for your account on %s', 'durabl' ),
	),
	'switch'         => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your code to change how you verify sign-ins', 'durabl' ),
		'heading' => __( 'Confirm your two-factor authentication change', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'a two-factor authentication change code was requested for your account on %s', 'durabl' ),
	),
	'disable'        => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your code to turn off two-factor authentication', 'durabl' ),
		'heading' => __( 'Confirm disabling two-factor authentication', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'a code to disable two-factor authentication was requested for your account on %s', 'durabl' ),
	),
	'recovery_codes' => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your code to replace your backup codes', 'durabl' ),
		'heading' => __( 'Confirm new backup codes', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'a backup-code replacement code was requested for your account on %s', 'durabl' ),
	),
	'address'        => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your code to move your verification codes to a new address', 'durabl' ),
		'heading' => __( 'Confirm your email address change', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'an email address change code was requested for your account on %s', 'durabl' ),
	),
	'passkey'        => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your code to add a passkey', 'durabl' ),
		'heading' => __( 'Confirm adding a passkey', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'a passkey registration code was requested for your account on %s', 'durabl' ),
	),
);
$durabl_text  = $durabl_texts[ (string) ( $data['purpose'] ?? 'sign_in' ) ] ?? $durabl_texts['sign_in'];

return array(
	'subject'       => sprintf( $durabl_text['subject'], $durabl_host ),
	'heading'       => $durabl_text['heading'],
	'intro'         => (string) ( $data['intro'] ?? sprintf(
		/* translators: %s: the site's host name. */
		__( 'Enter this code on the sign-in page to finish signing in to %s. If you did not request this code, do not share it with anyone and change your password immediately', 'durabl' ),
		$durabl_host
	) ),
	'footer_reason' => sprintf( $durabl_text['footer'], $durabl_host ),
	'tables'        => array(
		'details' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 118,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => $durabl_rows,
		),
	),
	'data'          => array(
		'code_first'  => substr( $durabl_code, 0, 3 ),
		'code_second' => substr( $durabl_code, 3 ),
	),
);
