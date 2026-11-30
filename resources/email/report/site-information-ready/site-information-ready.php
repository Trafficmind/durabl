<?php
/**
 * Site information report ready: the PDF the recipient asked for is attached
 * to this email. There is no button and no link: the report is never stored,
 * so nothing could be downloaded later.
 *
 * Expects `$data` with `site`, `site_host`, `file_name` and `file_size`
 * (already formatted). A reply to the recipient's own request: no Manage
 * notifications / Unsubscribe line.
 */

defined( 'ABSPATH' ) || exit;

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Your site information report is ready', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Your site information report is ready', 'durabl' ),
	'intro'         => sprintf(
		/* translators: %s: the site's host name. */
		__( 'The site information report you requested for %s is attached to this email', 'durabl' ),
		$data['site_host']
	),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'you requested a site information report for %s', 'durabl' ),
		$data['site_host']
	),
	'data'          => array(
		'note'       => __( 'The report describes how this server is configured. It masks recognized addresses, paths and credentials, but some secrets or other sensitive values may remain. Review it before sharing and share it only with people you trust, such as Durabl support', 'durabl' ),
		'file_name'  => $data['file_name'],
		'file_label' => sprintf(
			/* translators: %s: the report file's size, e.g. "1.4 MB". */
			__( 'PDF · %s', 'durabl' ),
			$data['file_size']
		),
	),
);
