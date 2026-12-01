<?php
/**
 * New sign-in alert for the site's notification recipients: an account with a monitored
 * role signed in.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\NewSignInReport::template()}:
 * `subject`, `heading`, `intro`, `intro_strong` (the previous sign-in's date and place, set at weight 500)
 * and `intro_after`, cut from one sentence, `footer_reason`, `details` (label, value and, for the location,
 * its ISO country code; a row without a value is left out), the row lists `sessions`
 * (`signed_in`, `country_code`, `location`, `device`) and `attempts` (`time`, `ip`,
 * `country_code`, `location`, `success`), `sign_out_url` ('' without one), `review_url` and
 * `manage_url`. An empty list drops its section.
 * `graphics` may carry the `map` image from `Notifications\Graphics\EmailGraphics`; without it
 * the email has no map.
 */

defined( 'ABSPATH' ) || exit;

$durabl_rows = static function ( string $key, callable $row ) use ( $data ): array {
	return array_map( $row, $data[ $key ] ?? array() );
};

$durabl_location = static function ( array $row ): array {
	return array(
		'text' => (string) $row['location'],
		'flag' => (string) $row['country_code'],
	);
};

$durabl_details = array();
foreach ( (array) ( $data['details'] ?? array() ) as $durabl_detail ) {
	if ( '' === (string) ( $durabl_detail[1] ?? '' ) ) {
		continue;
	}
	$durabl_details[] = array(
		(string) $durabl_detail[0],
		isset( $durabl_detail[2] ) ? array(
			'text' => (string) $durabl_detail[1],
			'flag' => (string) $durabl_detail[2],
		) : (string) $durabl_detail[1],
	);
}

return array(
	'subject'       => (string) $data['subject'],
	'heading'       => (string) $data['heading'],
	'intro'         => (string) $data['intro'],
	'intro_strong'  => (string) ( $data['intro_strong'] ?? '' ),
	'intro_after'   => (string) ( $data['intro_after'] ?? '' ),
	'footer_reason' => (string) $data['footer_reason'],
	'tables'        => array(
		'details'  => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 149,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => $durabl_details,
		),
		'sessions' => array(
			'columns' => array(
				array(
					'label' => __( 'Signed in (UTC)', 'durabl' ),
					'width' => 147,
				),
				array(
					'label'    => __( 'Location', 'durabl' ),
					'width'    => 220,
					'truncate' => true,
					'small'    => true,
				),
				array(
					'label' => __( 'Device', 'durabl' ),
					'width' => 181,
				),
			),
			'rows'    => $durabl_rows(
				'sessions',
				static function ( array $row ) use ( $durabl_location ): array {
					return array( $row['signed_in'], $durabl_location( $row ), $row['device'] );
				}
			),
		),
		'attempts' => array(
			'columns' => array(
				array(
					'label' => __( 'Time (UTC)', 'durabl' ),
					'width' => 143,
				),
				array(
					'label'    => __( 'IP address', 'durabl' ),
					'width'    => 154,
					'truncate' => true,
				),
				array(
					'label'    => __( 'Location', 'durabl' ),
					'width'    => 155,
					'truncate' => true,
					'small'    => true,
				),
				array(
					'label' => __( 'Result', 'durabl' ),
					'width' => 96,
				),
			),
			'rows'    => $durabl_rows(
				'attempts',
				static function ( array $row ) use ( $durabl_location ): array {
					return array(
						$row['time'],
						$row['ip'],
						$durabl_location( $row ),
						$row['success'] ? __( 'Success', 'durabl' ) : __( 'Failed', 'durabl' ),
					);
				}
			),
		),
	),
	'graphics'      => array(
		'map' => array(
			'alt' => __( 'Map of where the sign-in came from', 'durabl' ),
		),
	),
	'data'          => array(
		'sessions_title' => __( 'Active sessions', 'durabl' ),
		'attempts_title' => __( 'Recent sign-in attempts', 'durabl' ),
		'sign_out_label' => __( 'Sign out user', 'durabl' ),
		'review_label'   => __( 'View sign-in activity', 'durabl' ),
	),
);
