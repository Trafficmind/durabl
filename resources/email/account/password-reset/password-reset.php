<?php
/**
 * "Set a new password" email: the link a forced password reset sends
 * ({@see \Durabl\Plugin\QuickActions\PasswordResetGate}), after a breached password or an
 * administrator's Reset passwords.
 *
 * Expects `$data` with `site`, `site_host`, `reset_url`, `compromised` and
 * `credentials_removed`; the second paragraph is shown only when the account's passkeys,
 * application passwords and API keys were removed. The email is not sent without its link.
 * An account email: no Manage notifications / Unsubscribe line.
 */

defined( 'ABSPATH' ) || exit;

$durabl_host  = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );
$durabl_intro = $data['compromised']
	? \Durabl\Plugin\Tools\Sentences::join(
		__( 'Your password was found in a known data breach', 'durabl' ),
		__( 'A password reset is required before you can sign in again', 'durabl' )
	)
	: \Durabl\Plugin\Tools\Sentences::join(
		sprintf(
			/* translators: %s: the site's host name. */
			__( 'An administrator of %s requires you to set a new password', 'durabl' ),
			$durabl_host
		),
		__( 'You have been signed out, and you can sign in again once the new password is set', 'durabl' )
	);

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Set a new password for your account', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Set a new password', 'durabl' ),
	'intro'         => $durabl_intro,
	'intro_gap'     => 16,
	'intro_more'    => $data['credentials_removed']
		? \Durabl\Plugin\Tools\Sentences::join(
			__( 'As a precaution, your passkeys, application passwords and API keys have been removed', 'durabl' ),
			__( 'You can configure them again after signing in', 'durabl' )
		)
		: '',
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'You are receiving this email because a password reset is required for your account on %s', 'durabl' ),
		$durabl_host
	),
	'button'        => array(
		'url'   => (string) ( $data['reset_url'] ?? '' ),
		'label' => __( 'Reset password', 'durabl' ),
	),
);
