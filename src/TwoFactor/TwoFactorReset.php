<?php

namespace Durabl\Plugin\TwoFactor;

use Durabl\Plugin\ActionLog\AuthEvents;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\ManagedAccount;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Recovery for an account that can no longer produce a code: its two-factor
 * authentication removed by someone other than the account holder.
 *
 * {@see TwoFactorService::disable()} needs a code of the factor it removes, so an account
 * whose authenticator is lost along with its backup codes — or whose factor was set up by
 * someone who took over a session — has no way out of its own. This is that way out, and
 * the one implementation behind every entry point: the row on another account's
 * `user-edit.php` ({@see \Durabl\Plugin\Admin\TwoFactorResetControl}), the users
 * table on Login Security → 2FA (`POST /login-security/users/{id}/two-factor/reset`) and
 * `wp durabl two-factor reset` ({@see \Durabl\Plugin\Cli\TwoFactorCommand}).
 *
 * A reset is the whole sequence, never a part of it:
 * - every 2FA key of the account is deleted ({@see TwoFactorService::forget()}): the
 *   secret or bound address, the backup codes, a setup in progress, unspent emailed codes
 *   and the attempt budget. A remembered device needs no row of its own — its signature
 *   covers the factor's fingerprint, which is now empty, so every such cookie stops
 *   verifying at once;
 * - every session of the account is destroyed, so a session opened by whoever caused the
 *   reset does not outlive it;
 * - the account holder is told by email, at the account's address and at the address the
 *   email factor was bound to when that differs — the bound address is the one the owner
 *   proved, while the account address may have been changed by a stolen session;
 * - a warning-level log line names the acting user and the account, so it is kept in
 *   production and shipped under the log-sharing consent.
 *
 * **Not gated on {@see TwoFactorPolicy::two_factor_enabled()}**, for the reason
 * `disable()` is not: a factor on file while the feature is off is exactly the one an
 * account may need removed.
 */
class TwoFactorReset {

	/** Where a reset came from, as the log line records it. */
	public const SOURCE_ADMIN       = 'user_edit';
	public const SOURCE_USERS_TABLE = 'users_table';
	public const SOURCE_CLI         = 'wp_cli';

	/** @var TwoFactorService */
	private $service;
	/** @var AccountMail */
	private $mail;

	public function __construct(
		TwoFactorService $service,
		AccountMail $mail
	) {
		$this->service = $service;
		$this->mail    = $mail;
	}

	/**
	 * Whether `$actor` may reset `$target`'s second factor: {@see ManagedAccount::manages()},
	 * with its own sentence for one's own account, which turns its factor off on Login
	 * Security → My 2FA with a code.
	 *
	 * @return true|\WP_Error
	 */
	public function authorize( \WP_User $actor, \WP_User $target ) {
		if ( $actor->ID <= 0 || $actor->ID === $target->ID ) {
			return ApiError::permission(
				'two_factor_reset_own_account',
				__( 'You cannot reset two-factor authentication for your own account. Turn it off from Login Security → My 2FA instead.', 'durabl' )
			);
		}

		if ( ! ManagedAccount::manages( $actor, $target ) ) {
			return ApiError::permission(
				'two_factor_reset_forbidden',
				__( 'You do not have permission to reset two-factor authentication for this account', 'durabl' )
			);
		}

		return true;
	}

	/**
	 * Removes `$target`'s second factor, ends its sessions, tells the account holder and
	 * logs who did it.
	 *
	 * @param \WP_User|null $actor  the administrator acting from a screen, checked by
	 *                              {@see self::authorize()}; `null` only for the server
	 *                              operator on WP-CLI, whose shell access already reaches
	 *                              the database this would otherwise protect
	 * @param bool          $notify whether to email the account holder
	 * @param string        $source the screen an administrator acted from, one of the
	 *                              `SOURCE_*` constants; ignored without an actor
	 * @return array{method: string, notified: bool}|\WP_Error
	 */
	public function reset( \WP_User $target, ?\WP_User $actor, bool $notify = true, string $source = self::SOURCE_ADMIN ) {
		if ( null !== $actor ) {
			$authorized = $this->authorize( $actor, $target );
			if ( true !== $authorized ) {
				return $authorized;
			}
		}

		$method = $this->service->active_method( $target->ID );
		if ( null === $method ) {
			return ApiError::precondition(
				'two_factor_not_enabled',
				__( 'Two-factor authentication is not enabled for this account', 'durabl' )
			);
		}

		// Read before forget(), which deletes it.
		$bound = $this->service->email_factor_address( $target->ID );

		$this->service->forget( $target->ID );
		\WP_Session_Tokens::get_instance( $target->ID )->destroy_all();
		do_action( AuthEvents::HOOK, AuthEvents::TWO_FACTOR_RESET, $target, array( 'method' => $method ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		$notified = $notify && $this->notify( $target, $bound );

		Logger::log_warning(
			'Two-factor authentication was reset for an account by an administrator.',
			array(
				'user_id'  => $target->ID,
				'actor_id' => null === $actor ? 0 : $actor->ID,
				'source'   => null === $actor ? self::SOURCE_CLI : $source,
				'type'     => $method,
			)
		);

		return array(
			'method'   => $method,
			'notified' => $notified,
		);
	}

	/**
	 * Mails the account holder; true when at least one message was handed on.
	 *
	 * @param string $bound the address the email factor sent its codes to, '' for TOTP
	 */
	private function notify( \WP_User $target, string $bound ): bool {
		$addresses = array();

		foreach ( array( (string) $target->user_email, $bound ) as $address ) {
			if ( '' !== $address && (bool) is_email( $address ) && ! isset( $addresses[ strtolower( $address ) ] ) ) {
				$addresses[ strtolower( $address ) ] = $address;
			}
		}

		$sent = false;

		foreach ( $addresses as $address ) {
			$sent = $this->mail->send_template(
				$target,
				$address,
				'two-factor-reset',
				array(
					'site'      => TwoFactorService::issuer(),
					'login_url' => OriginAuth::saved_host_url( wp_login_url() ),
				),
				'two_factor_reset'
			) || $sent;
		}

		return $sent;
	}
}
