<?php
/**
 * Account alert: an account became an administrator or a super admin.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\NewAdministratorReport::template()}.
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
					'width' => 116,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => (array) ( $data['summary'] ?? array() ),
		),
	),
	'data'          => array(
		'remove_label' => __( 'Remove administrator privileges', 'durabl' ),
		'remove_url'   => (string) ( $data['remove_url'] ?? '' ),
		'user_label'   => __( 'View user', 'durabl' ),
		'user_url'     => (string) ( $data['user_url'] ?? '' ),
		'manage_url'   => (string) ( $data['manage_url'] ?? '' ),
	),
);
