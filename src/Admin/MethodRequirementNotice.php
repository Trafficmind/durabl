<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Access\SubsiteAccessPolicy;
use Durabl\Plugin\LoginSecurity\CustomerSurface;
use Durabl\Plugin\LoginSecurity\EnrollmentStatsProvider;
use Durabl\Plugin\LoginSecurity\MethodRequirement;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * "Your role will require a second factor from <date>" — the warning inside the grace
 * period, and the one thing that keeps that period from being a silent countdown.
 *
 * Without it the deadline is invisible: the sign-in works on day one and on day nine,
 * and on day eleven the person is handed a setup wizard instead of the screen they came
 * for. The reminder email is the other channel, but it is sent by hand and may never be
 * read.
 *
 * **It is about the reader's own account**, which is what makes it the one notice here
 * with no `Scope` gate: the person who has to act is usually a subsite editor, who never
 * opens Network Admin. Registered on both hooks for the same reason — exactly one fires
 * per request, and either may be the one this account is looking at.
 *
 * **Not dismissible.** A deadline that can be waved away is a deadline nobody sees, and
 * this one ends in being unable to sign in. It disappears by being satisfied: the moment
 * the requirement is met nothing renders. Where a role requires both methods, a passkey
 * meets it only once the account's password sign-in is off
 * ({@see MethodRequirement::for_user()}), which is why that sentence names the pair.
 */
class MethodRequirementNotice {

