<?php
/**
 * Reputation alert for the IP address the site is hosted on, newly listed by a blocklist.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\IpBlocklistedReport::template()}.
 * An empty provider table is left out.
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
					'width' => 159,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => (array) ( $data['summary'] ?? array() ),
		),
		'checks'  => array(
			'columns' => array(
				array( 'label' => __( 'Blocklist', 'durabl' ) ),
				array(
					'label' => __( 'Status', 'durabl' ),
					'width' => 139,
					'align' => 'center',
				),
			),
			'rows'    => array_map(
				static function ( array $check ): array {
					if ( 'listed' === $check['status'] ) {
						$status = array(
							'text' => __( 'Listed', 'durabl' ),
							'pill' => 'critical',
						);
					} elseif ( 'unchecked' === $check['status'] ) {
						$status = array(
							'text' => __( 'Couldn’t check', 'durabl' ),
							'pill' => 'neutral',
						);
					} else {
						$status = array(
							'text' => __( 'Not listed', 'durabl' ),
							'icon' => 'check',
						);
					}

					return array(
						array(
							'text'       => $check['name'],
							'avatar'     => $check['initials'],
							'background' => $check['background'],
							'color'      => $check['color'],
						),
						$status,
					);
				},
				(array) ( $data['checks'] ?? array() )
			),
		),
	),
	'data'          => array(
		'checks_title'     => __( 'IP address reputation', 'durabl' ),
		'reputation_url'   => (string) ( $data['reputation_url'] ?? '' ),
		'reputation_label' => __( 'View IP reputation', 'durabl' ),
		'removal_url'      => (string) ( $data['removal_url'] ?? '' ),
		'removal_label'    => __( 'Removal instructions', 'durabl' ),
		'manage_url'       => (string) ( $data['manage_url'] ?? '' ),
	),
);
