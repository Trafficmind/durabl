<?php
/**
 * The "Send test email" message for the notification recipients.
 *
 * Expects `$data` with `site_host`, `sent_at` (formatted), `footer_reason`
 * and `manage_url`.
 */

defined( 'ABSPATH' ) || exit;

return array(
	'subject'       => sprintf(
		/* translators: 1: the site's host, 2: the "[Test]" marker. */
		__( '[%1$s] %2$s Email notifications are set up', 'durabl' ),
		$data['site_host'],
		/* translators: subject marker of a delivery test. */
		__( '[Test]', 'durabl' )
	),
	'heading'       => __( 'Test email from Durabl', 'durabl' ),
	'intro'         => \Durabl\Plugin\Tools\Sentences::join(
		__( 'Email notifications are configured correctly', 'durabl' ),
		__( 'No action is required', 'durabl' )
	),
	'footer_reason' => (string) $data['footer_reason'],
	'tables'        => array(
		'details' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 120,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => array(
				array( __( 'Site', 'durabl' ), (string) $data['site_host'] ),
				array( __( 'Sent', 'durabl' ), (string) $data['sent_at'] ),
			),
		),
	),
	'data'          => array(
		'manage_url' => (string) ( $data['manage_url'] ?? '' ),
	),
);
