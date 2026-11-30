<?php
/**
 * Unlock email for a locked-out administrator: a one-time link that lifts the lockout
 * for the address the request came from ({@see \Durabl\Plugin\Waf\LoginLimit\LockoutUnlock}).
 * Unlocking every address or pausing the protection stays on the admin screen and never
 * belongs here.
 *
 * Expects `$data` with `site`, `site_host`, `requested_at`, `ip`, `country_code`,
 * `location`, `reason`, `locked_until` (all already formatted), `expires_minutes` and
 * `unlock_url`; the Location row is left out without a `location`. An account email: no
 * Manage notifications / Unsubscribe line.
 */

defined( 'ABSPATH' ) || exit;

$durabl_rows = array(
	array( __( 'Requested at', 'durabl' ), $data['requested_at'] ),
	array( __( 'IP address', 'durabl' ), $data['ip'] ),
);
if ( '' !== $data['location'] ) {
	$durabl_rows[] = array(
		__( 'Location', 'durabl' ),
		array(
			'text' => $data['location'],
			'flag' => $data['country_code'],
		),
	);
}
$durabl_rows[] = array( __( 'Locked out because', 'durabl' ), $data['reason'] );
$durabl_rows[] = array( __( 'Locked until', 'durabl' ), $data['locked_until'] );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Unlock your account', 'durabl' ),
		$data['site_host']
	),
	'heading'       => sprintf(
		/* translators: %s: the site's host name. */
		__( 'Unlock your access to %s', 'durabl' ),
		$data['site_host']
	),
	'intro'         => sprintf(
		/* translators: %s: the site's host name. */
		__( 'Someone asked to regain access to %s. Use the button below if this was you. If you did not request this email, you can safely ignore it', 'durabl' ),
		$data['site_host']
	),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'an unlock was requested for your account on %s', 'durabl' ),
		$data['site_host']
	),
	'tables'        => array(
		'details' => array(
			'head'    => false,
			'columns' => array(
				array(
					'label' => '',
					'width' => 185,
					'tone'  => 'label',
				),
				array( 'label' => '' ),
			),
			'rows'    => $durabl_rows,
		),
	),
	'data'          => array(
		'unlock_label' => __( 'Unlock my access', 'durabl' ),
		'note'         => \Durabl\Plugin\Tools\Sentences::join(
			sprintf(
				/* translators: %s: minutes until the unlock link expires. */
				_n( 'The link works once and expires in %s minute.', 'The link works once and expires in %s minutes.', (int) $data['expires_minutes'], 'durabl' ),
				number_format_i18n( (int) $data['expires_minutes'] )
			),
			__( 'It removes the lockout for this IP address only.', 'durabl' )
		),
	),
);
