<?php
/**
 * "Your sign-in settings were updated" email to the account whose sign-in settings an administrator changed.
 *
 * Designed, not sent yet: no producer calls `AccountMail::send_template()` for this template. It exists so
 * the design is ready, with sample data in `tests/fixtures/email/sign-in-settings-updated.php`.
 *
 * Expects `$data` with `site`, `site_host` and an optional `login_url`, the button's link.
 * An account email: no Manage notifications / Unsubscribe line.
 */

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Your sign-in settings were updated', 'durabl' ),
		$durabl_host
	),
	'heading'       => __( 'Your sign-in settings were updated', 'durabl' ),
	'intro'         => \Durabl\Plugin\Tools\Sentences::join(
		__( 'An administrator has updated the authentication settings for your account', 'durabl' ),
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
