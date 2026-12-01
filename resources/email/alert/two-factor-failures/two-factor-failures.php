<?php
/**
 * Two-factor alert for the site's notification recipients.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\TwoFactorFailuresReport::template()}.
 * A detail without a value and an empty attempts table are left out.
 */

defined( 'ABSPATH' ) || exit;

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
	'footer_reason' => (string) $data['footer_reason'],
	'tables'        => array(
		'details'  => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 196,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => $durabl_details,
		),
		'attempts' => array(
			'columns' => array(
				array(
					'label' => __( 'Time (UTC)', 'durabl' ),
					'width' => 143,
				),
				array(
					'label' => __( 'IP address', 'durabl' ),
					'width' => 164,
				),
				array(
					'label'    => __( 'Location', 'durabl' ),
					'truncate' => true,
				),
			),
			'rows'    => array_map(
				static function ( array $attempt ) use ( $durabl_location ): array {
					return array( $attempt['time'], $attempt['ip'], $durabl_location( $attempt ) );
				},
				(array) ( $data['attempts'] ?? array() )
			),
		),
	),
	'data'          => array(
		'attempts_title'  => __( 'Recent verification attempts', 'durabl' ),
		'review_label'    => __( 'View account', 'durabl' ),
		'terminate_label' => __( 'Terminate all sessions', 'durabl' ),
		'terminate_url'   => (string) ( $data['terminate_url'] ?? '' ),
	),
);
