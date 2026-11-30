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
	'heading'       => __( 'Repeated wrong verification codes', 'durabl' ),
	'intro'         => sprintf(
		/* translators: %s: the site's host name. */
		__( 'Someone entered your password on %s, then several wrong verification codes, so sign-ins to your account are paused for a while.', 'durabl' ),
		$durabl_host
	) . ' ' . __( 'If this was not you, someone knows your password: change it as soon as you can sign in again.', 'durabl' ),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'sign-ins to your account on %s were paused', 'durabl' ),
		$durabl_host
	),
	'tables'        => array(
		'details' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 172,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => $durabl_rows,
		),
	),
	'data'          => array(
		'action_label' => __( 'Review your profile', 'durabl' ),
	),
);
