<?php

namespace Durabl\Plugin\Cli;

use Durabl\Plugin\TwoFactor\TwoFactorReset;

defined( 'ABSPATH' ) || exit;

/**
 * Manages Durabl two-factor authentication for user accounts.
 *
 * Registered as `wp durabl two-factor` by {@see \Durabl\Plugin\Plugin} only
 * when WP-CLI is running. The reset is {@see TwoFactorReset::reset()} with no acting
 * administrator: whoever can run WP-CLI on the server already reaches the database the
 * factor is stored in, so the shell is the authorisation.
 */
class TwoFactorCommand {

	/** @var TwoFactorReset */
	private $reset;

	public function __construct( TwoFactorReset $reset ) {
		$this->reset = $reset;
	}

	/**
	 * Resets two-factor authentication for a user account.
	 *
	 * Removes the account's authenticator app or email codes and its backup codes.
	 * Signs the account out of every session, emails the account holder and logs the reset.
	 * The account can then sign in with its password and set up two-factor authentication.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : The user ID, login or email address of the account.
	 *
	 * [--skip-email]
	 * : Do not email the account holder about the reset.
	 *
	 * ## EXAMPLES
	 *
	 *     # Reset two-factor authentication for the account "editor".
	 *     $ wp durabl two-factor reset editor
	 *     Success: Two-factor authentication was reset for editor (ID 2). The account was signed out of every session.
	 *
	 * @param string[]             $args       Positional arguments: the account.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 */
	public function reset( array $args, array $assoc_args ): void {
		$user = self::find_user( (string) ( $args[0] ?? '' ) );
		if ( null === $user ) {
			\WP_CLI::error( 'No user matches the given ID, login or email address.' );

			return;
		}

		$notify = empty( $assoc_args['skip-email'] );
		$result = $this->reset->reset( $user, null, $notify );

		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );

			return;
		}

		if ( $notify && ! $result['notified'] ) {
			\WP_CLI::warning( 'The notification email to the account holder could not be sent.' );
		}

		\WP_CLI::success(
			sprintf(
				'Two-factor authentication was reset for %s (ID %d). The account was signed out of every session.',
				$user->user_login,
				$user->ID
			)
		);
	}

	/**
	 * The account named by an ID, an email address or a login, in that order — the same
	 * order WP-CLI's own `<user>` arguments resolve in.
	 */
	private static function find_user( string $identifier ): ?\WP_User {
		$identifier = trim( $identifier );
		if ( '' === $identifier ) {
			return null;
		}

		$user = false;

		if ( ctype_digit( $identifier ) ) {
			$user = get_user_by( 'id', (int) $identifier );
		}

		if ( ! $user instanceof \WP_User && (bool) is_email( $identifier ) ) {
			$user = get_user_by( 'email', $identifier );
		}

		if ( ! $user instanceof \WP_User ) {
			$user = get_user_by( 'login', $identifier );
		}

		return $user instanceof \WP_User ? $user : null;
	}
}
