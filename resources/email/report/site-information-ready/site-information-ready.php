<?php
/**
 * Site information report ready: the PDF the recipient asked for is attached
 * to this email. The email is the heading and the intro alone: no button, no
 * link and no file card, since the report is never stored and the attachment
 * names itself.
 *
 * Expects `$data` with `site` and `site_host`. A reply to the recipient's own
 * request: no Manage notifications / Unsubscribe line.
 */

defined( 'ABSPATH' ) || exit;

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Your site information report is ready', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Your site information report is ready', 'durabl' ),
	'intro'         => \Durabl\Plugin\Tools\Sentences::join(
		__( 'The requested site information report is attached', 'durabl' ),
		__( 'This report may contain sensitive configuration information. Share it only with trusted recipients', 'durabl' )
	),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'You are receiving this email because a site information report was requested for %s', 'durabl' ),
		$data['site_host']
	),
);
