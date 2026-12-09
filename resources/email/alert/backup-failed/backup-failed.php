<?php
/**
 * Backup alert for site administrators: a scheduled database backup did not
 * finish.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\DatabaseBackupFailedReport::template()}.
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
					'width' => 150,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => array(
				array( __( 'Failed', 'durabl' ), $data['failed_at'] ),
				array(
					// The design wraps a long reason and keeps its label on the first line.
					array(
						'text'   => __( 'Reason', 'durabl' ),
						'valign' => 'top',
					),
					array(
						'text' => $data['reason'],
						'tone' => 'critical',
					),
				),
				array(
					/* translators: A table row label; the line break is kept. */
					array( 'lines' => explode( "\n", __( "Last successful\nbackup", 'durabl' ) ) ),
					$data['last_success'],
				),
			),
		),
	),
	'data'          => array(
		'settings_label' => __( 'Backup settings', 'durabl' ),
	),
);
