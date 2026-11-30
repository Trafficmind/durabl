<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaEmailVerification;
use Durabl\Plugin\Waf\LoginLimit\LockoutUnlock;
use Durabl\Plugin\Repository\PasskeyRepository;

defined( 'ABSPATH' ) || exit;

/**
 * A deleted account takes its credentials with it, and its email-link tokens (reCAPTCHA
 * verification and lockout unlock).
 *
 * **Passkeys on `deleted_user`, once the account is gone.** Core fires it from
 * `wp_delete_user()` and from `wpmu_delete_user()`. On a network the first only removes the
 * account from the current blog and fires it all the same, while the credentials sign the
 * account in on every blog — so on a network they are deleted only when the `wp_users` row
 * is gone too. The existence check, rather than listening to `wpmu_delete_user` instead,
 * keeps every deletion path covered, including a plugin that deletes the row its own way.
 *
 * **Email-link tokens before the user meta goes.** Their transients are found through the
 * account's meta, which core deletes before `deleted_user`; so they are swept on
 * `delete_user` (single-site) or `wpmu_delete_user` (network), each fired while the meta
 * is still there. On a network `delete_user` is a removal from one blog, not a deletion.
 *
 * The rows would otherwise outlive the `wp_users` entry they authenticate. That is not
 * a security hole on its own — `PasskeyService::finish_login()` refuses a credential
 * whose account is gone, and sweeps it then — but it is a row nothing reads, kept under
 * the id of an account a later `AUTO_INCREMENT` may reuse. The user id is not a
 * reclaimed key in practice, and this exists so nothing has to rely on that.
 *
 * Best-effort by construction: a failed `DELETE` is logged and the deletion proceeds.
 * The alternative is an account WordPress cannot remove because of a plugin's table.
 */
class AccountLifecycle {

	/** @var PasskeyRepository */
	private $repository;

	public function __construct( PasskeyRepository $repository ) {
		$this->repository = $repository;
	}

	public function register(): void {
		add_action( is_multisite() ? 'wpmu_delete_user' : 'delete_user', array( $this, 'forget_email_links' ), 10, 1 );
		add_action( 'deleted_user', array( $this, 'forget_account' ), 10, 1 );
	}

	/**
	 * Sweeps the account's pending email links while its meta is still there.
	 *
	 * @param int|mixed $user_id
	 */
	public function forget_email_links( $user_id ): void {
		RecaptchaEmailVerification::forget_user( (int) $user_id );
		LockoutUnlock::forget_user( (int) $user_id );
	}

	/**
	 * Deletes the account's passkeys once the account itself is gone.
	 *
	 * @param int|mixed $user_id
	 */
	public function forget_account( $user_id ): void {
		$user_id = (int) $user_id;

		if ( $user_id < 1 || ( is_multisite() && false !== get_userdata( $user_id ) ) ) {
			return;
		}

		$removed = $this->repository->delete_all_for_user( $user_id );

		if ( null === $removed ) {
			Logger::log_warning( 'The passkeys of a deleted account could not be removed.' );

			return;
		}

		if ( $removed > 0 ) {
			Logger::log_info( 'Removed the passkeys of a deleted account.' );
		}
	}
}
