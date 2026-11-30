<?php
/**
 * Reminder to set up the sign-in method the account's role requires.
 *
 * Expects `$data` with `site`, `heading`, `intro`, `setup_label`, `setup_url`
 * and an optional formatted `deadline`. An account email: no Manage
 * notifications / Unsubscribe line.
 */

defined( 'ABSPATH' ) || exit;

$durabl_host     = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );
$durabl_deadline = (string) ( $data['deadline'] ?? '' );
$durabl_heading  = (string) ( $data['heading'] ?? ( '' !== $durabl_deadline
	? sprintf(
		/* translators: %s: the date two-factor authentication must be set up by. */
		__( 'Set up two-factor authentication by %s', 'durabl' ),
		$durabl_deadline
	)
	: __( 'Set up two-factor authentication', 'durabl' )
) );

return array(
	'subject'       => sprintf(
		/* translators: 1: the site's host, 2: the email's heading. */
		__( '[%1$s] %2$s', 'durabl' ),
		$durabl_host,
		$durabl_heading
	),
	'heading'       => $durabl_heading,
	'intro'         => (string) ( $data['intro'] ?? sprintf(
		/* translators: %s: the site's host name. */
		__( 'Your role on %s now requires two-factor authentication. Set it up before the deadline to keep signing in without interruption', 'durabl' ),
		$durabl_host
	) ),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'your role on %s requires additional sign-in security', 'durabl' ),
		$durabl_host
	),
	'data'          => array(
		'setup_label' => (string) ( $data['setup_label'] ?? __( 'Set up two-factor authentication', 'durabl' ) ),
	),
);
