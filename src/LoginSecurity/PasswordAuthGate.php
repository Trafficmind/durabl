<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopPasskeyButton;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopScreen;
use Durabl\Plugin\Repository\PasskeyRepository;

defined( 'ABSPATH' ) || exit;

/**
 * "Passkeys only": the half of that choice that actually refuses a password.
 *
 * **Hooked on `wp_authenticate_user`, not on `authenticate`.** Core calls it from
 * `wp_authenticate_username_password()` and `wp_authenticate_email_password()` — after
 * the account is resolved and before its password is checked — and from nowhere else.
 * That is exactly the set this switch is about: an application password authenticates
 * through `wp_authenticate_application_password()`, which never reaches here, and the
 * passkey sign-in hands the `authenticate` chain a resolved account before core's
 * password callbacks run ({@see PasskeySession}), so they return it without calling this
 * filter. Hooking
 * the broader `authenticate` filter would have to tell those apart afterwards, and
 * getting that wrong means either a switch that leaks or a REST client locked out by a
 * setting that never mentioned it.
 *
 * **It refuses before the password is checked**, which is also why the message must not
 * say whether the password was right: this runs for a correct guess and a wrong one
 * alike, and the difference is not this filter's to reveal. It does say that the account
 * exists and signs in by passkey, so while the installation masks login errors the
 * refusal is masked like an unknown username
 * ({@see \Durabl\Plugin\Waf\LoginLimit\LoginHardening::mask_login_error()}
 * lists {@see self::ERROR_CODE}) and keeps this code in the error's data.
 *
 * **Every credential counts, on every blog** — the answer Wordfence gives too. Counting
 * only the ones usable on the serving blog (`passkeys.rp_id`) looked kinder on a
 * subdomain network, where a passkey belongs to the blog it was registered on, but the
 * auth cookie does not: core gives a subdomain network one `COOKIE_DOMAIN` for every
 * blog, so a password accepted on blog B signs the account in on the main site and in
 * Network Admin too, and "passkeys only" protected nothing. The cost is accepted: on a
 * network whose blogs do not share a passkey, the account signs in by passkey on its own
 * blog — or turns the password back on through a reset, which the refusal names.
 *
 * **A trusted address is let through** ({@see GeneralPolicy::request_trusted()}): the
 * list's label promises it skips passkey requirements, and the stored preference is not
 * touched, so only that sign-in is affected.
 *
 * **Two guards keep the switch from being a lock with no key, and they answer different
 * losses.** {@see PasskeyPolicy::password_auth_enabled()} covers the credential being
 * *removed* — an account with none left keeps its password whatever the flag says. What
 * it cannot cover is the credential still being on file while the device holding it is
 * gone, which is the ordinary way a passkey is lost: the row is there, the flag holds,
 * and no password, no password reset and no other administrator can get the account
 * back. So a completed password reset clears the preference
 * ({@see self::restore_password_login()}).
 *
 * **That gives away nothing the installation did not already give away.** In WordPress
 * the mailbox is the account's root of trust — whoever holds it resets the password and
 * signs in — so "passkeys only" was never stronger than the reset flow; it merely broke
 * it, leaving a person who completes a reset still unable to sign in. A site that really
 * wants it stronger switches the reset off (`allow_password_reset`), and this follows
 * that decision in both places: no recovery, and no refusal message pointing at one.
 */
class PasswordAuthGate {

	/** The refusal's error code; the login-error mask reads it as a revealing one. */
	public const ERROR_CODE = 'durabl_passkey_required';

	/** @var PasskeyRepository */
	private $repository;

	public function __construct( PasskeyRepository $repository ) {
		$this->repository = $repository;
	}

	public function register(): void {
		// Priority 30: core registers nothing on this filter (its own spam check sits on
		// `authenticate` at 99), so the late slot is about other plugins' callbacks — a
		// refusal here is the last word rather than one another listener overwrites with
		// a user object.
		add_filter( 'wp_authenticate_user', array( $this, 'refuse_password_login' ), 30, 1 );

		// The way back in. Core fires this only after a reset key it issued and verified,
		// which is the same proof of the mailbox the reset itself rests on.
		add_action( 'after_password_reset', array( $this, 'restore_password_login' ), 10, 1 );
		// WooCommerce's My Account reset fires `after_password_reset` only from 10.9 on;
		// this one fires in every version, after WooCommerce verified the reset key. The
		// restore is idempotent, so the two firing together is harmless.
		add_action( 'woocommerce_customer_reset_password', array( $this, 'restore_password_login' ), 10, 1 );
	}

