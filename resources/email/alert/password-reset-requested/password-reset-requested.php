<?php
/**
 * Password reset alert for the site's notification recipients.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\PasswordResetReport::template()}.
 * A detail without a value is left out.
 */

defined( 'ABSPATH' ) || exit;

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
		'details' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 112,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => $durabl_details,
		),
	),
	'button'        => array(
		'url'   => (string) ( $data['audit_url'] ?? '' ),
		'label' => __( 'View audit log', 'durabl' ),
		'width' => 'auto',
	),
);
