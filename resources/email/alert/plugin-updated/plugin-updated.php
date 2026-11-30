<?php
/**
 * Update notice for site administrators: Durabl was updated to a new version,
 * by any method.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\PluginUpdatedReport::template()}.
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
					'width' => 157,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => (array) ( $data['details'] ?? array() ),
		),
	),
	'data'          => array(
		'changelog_label' => __( 'View changelog', 'durabl' ),
		'changelog_url'   => (string) ( $data['changelog_url'] ?? '' ),
		'manage_url'      => (string) ( $data['manage_url'] ?? '' ),
	),
);
