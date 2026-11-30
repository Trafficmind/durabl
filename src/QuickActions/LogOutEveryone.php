<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Ends every session of every admin account ({@see AdminAccounts}), except the one the
 * administrator is using now. Shop customers stay signed in.
 *
 * Goes through `WP_Session_Tokens`, so a session manager swapped in through
 * `session_token_manager` is honoured too.
 */
class LogOutEveryone implements QuickAction {

	public const KEY = 'log_out_everyone';

	/** @var AdminAccounts */
	private $accounts;

	public function __construct( AdminAccounts $accounts ) {
		$this->accounts = $accounts;
	}

	public function key(): string {
		return self::KEY;
	}

	/**
	 * Destroy the sessions and report how many accounts lost one.
	 *
	 * @param array<string, mixed> $args  Unused.
	 * @param \WP_User             $actor The administrator running it.
	 * @return array{status: string, report: array<string, mixed>}|\WP_Error
	 */
	public function run( array $args, \WP_User $actor ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		$ids = $this->accounts->ids();
		if ( null === $ids ) {
			return ApiError::precondition( 'quick_action_network_too_large', __( 'This network is too large to sign everyone out at once', 'durabl' ) );
		}

		$signed_out = 0;
		foreach ( $ids as $id ) {
			if ( $id === (int) $actor->ID ) {
				continue;
			}

			$sessions = \WP_Session_Tokens::get_instance( $id );
			if ( array() !== $sessions->get_all() ) {
				$sessions->destroy_all();
				++$signed_out;
			}
		}

		return array(
			'status' => ActionJournal::STATUS_SUCCESS,
			'report' => array(
				'signed_out'          => $signed_out,
				'own_sessions_closed' => $this->close_own_other_sessions( $actor ),
			),
		);
	}

	/**
	 * Close the administrator's other sessions and keep the current one.
	 *
	 * Without a session token (an application password, WP-CLI) there is nothing to keep,
	 * and `destroy_others( '' )` would end every session, so they are left alone.
	 */
	private function close_own_other_sessions( \WP_User $actor ): int {
		$token = wp_get_session_token();
		if ( '' === $token ) {
			return 0;
		}

		$sessions = \WP_Session_Tokens::get_instance( (int) $actor->ID );
		$before   = count( $sessions->get_all() );
		$sessions->destroy_others( $token );

		return max( 0, $before - count( $sessions->get_all() ) );
	}
}
