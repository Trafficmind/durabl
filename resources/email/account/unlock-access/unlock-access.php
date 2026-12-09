<?php
/**
 * Unlock email for a locked-out administrator: a one-time link that lifts the lockout
 * for the address the request came from ({@see \Durabl\Plugin\Waf\LoginLimit\LockoutUnlock}).
 * The "Additional recovery options" section only links to the admin pages where every lockout is
 * lifted (Login Security → Activity) and the protection is changed (Login Security →
 * Settings): the email itself unlocks nothing beyond the one address.
 *
 * Expects `$data` with `site`, `site_host`, `requested_at`, `ip`, `country_code`,
 * `location`, `reason`, `locked_until` (all already formatted), `expires_minutes` and
 * `unlock_url`, and optionally `unlock_all_url` and `pause_url`; the Location row is left
 * out without a `location`, a "Additional recovery options" row without its link, and the section
 * without both. An account email: no Manage notifications / Unsubscribe line.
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

$durabl_unlock_all_url = (string) ( $data['unlock_all_url'] ?? '' );
$durabl_pause_url      = (string) ( $data['pause_url'] ?? '' );

return array(
	'subject'       => sprintf(
		/* translators: %s: the site's host. */
		__( '[%s] Unlock your account', 'durabl' ),
		$data['site_host']
	),
	'heading'       => __( 'Unlock your access', 'durabl' ),
	'intro'         => __( 'A request was submitted to unlock your access', 'durabl' ),
	'footer_reason' => sprintf(
		/* translators: %s: the site's host name. */
		__( 'You are receiving this email because an account unlock was requested for %s', 'durabl' ),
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
	'button'        => array(
		'url'   => (string) ( $data['unlock_url'] ?? '' ),
		'label' => __( 'Unlock access', 'durabl' ),
		'width' => 'full',
	),
	'data'          => array(
		'no_action'              => \Durabl\Plugin\Tools\Sentences::close( __( 'If you did not initiate this request, no action is required', 'durabl' ) ),
		'note'                   => \Durabl\Plugin\Tools\Sentences::join(
			sprintf(
				/* translators: %s: minutes until the unlock link expires. */
				_n( 'This link is valid for %s minute and can only be used once', 'This link is valid for %s minutes and can only be used once', (int) $data['expires_minutes'], 'durabl' ),
				number_format_i18n( (int) $data['expires_minutes'] )
			),
			\Durabl\Plugin\Tools\Sentences::close( __( 'It applies to the requesting IP address only', 'durabl' ) )
		),
		'still_locked_out'       => '' !== $durabl_unlock_all_url || '' !== $durabl_pause_url,
		'still_locked_out_title' => __( 'Additional recovery options', 'durabl' ),
		'unlock_all_url'         => $durabl_unlock_all_url,
		'unlock_all_title'       => __( 'Unlock all IP addresses', 'durabl' ),
		'unlock_all_description' => \Durabl\Plugin\Tools\Sentences::close( __( 'Remove all active IP address lockouts', 'durabl' ) ),
		'unlock_all_label'       => __( 'Unlock all', 'durabl' ),
		'options_divider'        => '' !== $durabl_unlock_all_url && '' !== $durabl_pause_url,
		'pause_url'              => $durabl_pause_url,
		'pause_title'            => __( 'Pause sign-in protection', 'durabl' ),
		'pause_description'      => \Durabl\Plugin\Tools\Sentences::close( __( 'Temporarily disable sign-in lockouts for one hour', 'durabl' ) ),
		'pause_label'            => __( 'Pause for 1 hour', 'durabl' ),
	),
);
