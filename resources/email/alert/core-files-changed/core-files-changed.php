<?php
/**
 * Scan alert for WordPress core files that differ from the official release.
 *
 * Expects `$data` from {@see \Durabl\Plugin\Notifications\Report\CoreFilesChangedReport::template()}.
 * An empty file table and an unavailable scan time are left out.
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
		'files'   => array(
			'columns' => array(
				array(
					'label' => __( 'Severity', 'durabl' ),
					'width' => 110,
				),
				array(
					'label'    => __( 'Finding', 'durabl' ),
					'regular'  => true,
					'truncate' => true,
				),
			),
			'rows'    => (array) ( $data['files'] ?? array() ),
		),
	),
	'data'          => array(
		'files_title'  => __( 'Changed files', 'durabl' ),
		'files_note'   => (string) ( $data['files_note'] ?? '' ),
		'review_label' => __( 'Review changes', 'durabl' ),
		'review_url'   => (string) ( $data['review_url'] ?? '' ),
		'manage_url'   => (string) ( $data['manage_url'] ?? '' ),
	),
);
