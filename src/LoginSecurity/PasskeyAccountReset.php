<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\ActionLog\AuthEvents;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\TwoFactor\TwoFactorService;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * An administrator's two actions on another account's passkeys, from the users table on
 * Login Security → Passkeys: remove every passkey, or give a "passkeys only" account its
 * password back. The passkey counterpart of {@see \Durabl\Plugin\TwoFactor\TwoFactorReset}.
 *
 * Each action is the whole sequence, never a part of it:
 * - the change itself;
 * - every session of the account is destroyed, so a session opened by whoever caused the
 *   change — a lost device, a stolen one — does not outlive it;
 * - the account holder is told by email;
 * - a warning-level log line names the acting user and the account.
 *
 * **Not gated on {@see PasskeyPolicy::passkeys_enabled()}**: a credential on file while the
 * feature is off is exactly the one an account may need removed, and its stored "passkeys
 * only" choice comes back with the feature.
 */
class PasskeyAccountReset {

	/** The screen an action came from, as the log line records it. */
	public const SOURCE_USERS_TABLE = 'users_table';

	/** @var PasskeyRepository */
	private $repository;
	/** @var AccountMail */
	private $mail;

	public function __construct( PasskeyRepository $repository, AccountMail $mail ) {
		$this->repository = $repository;
		$this->mail       = $mail;
	}

	/**
	 * Whether `$actor` may change `$target`'s passkey sign-in: {@see ManagedAccount::manages()},
	 * with its own sentence for one's own account, which manages its passkeys on its own tab.
	 *
	 * @return true|\WP_Error
	 */
	public function authorize( \WP_User $actor, \WP_User $target ) {
		if ( $actor->ID <= 0 || $actor->ID === $target->ID ) {
			return ApiError::permission(
				'passkey_admin_own_account',
				__( 'You cannot change passkey sign-in for your own account here. Use Login Security → Passkeys instead.', 'durabl' )
			);
		}

		if ( ! ManagedAccount::manages( $actor, $target ) ) {
			return ApiError::permission(
				'passkey_admin_forbidden',
				__( 'You do not have permission to change passkey sign-in for this account', 'durabl' )
			);
		}

		return true;
	}

	/**
	 * Removes every passkey of `$target`.
	 *
	 * The credentials go before the user handle they are matched against — the other order
	 * leaves rows every sign-in reads as stolen — and the "passkeys only" preference goes
	 * with them, so the account signs in with its password from now on.
	 *
	 * @return array{removed: int, notified: bool}|\WP_Error
	 */
	public function remove_all( \WP_User $target, \WP_User $actor ) {
		$authorized = $this->authorize( $actor, $target );
		if ( true !== $authorized ) {
			return $authorized;
		}

		$removed = $this->repository->delete_all_for_user( $target->ID );

		// A failed statement removed nothing the account holder can be told about, and the
		// handle the credentials are matched against must stay while they do.
		if ( null === $removed ) {
			Logger::log_error(
				'The passkeys of an account could not be removed by an administrator.',
				array(
					'user_id'  => $target->ID,
					'actor_id' => $actor->ID,
					'source'   => self::SOURCE_USERS_TABLE,
				)
			);

			return ApiError::internal( 'passkeys_not_removed' );
		}

		// Nothing deleted means there was nothing to delete, or another request deleted it
		// first and has already told the account holder.
		if ( 0 === $removed ) {
			return ApiError::precondition(
				'passkeys_not_registered',
				__( 'This account has no passkeys', 'durabl' )
			);
		}

		delete_user_meta( $target->ID, PasskeyPolicy::META_USER_HANDLE );
		delete_user_meta( $target->ID, PasskeyPolicy::META_PASSWORD_AUTH );
		do_action( AuthEvents::HOOK, AuthEvents::PASSKEYS_REMOVED, $target, array( 'count' => $removed ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		$notified = $this->finish( $target, $actor, 'passkeys' );

		return array(
			'removed'  => $removed,
			'notified' => $notified,
		);
	}

	/**
	 * Turns password sign-in back on for a "passkeys only" account.
	 *
	 * @return array{notified: bool}|\WP_Error
	 */
	public function enable_password_auth( \WP_User $target, \WP_User $actor ) {
		$authorized = $this->authorize( $actor, $target );
		if ( true !== $authorized ) {
			return $authorized;
		}

		if ( PasskeyPolicy::password_auth_preference( $target ) || 0 === $this->repository->count_for_user( $target->ID ) ) {
			return ApiError::precondition(
				'password_auth_already_enabled',
				__( 'Password sign-in is already on for this account', 'durabl' )
			);
		}

		PasskeyPolicy::set_password_auth_enabled( $target, true );
		do_action( AuthEvents::HOOK, AuthEvents::PASSWORD_SIGN_IN_ENABLED, $target, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		$notified = $this->finish( $target, $actor, 'password_auth' );

		return array( 'notified' => $notified );
	}

	/**
	 * Ends the account's sessions, mails its holder and logs the action.
	 *
	 * @return bool whether the message was handed on
	 */
	private function finish( \WP_User $target, \WP_User $actor, string $type ): bool {
		\WP_Session_Tokens::get_instance( $target->ID )->destroy_all();

		$address  = (string) $target->user_email;
		$template = 'passkeys' === $type ? 'passkeys-removed' : 'password-auth-enabled';
		$notified = '' !== $address && (bool) is_email( $address ) && $this->mail->send_template(
			$target,
			$address,
			$template,
			array(
				'site'      => TwoFactorService::issuer(),
				'login_url' => OriginAuth::saved_host_url( wp_login_url() ),
			),
			'passkey_admin_' . $type
		);

		Logger::log_warning(
			'Passkey sign-in was changed for an account by an administrator.',
			array(
				'user_id'  => $target->ID,
				'actor_id' => $actor->ID,
				'source'   => self::SOURCE_USERS_TABLE,
				'type'     => $type,
			)
		);

		return $notified;
	}
}
