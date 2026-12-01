<?php
/**
 * Alert that the Durabl plugin was deactivated, so its protection stopped.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\PluginDeactivatedReport::template()}.
 */

defined( 'ABSPATH' ) || exit;

return array(
	'subject'       => (string) $data['subject'],
	'heading'       => (string) $data['heading'],
	'intro'         => (string) $data['intro'],
	'footer_reason' => (string) $data['footer_reason'],
	'tables'        => array(
		'summary' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 147,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => (array) ( $data['summary'] ?? array() ),
		),
	),
	'button'        => array(
		'url'   => (string) ( $data['plugins_url'] ?? '' ),
		'label' => __( 'Manage plugins', 'durabl' ),
		'width' => 'auto',
	),
	'data'          => array(
		'manage_url' => (string) ( $data['manage_url'] ?? '' ),
	),
);
