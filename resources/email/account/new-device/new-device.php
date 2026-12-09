<?php

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );
$durabl_rows = array(
	array( __( 'Time', 'durabl' ), $data['time'] ),
	array( __( 'IP address', 'durabl' ), $data['ip'] ),
);

if ( '' !== $data['country'] ) {
	$durabl_rows[] = array(
		__( 'Location', 'durabl' ),
		\Durabl\Plugin\Notifications\Report\ReportFormat::place(
			\Durabl\Plugin\Notifications\Report\ReportFormat::country( (string) $data['country'], get_locale() ),
			(string) ( $data['city'] ?? '' ),
			(string) ( $data['region'] ?? '' )
		),
	);
}

$durabl_rows[] = array( __( 'Browser', 'durabl' ), $data['browser'] );
$durabl_rows[] = array( __( 'Operating system', 'durabl' ), $data['os'] );
$durabl_rows[] = array( __( 'Site', 'durabl' ), $data['site_url'] );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] New device sign-in to your administrator account', 'durabl' ),
		$durabl_host
	),
	'heading'       => __( 'New sign-in to your administrator account', 'durabl' ),
	'intro'         => \Durabl\Plugin\Tools\Sentences::join(
		__( 'Your administrator account was accessed from a new device', 'durabl' ),
		__( 'If you do not recognize this activity, change your password and terminate all other active sessions', 'durabl' )
	),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'You are receiving this email because a new sign-in to your account on %s was detected', 'durabl' ),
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
	'button'        => array(
		'url'   => (string) ( $data['profile_url'] ?? '' ),
		'label' => __( 'Open profile', 'durabl' ),
		'width' => 'full',
	),
);
