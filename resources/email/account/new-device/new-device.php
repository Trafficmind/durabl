<?php

defined( 'ABSPATH' ) || exit;

$durabl_host = (string) ( $data['site_host'] ?? wp_parse_url( (string) ( $data['site_url'] ?? '' ), PHP_URL_HOST ) );
$durabl_rows = array(
	array( __( 'Time', 'durabl' ), $data['time'] ),
	array( __( 'IP address', 'durabl' ), $data['ip'] ),
);

if ( '' !== $data['country'] ) {
	$durabl_rows[] = array(
		__( 'Country', 'durabl' ),
		array(
			'text' => \Durabl\Plugin\Notifications\Report\ReportFormat::country( (string) $data['country'], get_locale() ),
			'flag' => $data['country'],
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
	'intro'         => sprintf(
		/* translators: %s: the site's host name. */
		__( 'Your administrator account on %s was signed in to from a device it has not been used on before.', 'durabl' ),
		$durabl_host
	) . ' ' . __( 'If this was you, no action is needed. If this was not you, change your password and sign out of all other sessions.', 'durabl' ),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'your administrator account on %s signed in from a new device', 'durabl' ),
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
