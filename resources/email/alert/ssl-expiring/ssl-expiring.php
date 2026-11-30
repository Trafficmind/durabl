<?php
/**
 * Certificate alert for site administrators: the SSL certificate the edge serves for
 * the site expires soon, or has expired.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\SslExpiringReport::template()}.
 */

defined( 'ABSPATH' ) || exit;

return array(
	'subject'       => (string) $data['subject'],
	'heading'       => (string) $data['heading'],
	'intro'         => (string) $data['intro'],
	'footer_reason' => (string) $data['footer_reason'],
	'tables'        => array(
		'details' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 173,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => (array) ( $data['details'] ?? array() ),
		),
	),
	'data'          => array(
		'certificate_label' => __( 'View certificate', 'durabl' ),
		'certificate_url'   => (string) ( $data['certificate_url'] ?? '' ),
		'manage_url'        => (string) ( $data['manage_url'] ?? '' ),
	),
);