	/**
	 * Refuse a password sign-in for an account that chose passkeys only.
	 *
	 * @param \WP_User|\WP_Error|mixed $user What core resolved the login to.
	 * @return \WP_User|\WP_Error|mixed
	 */
	public function refuse_password_login( $user ) {
		if ( ! $user instanceof \WP_User ) {
			return $user;
		}

		// A trusted address may still sign in by password; the account's own choice is
		// left as it is, so the next sign-in from anywhere else is held to it again.
		if ( GeneralPolicy::request_trusted() ) {
			return $user;
		}

		if ( PasskeyPolicy::password_auth_enabled( $user, $this->has_passkey( $user ) ) ) {
			return $user;
		}

		// Every spelling is built here rather than in a helper: `ErrorMessageLiteralTest`
		// reads the sources and requires the message argument to be a `__()` literal at
		// the call site, which is what keeps a technical detail out of an error answer.
		if ( ShopScreen::applies() && SignInContext::is_shop_sign_in() ) {
			return self::shop_refusal( $user );
		}

		if ( ! self::password_reset_available( $user ) ) {
			return new \WP_Error(
				self::ERROR_CODE,
				__( '<strong>Error:</strong> This account signs in with a passkey. Use the passkey button below the form.', 'durabl' )
			);
		}

		return new \WP_Error(
			self::ERROR_CODE,
			sprintf(
				/* translators: %s: URL of the "Lost your password?" form. */
				__( '<strong>Error:</strong> This account signs in with a passkey. Use the passkey button below the form, or <a href="%s">reset your password</a> to turn password sign-in back on.', 'durabl' ),
				esc_url( wp_lostpassword_url() )
			)
		);
	}

	/** Whether the account holds a passkey at all — see the class note for why not "here". */
	private function has_passkey( \WP_User $user ): bool {
		return $this->repository->count_for_user( $user->ID ) > 0;
	}

	/**
	 * The refusal on the shop's login form, which WooCommerce shows as its notice
	 * verbatim. The passkey button is named only where the shop renders one
	 * ({@see ShopPasskeyButton::renders()}); the reset link is `wp_lostpassword_url()`,
	 * which WooCommerce points at its own lost-password page.
	 */
	private static function shop_refusal( \WP_User $user ): \WP_Error {
		$button = ShopPasskeyButton::renders();

		if ( ! self::password_reset_available( $user ) ) {
			if ( $button ) {
				return new \WP_Error(
					'durabl_passkey_required',
					__( '<strong>Error:</strong> This account signs in with a passkey. Use the passkey button on this form.', 'durabl' )
				);
			}

			return new \WP_Error(
				'durabl_passkey_required',
				__( '<strong>Error:</strong> This account signs in with a passkey, which cannot be used on this page. Sign in from the WordPress login page instead.', 'durabl' )
			);
		}

		if ( $button ) {
			return new \WP_Error(
				'durabl_passkey_required',
				sprintf(
					/* translators: %s: URL of the "Lost your password?" form. */
					__( '<strong>Error:</strong> This account signs in with a passkey. Use the passkey button on this form, or <a href="%s">reset your password</a> to turn password sign-in back on.', 'durabl' ),
					esc_url( wp_lostpassword_url() )
				)
			);
		}

		return new \WP_Error(
			'durabl_passkey_required',
			sprintf(
				/* translators: %s: URL of the "Lost your password?" form. */
				__( '<strong>Error:</strong> This account signs in with a passkey, which cannot be used on this page. <a href="%s">Reset your password</a> to turn password sign-in back on.', 'durabl' ),
				esc_url( wp_lostpassword_url() )
			)
		);
	}

	/**
	 * Give the account its password back once a reset has completed.
	 *
	 * This is the only way out of a lost authenticator, so it clears the preference
	 * rather than merely allowing one sign-in: the person is holding a new password and
	 * expects it to keep working. Re-choosing "passkeys only" is one click on the screen
	 * they land on.
	 *
	 * A reset changes nothing for an account that never turned the password off, so the
	 * common case writes no meta at all.
	 *
	 * @param \WP_User|mixed $user The account core has just reset.
	 */
	public function restore_password_login( $user ): void {
		if ( ! $user instanceof \WP_User || PasskeyPolicy::password_auth_preference( $user ) ) {
			return;
		}

		PasskeyPolicy::set_password_auth_enabled( $user, true );

		// Worth a line: an account's passkey-only protection has just been lifted, and
		// the reset that lifted it is the event an incident would be reconstructed from.
		Logger::log_info( 'Password sign-in restored after a password reset.' );
	}

	/**
	 * Whether this account may request a password reset at all — i.e. whether a
	 * refusal may name a way back in. A link to a form that refuses the reader is
	 * worse than no link, so it is asked rather than assumed.
	 *
	 * Public: {@see \Durabl\Plugin\TwoFactor\LoginChallenge} asks the same
	 * question for the mirror case — a passkeys-only account refused a session
	 * because its role also requires 2FA it has not enrolled, where "sign in
	 * through the WordPress login page" is circular advice (the password field is
	 * what this class refuses, and the passkey button is the very sign-in being
	 * refused) and a password reset is the one way out of both.
	 *
	 * The filter is the one `get_password_reset_key()` consults, asked with the same
	 * default: core's own two refusals before it (an account that does not exist, a
	 * spammed one on a network) cannot apply here, since this runs for a `WP_User` core
	 * has just resolved and the spam check refuses the sign-in outright.
	 */
	public static function password_reset_available( \WP_User $user ): bool {
		/** This filter is documented in wp-includes/user.php. */
		return (bool) apply_filters( 'allow_password_reset', true, $user->ID ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
	}
}
