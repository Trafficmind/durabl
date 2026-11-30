<?php

namespace Durabl\Plugin\Lifecycle;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\LoginAttemptsRepository;
use Durabl\Plugin\Repository\PendingMessagesRepository;
use Durabl\Plugin\Repository\RequestLogsRepository;
use Durabl\Plugin\Service\LoginAttemptsService;

defined( 'ABSPATH' ) || exit;

/**
 * A deleted account takes its rows in the request log, the login history and the mail
 * queue with it.
 *
 * Hooked while the account is still readable, since its login and email are what key the
 * login history: `delete_user` on single-site, `wpmu_delete_user` on a network, where
 * `delete_user` also fires when an account is only removed from one site.
 *
 * Best-effort: a failed delete is logged and the account is deleted all the same.
 */
class DeletedAccountData {

	/** Rows one statement removes. */
	private const BATCH = 10000;

	/** Statements one table may take; past that its retention removes the rest. */
	private const MAX_BATCHES = 20;

	/** @var RequestLogsRepository */
	private $logs;

	/** @var LoginAttemptsRepository */
	private $attempts;

	/** @var PendingMessagesRepository */
	private $messages;

	public function __construct( RequestLogsRepository $logs, LoginAttemptsRepository $attempts, PendingMessagesRepository $messages ) {
		$this->logs     = $logs;
		$this->attempts = $attempts;
		$this->messages = $messages;
	}

	public function register(): void {
		add_action( is_multisite() ? 'wpmu_delete_user' : 'delete_user', array( $this, 'forget' ), 10, 1 );
	}

	/**
	 * `delete_user` / `wpmu_delete_user`.
	 *
	 * @param int $user_id
	 */
	public function forget( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}

		$id    = (int) $user->ID;
		$names = array_values(
			array_unique(
				array_filter(
					array_map( array( LoginAttemptsService::class, 'stored_name' ), array( (string) $user->user_login, (string) $user->user_email ) ),
					static function ( string $name ): bool {
						return '' !== $name;
					}
				)
			)
		);

		$this->drain(
			'request log',
			function ( int $limit ) use ( $id ): ?int {
				return $this->logs->delete_for_user( $id, $limit, true );
			}
		);
		$this->drain(
			'login history',
			function ( int $limit ) use ( $names ): ?int {
				return $this->attempts->delete_for_usernames( $names, $limit );
			}
		);
		if ( null === $this->messages->delete_for_user( $id ) ) {
			Logger::log_warning( 'The queued messages of a deleted account could not be removed.' );
		}
	}

	/**
	 * Delete in batches until one comes back short.
	 *
	 * @param callable(int):?int $delete
	 */
	private function drain( string $what, callable $delete ): void {
		for ( $batch = 0; $batch < self::MAX_BATCHES; $batch++ ) {
			$deleted = $delete( self::BATCH );
			if ( null === $deleted ) {
				Logger::log_warning( 'The ' . $what . ' rows of a deleted account could not be removed.' );

				return;
			}
			if ( $deleted < self::BATCH ) {
				return;
			}
		}

		Logger::log_warning( 'Not every ' . $what . ' row of a deleted account was removed; its retention removes the rest.' );
	}
}
