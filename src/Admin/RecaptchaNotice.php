<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaGate;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * The two wp-admin notices about reCAPTCHA, shown where its settings live — the network
 * admin on a network, the one admin on single-site — to those who can change them:
 *
 * - **test mode is on**: scores are recorded and nothing is refused, which is easy to
 *   forget once the threshold has been chosen;
 * - **verification keeps failing**: Google could not be asked repeatedly
 *   ({@see RecaptchaGate::unavailable_since()}), so every sign-in is being confirmed by
 *   email. Under fail-closed this is the state that can lock everyone out if mail fails
 *   too, so it is raised rather than left to the log.
 *
 * Neither stores anything: both re-read their state on every render and clear themselves.
 */
class RecaptchaNotice {

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'network_admin_notices', array( $this, 'render' ) );
	}

	public function render(): void {
		if ( ! Scope::served_here( Scope::NETWORK ) || ! Scope::permitted( Scope::NETWORK ) || ! RecaptchaPolicy::is_enabled() ) {
			return;
		}

		$link = Scope::admin_url( Scope::NETWORK, 'admin.php?page=durabl-login-security&subpage=settings' );

		if ( RecaptchaPolicy::test_mode() ) {
			printf(
				'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'reCAPTCHA is in test mode. Scores are recorded, but requests are not blocked.', 'durabl' ),
				esc_url( $link ),
				esc_html__( 'Review the reCAPTCHA settings', 'durabl' )
			);
		}

		if ( null !== RecaptchaGate::unavailable_since() ) {
			printf(
				'<div class="notice notice-error"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'reCAPTCHA could not verify sign-ins and registrations recently. Check the secret key and the server\'s connection to Google.', 'durabl' ),
				esc_url( $link ),
				esc_html__( 'Review the reCAPTCHA settings', 'durabl' )
			);
		}
	}
}
