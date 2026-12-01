<?php
/**
 * "Verification codes are sent to a new address" email to the address that received the
 * account's verification codes before ({@see \Durabl\Plugin\TwoFactor\EmailAddressNotices}).
 *
 * Expects `$data` with `site`, `site_host`, `new_address`, `warning` and an optional
 * `profile_url`, the button's link. An account email: no Manage notifications /
 * Unsubscribe line.
 */

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Verification codes now go to a different address', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Verification codes are sent to a new address', 'durabl' ),
	'intro'         => sprintf(
		/* translators: %s: the new email address. */
		__( 'Verification codes for your account will now be sent to %s', 'durabl' ),
		$data['new_address']
	),
	'intro_more'    => (string) $data['warning'],
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'You are receiving this email because your verification email address on %s has changed', 'durabl' ),
		$durabl_host
	),
	'button'        => array(
		'url'   => (string) ( $data['profile_url'] ?? '' ),
		'label' => __( 'Open profile', 'durabl' ),
	),
);
