<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\Notifications\MessageQueue;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\Repository\Query\WooCommerceApiKeys;

defined( 'ABSPATH' ) || exit;

/**
 * Requires a new password at the next sign-in from every admin account
 * ({@see AdminAccounts}) of the chosen roles, except the administrator running it.
 *
 * Each account is marked ({@see PasswordResetGate}), signed out everywhere, loses its
 * passkeys, application passwords and, on every blog running WooCommerce, its REST API
 * keys — any of them may have been added with the leaked password, and the keys sign in
 * past the mark — and, unless `notify` is false,
 * gets an email with a link to set the new password. The emails are queued
 * ({@see PasswordResetMessage}): one request marking hundreds of accounts would not
 * finish sending them in time.
 *
 * Arguments: `roles` (string[], empty for every admin role), `notify` (bool, default true).
 */
class ResetPasswords implements QuickAction {

	public const KEY = 'reset_passwords';

	/** @var AdminAccounts */
	private $accounts;

	/** @var MessageQueue */
	private $queue;

	/** @var PasskeyRepository */
	private $passkeys;

	/** @var WooCommerceApiKeys */
	private $api_keys;

	public function __construct( AdminAccounts $accounts, MessageQueue $queue, PasskeyRepository $passkeys, WooCommerceApiKeys $api_keys ) {
		$this->accounts = $accounts;
		$this->queue    = $queue;
		$this->passkeys = $passkeys;
		$this->api_keys = $api_keys;
	}

	public function key(): string {
		return self::KEY;
	}

	/**
	 * Mark the accounts, end their sessions and queue their emails.
	 *
	 * @param array<string, mixed> $args  `roles` and `notify`.
	 * @param \WP_User             $actor The administrator running it.
	 * @return array{status: string, report: array<string, mixed>}|\WP_Error
	 */
	public function run( array $args, \WP_User $actor ) {
		$roles = $args['roles'] ?? array();
		if ( ! is_array( $roles ) || count( array_filter( $roles, 'is_string' ) ) !== count( $roles ) ) {
			return ApiError::validation( 'quick_action_invalid_roles', __( 'Roles must be a list of role names', 'durabl' ) );
		}
		// Role names are matched as stored: add_role() does not sanitize them, so a cleaned
		// name could miss its role and leave its accounts unmarked.
		$roles = array_values( array_unique( $roles ) );
		if ( array() !== $roles ) {
			$known = array_column( $this->accounts->role_choices(), 'role' );
			if ( array() !== array_diff( $roles, $known ) ) {
				return ApiError::validation( 'quick_action_unknown_roles', __( 'Select roles from the list of administrator roles', 'durabl' ) );
			}
		}
		$notify = ! isset( $args['notify'] ) || false !== $args['notify'];

		$ids = $this->accounts->ids( $roles );
		if ( null === $ids ) {
			return ApiError::precondition( 'quick_action_network_too_large', __( 'This network is too large to reset every password at once', 'durabl' ) );
		}

		$queued             = 0;
		$queue_failed       = 0;
		$passkeys           = 0;
		$app_passwords      = 0;
		$credentials_failed = 0;
		$site               = PasswordResetGate::site_name();

		// Account id => credentials removed from it.
		$removed = array();

		foreach ( $ids as $id ) {
			if ( $id === (int) $actor->ID ) {
				continue;
			}

			$user = get_userdata( $id );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}

			$marked = PasswordResetGate::require_for( $user );
			\WP_Session_Tokens::get_instance( $id )->destroy_all();
			$removed_passkeys      = $this->remove_passkeys( $id );
			$removed_app_passwords = $this->remove_app_passwords( $id );
			// An account left unmarked, or holding a credential that should have gone, is
			// not reset: the run must not read as one that was.
			if ( ! $marked || null === $removed_passkeys || null === $removed_app_passwords ) {
				++$credentials_failed;
			}
			$passkeys      += (int) $removed_passkeys;
			$app_passwords += (int) $removed_app_passwords;
			$removed[ $id ] = (int) $removed_passkeys + (int) $removed_app_passwords;
		}

		list( $api_keys, $api_keys_failed ) = $this->remove_api_keys( $removed );

		foreach ( $notify ? $removed : array() as $id => $credentials ) {
			$payload = array(
				'site'                => $site,
				'credentials_removed' => $credentials > 0,
			);
			if ( $this->queue->enqueue( PasswordResetMessage::KIND, $id, $payload ) ) {
				++$queued;
			} else {
				++$queue_failed;
			}
		}

		if ( $queued > 0 ) {
			$this->queue->wake();
		}

		return array(
			'status' => 0 === $queue_failed && 0 === $credentials_failed && ! $api_keys_failed ? ActionJournal::STATUS_SUCCESS : ActionJournal::STATUS_PARTIAL,
			'report' => array(
				'roles'                 => $roles,
				'reset'                 => count( $removed ),
				'queued'                => $queued,
				'queue_failed'          => $queue_failed,
				'passkeys_removed'      => $passkeys,
				'app_passwords_removed' => $app_passwords,
				'api_keys_removed'      => $api_keys,
				'api_keys_failed'       => $api_keys_failed,
				'credentials_failed'    => $credentials_failed,
			),
		);
	}

	/**
	 * Removes the account's passkeys. The "passkeys only" choice goes with them, as when
	 * the account removes its last one, or it would come back with the next passkey.
	 *
	 * @return int|null Passkeys removed, or `null` when they could not be.
	 */
	private function remove_passkeys( int $user_id ): ?int {
		$removed = $this->passkeys->delete_all_for_user( $user_id );
		delete_user_meta( $user_id, PasskeyPolicy::META_PASSWORD_AUTH );

		return $removed;
	}

	/**
	 * Removes the accounts' WooCommerce REST API keys on every blog, adding each account's
	 * count to `$removed`.
	 *
	 * @param array<int, int> $removed Account id => credentials removed, extended in place.
	 * @return array{0: int, 1: bool} Keys removed, and whether a blog could not be swept.
	 */
	private function remove_api_keys( array &$removed ): array {
		$total  = 0;
		$failed = false;
		if ( array() === $removed ) {
			return array( $total, $failed );
		}

		$walked = NetworkSites::each_blog(
			function () use ( &$removed, &$total, &$failed ): void {
				$keys = $this->api_keys->delete_for_users( array_keys( $removed ) );
				if ( null === $keys ) {
					$failed = true;
					return;
				}
				foreach ( $keys as $id => $count ) {
					if ( isset( $removed[ $id ] ) ) {
						$removed[ $id ] += $count;
						$total          += $count;
					}
				}
			},
			'quick_actions'
		);

		return array( $total, $failed || null === $walked );
	}

	/**
	 * Removes the account's application passwords (WordPress 5.6+).
	 *
	 * @return int|null Passwords removed, or `null` when they could not be.
	 */
	private function remove_app_passwords( int $user_id ): ?int {
		if ( ! class_exists( 'WP_Application_Passwords' ) ) {
			return 0;
		}

		$removed = \WP_Application_Passwords::delete_all_application_passwords( $user_id );

		return is_int( $removed ) ? $removed : null;
	}
}
