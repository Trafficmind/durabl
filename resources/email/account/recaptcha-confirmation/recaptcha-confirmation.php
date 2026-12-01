<?php
/**
 * "Confirm your sign-in" email: the one-time link that confirms a sign-in reCAPTCHA
 * could not confirm ({@see \Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaEmailVerification}).
 *
 * Expects `$data` with `site`, `site_host`, `time`, `ip` and `confirmation_url`. The
 * email is not sent without its link. An account email: no Manage notifications /
 * Unsubscribe line.
 */

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Confirm your sign-in', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Confirm your sign-in', 'durabl' ),
	'intro'         => \Durabl\Plugin\Tools\Sentences::join(
		__( 'Additional verification is required to complete your sign-in', 'durabl' ),
		__( 'If you did not initiate this request, change your password and terminate all other active sessions', 'durabl' )
	),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'You are receiving this email because a sign-in to your account on %s requires confirmation', 'durabl' ),
		$durabl_host
	),
	'tables'        => array(
		'details' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 130,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => array(
				array( __( 'Time', 'durabl' ), $data['time'] ),
				array( __( 'IP address', 'durabl' ), $data['ip'] ),
			),
		),
	),
	'button'        => array(
		'url'   => (string) ( $data['confirmation_url'] ?? '' ),
		'label' => __( 'Confirm sign-in', 'durabl' ),
		'width' => 'full',
	),
);
