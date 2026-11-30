<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Repository\LoginAttemptsRepository;
use Durabl\Plugin\Service\LoginAttemptsService;

defined( 'ABSPATH' ) || exit;

/**
 * Core's Export / Erase Personal Data tools for the login history.
 *
 * A row names an account only by what was typed into the login form, so an account
 * matches on its login and its email address. The export hands back successful
 * sign-ins alone: a failed attempt under someone's name is as often an attacker's
 * as their own, and its IP address is not the subject's to receive. The erasure
 * takes both, since removing more than the export reports is the safe direction.
 *
 * Paged by offset, newest first: the age purge only removes the oldest rows, so it
 * cannot shift a page that is still to come.
 */
class LoginAttemptsPersonalData {

	private const PAGE_SIZE = 250;

	private const KEY = 'durabl-login-attempts';

	/** @var LoginAttemptsRepository */
	private $attempts;

	public function __construct( LoginAttemptsRepository $attempts ) {
		$this->attempts = $attempts;
	}

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Adds the login-history exporter to core's list.
	 *
	 * @param  array<string, array<string, mixed>> $exporters
	 * @return array<string, array<string, mixed>>
	 */
	public function register_exporter( array $exporters ): array {
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Durabl login history', 'durabl' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Adds the login-history eraser to core's list.
	 *
	 * @param  array<string, array<string, mixed>> $erasers
	 * @return array<string, array<string, mixed>>
	 */
	public function register_eraser( array $erasers ): array {
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Durabl login history', 'durabl' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * One page of the account's successful sign-ins.
	 *
	 * @return array{data: array<int, array<string, mixed>>, done: bool}|\WP_Error
	 */
	public function export( string $email_address, int $page = 1 ) {
		$names = $this->account_names( $email_address );
		$rows  = $this->attempts->find_success_for_usernames( $names, ( max( 1, $page ) - 1 ) * self::PAGE_SIZE, self::PAGE_SIZE );

		if ( null === $rows ) {
			return new \WP_Error(
				DURABL_PREFIX . 'export_failed',
				__( 'Durabl could not read this account\'s login history: the database refused the query. No export was produced. See the site\'s error log for the reason, and run the export again once it is resolved.', 'durabl' )
			);
		}

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => self::KEY,
				'group_label' => __( 'Durabl login history', 'durabl' ),
				'item_id'     => self::KEY . '-' . $row->id,
				'data'        => array(
					array(
						'name'  => __( 'Date', 'durabl' ),
						'value' => gmdate( 'c', (int) strtotime( $row->created_at . ' UTC' ) ),
					),
					array(
						'name'  => __( 'Username', 'durabl' ),
						'value' => $row->username,
					),
					array(
						'name'  => __( 'IP address', 'durabl' ),
						'value' => $row->ip,
					),
					array(
						'name'  => __( 'Country', 'durabl' ),
						'value' => $row->country,
					),
					array(
						'name'  => __( 'Site', 'durabl' ),
						'value' => $row->site,
					),
					array(
						'name'  => __( 'User agent', 'durabl' ),
						'value' => $row->user_agent,
					),
				),
			);
		}

		return array(
			'data' => $items,
			'done' => count( $rows ) < self::PAGE_SIZE,
		);
	}

	/**
	 * Deletes a chunk of the account's attempts, failed ones included.
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}|\WP_Error
	 */
	public function erase( string $email_address, int $page = 1 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- core's callback signature.
		$deleted = $this->attempts->delete_for_usernames( $this->account_names( $email_address ), self::PAGE_SIZE );

		if ( null === $deleted ) {
			return new \WP_Error(
				DURABL_PREFIX . 'erasure_failed',
				__( 'Durabl could not delete this account\'s login history: the database refused the deletion. The entries are still stored. See the site\'s error log for the reason, and run the erasure again once it is resolved.', 'durabl' )
			);
		}

		return array(
			'items_removed'  => $deleted > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => 0 === $deleted,
		);
	}

	/**
	 * The names the account could have signed in under, as the table stores them.
	 *
	 * @return string[]
	 */
	private function account_names( string $email_address ): array {
		$user = get_user_by( 'email', $email_address );
		if ( ! $user instanceof \WP_User ) {
			return array();
		}

		$names = array_map(
			array( LoginAttemptsService::class, 'stored_name' ),
			array( (string) $user->user_login, (string) $user->user_email )
		);

		$non_empty = static function ( string $name ): bool {
			return '' !== $name;
		};

		return array_values( array_unique( array_filter( $names, $non_empty ) ) );
	}
}
