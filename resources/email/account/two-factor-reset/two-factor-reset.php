<?php
/**
 * "Two-factor authentication was reset" email to the account an administrator reset 2FA for.
 *
 * Expects `$data` with `site`, `site_host` and an optional `login_url`, the button's link.
 * An account email: no Manage notifications / Unsubscribe line.
 */

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Two-factor authentication was reset for your account', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Two-factor authentication was reset', 'durabl' ),
	'intro'         => \Durabl\Plugin\Tools\Sentences::join(
		__( 'An administrator has reset two-factor authentication for your account', 'durabl' ),
		__( 'Existing verification methods and backup codes are no longer valid', 'durabl' ),
		__( 'All active sessions have been terminated', 'durabl' )
	),
	'intro_more'    => \Durabl\Plugin\Tools\Sentences::join(
		__( 'Configure two-factor authentication again from your profile', 'durabl' ),
		__( 'If you did not expect this change, contact your site administrator', 'durabl' )
	),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'You are receiving this email because your account security settings on %s have changed', 'durabl' ),
		$durabl_host
	),
	'button'        => array(
		'url'   => (string) ( $data['login_url'] ?? '' ),
		'label' => __( 'Open profile', 'durabl' ),
	),
);
