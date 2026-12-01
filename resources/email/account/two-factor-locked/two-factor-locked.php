<?php

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );
if ( '' === $durabl_host ) {
	$durabl_host = (string) $data['site'];
}

$durabl_rows = array(
	array( __( 'Time', 'durabl' ), $data['time'] ),
);
if ( '' !== $data['ip'] ) {
	$durabl_rows[] = array( __( 'IP address', 'durabl' ), $data['ip'] );
}
// A link left out for its host ({@see \Durabl\Plugin\TwoFactor\LockedNotice}) drops the row.
if ( '' !== $data['site_url'] ) {
	$durabl_rows[] = array( __( 'Site', 'durabl' ), $data['site_url'] );
}

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Sign-in paused after repeated wrong verification codes', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Sign-in to your account is temporarily paused', 'durabl' ),
	'intro'         => \Durabl\Plugin\Tools\Sentences::join(
		__( 'Sign-in has been temporarily suspended following multiple invalid verification attempts', 'durabl' ),
		__( 'If you do not recognize this activity, change your password and terminate all other active sessions', 'durabl' )
	),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'You are receiving this email because unusual sign-in activity was detected on your account on %s', 'durabl' ),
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
			'rows'    => $durabl_rows,
		),
	),
	'button'        => array(
		'url'   => (string) ( $data['profile_url'] ?? '' ),
		'label' => __( 'Open profile', 'durabl' ),
		'width' => 'full',
	),
);