	/** The page suffix the call to action points at, as `Admin::pages()` declares it. */
	private const PAGE = 'login-security';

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
		// Exactly one fires per request — core gates `admin_notices` on
		// `! is_network_admin()` — so registering both is how the notice follows the
		// account rather than the admin it happens to be in.
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'network_admin_notices', array( $this, 'render' ) );
	}

	public function render(): void {
		$user = wp_get_current_user();

		if ( ! $user instanceof \WP_User || 0 === $user->ID ) {
			return;
		}

		// The cheap probe first: nothing has been required of an account that has never
		// stood at the login form, and this runs on every admin page of every request.
		if ( ! MethodRequirement::grace_started( $user->ID ) ) {
			return;
		}

		$requirement = MethodRequirement::for_user(
			$user,
			$this->passkeys->count_for_user( $user->ID ) > 0,
			$this->two_factor->is_enabled( $user->ID )
		);

		if ( ! $requirement->owed ) {
			return;
		}

		// Red, and the words about losing access, only where the gate will actually
		// refuse the sign-in. A demand it cannot enforce — a passkey, which no login page
		// can enrol — is still real and still reported, but saying "you will not be able
		// to sign in" about it would be a threat the installation does not carry out.
		$locks_out = $requirement->enforceable();

		printf(
			'<div class="notice %1$s"><p>%2$s%3$s</p></div>',
			esc_attr( $locks_out ? 'notice-error' : 'notice-warning' ),
			esc_html( self::sentence( $requirement, $locks_out ) ),
			wp_kses_post( $this->call_to_action( $user, $requirement ) )
		);
	}

	/**
	 * What is missing and by when.
	 *
	 * The deadline is an **absolute date**, never "N days left": the same page can be
	 * read tomorrow, and a countdown rendered once is wrong from the second it is shown.
	 *
	 * Public because the shop says the same thing after a sign-in
	 * (`LoginSecurity\WooCommerce\ShopGraceNotice`), and the two must never disagree.
	 */
	public static function sentence( MethodRequirement $requirement, bool $locks_out ): string {
		$passkeys = in_array( EnrollmentStatsProvider::PASSKEYS, $requirement->methods, true );
		$factor   = in_array( EnrollmentStatsProvider::TWO_FACTOR, $requirement->methods, true );

		if ( $locks_out ) {
			if ( $passkeys && ! $factor ) {
				return __( 'Your role requires a passkey to sign in, and this account does not have one. You will not be able to sign in again until you add one.', 'durabl' );
			}

			if ( $factor && ! $passkeys ) {
				return __( 'Your role requires two-factor authentication, and this account does not have it. You will not be able to sign in again until you set it up.', 'durabl' );
			}

			return __( 'Your role requires two-factor authentication, or a passkey with password sign-in turned off, and this account has neither. You will not be able to sign in again until you set one up.', 'durabl' );
		}

		$deadline = $requirement->announced_deadline();

		// Past the date but not enforceable, and not started at all, read the same way:
		// the deadline is not a fact to plan around, so the sentence names what is
		// missing without one. The self-service screens make the same choice from the
		// same method (`MethodRequirement::describe()`).
		if ( null === $deadline ) {
			if ( $passkeys && ! $factor ) {
				return __( 'Your role requires a passkey to sign in, and this account does not have one', 'durabl' );
			}

			if ( $factor && ! $passkeys ) {
				return __( 'Your role requires two-factor authentication, and this account does not have it set up', 'durabl' );
			}

			return __( 'Your role requires two-factor authentication, or a passkey with password sign-in turned off, and this account has neither', 'durabl' );
		}

		$when = MethodRequirement::format_deadline( $deadline );

		if ( $passkeys && ! $factor ) {
			/* translators: %s: date and time the requirement starts, in the site's format. */
			return sprintf( __( 'Your role will require a passkey to sign in from %s. This account does not have one yet.', 'durabl' ), $when );
		}

		if ( $factor && ! $passkeys ) {
			/* translators: %s: date and time the requirement starts, in the site's format. */
			return sprintf( __( 'Your role will require two-factor authentication from %s. This account does not have it set up yet.', 'durabl' ), $when );
		}

		/* translators: %s: date and time the requirement starts, in the site's format. */
		return sprintf( __( 'Your role will require two-factor authentication, or a passkey with password sign-in turned off, from %s. This account has neither yet.', 'durabl' ), $when );
	}

	/**
	 * The link to the screen that fixes it, or `''` where there is none.
	 *
	 * An account that manages its methods from My Account
	 * ({@see CustomerSurface::uses_account_page()}) is sent there. Otherwise it is the
	 * Login Security tab — except on a subsite whose policy withholds that page, which
	 * leaves the person nothing to click: the page is not registered there, so WordPress
	 * answers its slug with `wp_die()`. The warning still stands; it just stops promising
	 * a way out it cannot give.
	 */
	private function call_to_action( \WP_User $user, MethodRequirement $requirement ): string {
		if ( CustomerSurface::uses_account_page( $user ) ) {
			$url = CustomerSurface::manage_url(
				$user,
				self::passkeys_only( $requirement ) ? CustomerSurface::SECTION_PASSKEYS : CustomerSurface::SECTION_TWO_FACTOR
			);
		} elseif ( SubsiteAccessPolicy::page_allowed( self::PAGE ) ) {
			$url = add_query_arg(
				'subpage',
				self::passkeys_only( $requirement ) ? 'passkeys' : 'my-2fa',
				Scope::admin_url( Scope::SITE, 'admin.php?page=durabl-' . self::PAGE )
			);
		} else {
			return '';
		}

		return sprintf(
			' <a href="%1$s">%2$s</a>',
			esc_url( $url ),
			esc_html( self::action_label( $requirement ) )
		);
	}

	/**
	 * Whether a passkey is the only way to satisfy the requirement — the case the link
	 * points at the Passkeys section rather than at two-factor authentication.
	 */
	public static function passkeys_only( MethodRequirement $requirement ): bool {
		return array( EnrollmentStatsProvider::PASSKEYS ) === $requirement->methods;
	}

	/** The link's label, matching the section {@see self::passkeys_only()} points at. */
	public static function action_label( MethodRequirement $requirement ): string {
		return self::passkeys_only( $requirement ) ? __( 'Add a passkey', 'durabl' ) : __( 'Set up now', 'durabl' );
	}
}
