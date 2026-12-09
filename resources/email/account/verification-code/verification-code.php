<?php
/**
 * Verification code for signing in or confirming another account action.
 *
 * Expects `$data` with `site`, `purpose`, `code`, `requested_at` and `ip`. The heading,
 * the intro and the footer are worded here for each purpose, the footer naming the site by
 * its host; every purpose shows the same "do not share this code" notice as its own paragraph
 * under the code and has no expiry note. The code is shown as one group, as the design
 * draws it. An account email: no Manage notifications / Unsubscribe line.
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

$durabl_texts  = array(
	'sign_in'        => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your sign-in verification code', 'durabl' ),
		'heading' => __( 'Your sign-in code', 'durabl' ),
		'intro'   => __( 'Use the verification code below to complete your sign-in', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'You are receiving this email because a sign-in verification code was requested for your account on %s', 'durabl' ),
	),
	'setup'          => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your code to confirm this address', 'durabl' ),
		'heading' => __( 'Confirm your email address', 'durabl' ),
		'intro'   => __( 'Use the verification code below to confirm this email address for two-factor authentication', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'You are receiving this email because this email address was submitted for verification on %s', 'durabl' ),
	),
	'switch'         => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your code to change how you verify sign-ins', 'durabl' ),
		'heading' => __( 'Confirm your two-factor authentication change', 'durabl' ),
		'intro'   => __( 'Use the verification code below to change your two-factor authentication method', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'You are receiving this email because a change to your authentication settings was requested on %s', 'durabl' ),
	),
	'disable'        => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your code to turn off two-factor authentication', 'durabl' ),
		'heading' => __( 'Confirm turning off two-factor authentication', 'durabl' ),
		'intro'   => __( 'Use the verification code below to disable two-factor authentication for your account', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'You are receiving this email because a change to your authentication settings was requested on %s', 'durabl' ),
	),
	'recovery_codes' => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your code to replace your backup codes', 'durabl' ),
		'heading' => __( 'Confirm new backup codes', 'durabl' ),
		'intro'   => __( 'Use the verification code below to replace your backup codes', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'You are receiving this email because a backup code replacement was requested for your account on %s', 'durabl' ),
	),
	'address'        => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your code to move your verification codes to a new address', 'durabl' ),
		'heading' => __( 'Confirm a new address for verification codes', 'durabl' ),
		'intro'   => __( 'Use the verification code below to change the email address used to receive verification codes', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'You are receiving this email because a change to your verification email address was requested on %s', 'durabl' ),
	),
	'passkey'        => array(
		/* translators: %s: the site's host. */
		'subject' => __( '[%s] Your code to add a passkey', 'durabl' ),
		'heading' => __( 'Confirm adding a passkey', 'durabl' ),
		'intro'   => __( 'Use the verification code below to register a new passkey', 'durabl' ),
		/* translators: %s: the site's host name. */
		'footer'  => __( 'You are receiving this email because a passkey registration was requested for your account on %s', 'durabl' ),
	),
);
$durabl_text   = $durabl_texts[ (string) ( $data['purpose'] ?? 'sign_in' ) ] ?? $durabl_texts['sign_in'];
$durabl_notice = \Durabl\Plugin\Tools\Sentences::close(
	\Durabl\Plugin\Tools\Sentences::join(
		__( 'Do not share this code with anyone', 'durabl' ),
		__( 'If you did not initiate this request, no action is required', 'durabl' )
	)
);

return array(
	'subject'       => sprintf( $durabl_text['subject'], $durabl_host ),
	'heading'       => $durabl_text['heading'],
	'intro'         => $durabl_text['intro'],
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
		'code'   => $durabl_code,
		'notice' => $durabl_notice,
	),
);
