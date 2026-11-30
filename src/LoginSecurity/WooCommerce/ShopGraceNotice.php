<?php

namespace Durabl\Plugin\LoginSecurity\WooCommerce;

use Durabl\Plugin\Admin\MethodRequirementNotice;
use Durabl\Plugin\LoginSecurity\CustomerSurface;
use Durabl\Plugin\LoginSecurity\MethodRequirement;
use Durabl\Plugin\LoginSecurity\SignInContext;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * Queues required-method grace-period notices after sign-in through the shop.
 *
 * Uses the administrator notice's absolute deadline and links to the customer's My Account
 * security section when available. Registered only while this blog's integration applies.
 */
class ShopGraceNotice {

	/** @var PasskeyRepository */
	private $passkeys;
	/** @var TwoFactorService */
	private $two_factor;

	public function __construct(
		PasskeyRepository $passkeys,
		TwoFactorService $two_factor
	) {
		$this->passkeys   = $passkeys;
		$this->two_factor = $two_factor;
	}

	public function register(): void {
		add_action( 'wp_login', array( $this, 'queue' ), 20, 2 );
	}

	/**
	 * `wp_login`: queues the notice for a shop sign-in inside its grace period.
	 *
	 * @param string         $user_login
	 * @param \WP_User|mixed $user
	 */
	public function queue( $user_login, $user = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- the action's signature.
		if ( ! $user instanceof \WP_User || ! SignInContext::is_shop_sign_in() || ! MethodRequirement::grace_started( $user->ID ) ) {
			return;
		}

		$requirement = MethodRequirement::for_user(
			$user,
			function () use ( $user ): bool {
				return $this->passkeys->count_for_user( $user->ID ) > 0;
			},
			$this->two_factor->is_enabled( $user->ID )
		);

		// Inside the grace period only: past it the sign-in would not have got this far,
		// and a requirement nobody can be held to has no date to announce.
		if ( ! $requirement->owed || null === $requirement->announced_deadline() ) {
			return;
		}

		$message = esc_html( MethodRequirementNotice::sentence( $requirement, false ) );

		if ( CustomerSurface::uses_account_page( $user ) ) {
			$message .= sprintf(
				' <a href="%1$s">%2$s</a>',
				esc_url( CustomerSurface::manage_url( $user, MethodRequirementNotice::passkeys_only( $requirement ) ? CustomerSurface::SECTION_PASSKEYS : CustomerSurface::SECTION_TWO_FACTOR ) ),
				esc_html( MethodRequirementNotice::action_label( $requirement ) )
			);
		}

		self::add_notice( $message );
	}

	/**
	 * A notice that outlives the redirect after a sign-in.
	 *
	 * WooCommerce keeps notices in its session, and a guest's session is saved under a
	 * guest id the browser may hold no cookie for; the next — signed-in — request would
	 * then read the account's own session and never see it. Setting the session cookie
	 * now is what lets WooCommerce carry the guest session over to the account on that
	 * request. A sign-in over REST (the passkey button) has no session at all yet, so one
	 * is started.
	 */
	private static function add_notice( string $message ): void {
		if ( ! function_exists( 'wc_add_notice' ) || ! function_exists( 'WC' ) || 0 === did_action( 'woocommerce_init' ) ) {
			return;
		}

		$shop = WC();

		if ( ! is_object( $shop ) ) {
			return;
		}

		if ( empty( $shop->session ) && method_exists( $shop, 'initialize_session' ) ) {
			$shop->initialize_session();
		}

		$session = $shop->session ?? null;

		if ( ! $session ) {
			return;
		}

		wc_add_notice( $message, 'notice' );

		if ( is_object( $session ) && method_exists( $session, 'set_customer_session_cookie' ) ) {
			$session->set_customer_session_cookie( true );
		}
	}
}
