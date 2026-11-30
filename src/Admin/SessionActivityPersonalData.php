<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\LoginSecurity\SessionActivity;

defined( 'ABSPATH' ) || exit;

/**
 * Core's Export / Erase Personal Data tools for the activity this plugin records for
 * each signed-in session of an account ({@see SessionActivity}): the client IP address
 * the session was created from and the time it was last active. Core's own exporter
 * covers only core's session fields, so without this pair an export would leave both out.
 *
 * One user-meta value per account, so both callbacks finish in one page. The eraser
 * deletes the value and leaves the sessions open: a session still in use is recorded
 * again on its next active request, as it would be after a fresh sign-in.
 */
class SessionActivityPersonalData {

	private const KEY = 'durabl-session-activity';

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Adds the session-activity exporter to core's list.
	 *
	 * @param  array<string, array<string, mixed>> $exporters
	 * @return array<string, array<string, mixed>>
	 */
	public function register_exporter( array $exporters ): array {
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Durabl session activity', 'durabl' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Adds the session-activity eraser to core's list.
	 *
	 * @param  array<string, array<string, mixed>> $erasers
	 * @return array<string, array<string, mixed>>
	 */
	public function register_eraser( array $erasers ): array {
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Durabl session activity', 'durabl' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Every recorded session of the account: its IP address and when it was last active.
	 *
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export( string $email_address, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- core's callback signature.
		$user  = get_user_by( 'email', $email_address );
		$items = array();
		if ( $user instanceof \WP_User ) {
			$number = 0;
			foreach ( SessionActivity::entries( get_user_meta( $user->ID, SessionActivity::META_KEY, true ) ) as $entry ) {
				$data = array();
				if ( isset( $entry['ip'] ) ) {
					$data[] = array(
						'name'  => __( 'IP address', 'durabl' ),
						'value' => $entry['ip'],
					);
				}
				if ( isset( $entry['last_active'] ) ) {
					$data[] = array(
						'name'  => __( 'Last active', 'durabl' ),
						'value' => gmdate( 'c', $entry['last_active'] ),
					);
				}
				if ( array() === $data ) {
					continue;
				}

				$items[] = array(
					'group_id'    => self::KEY,
					'group_label' => __( 'Durabl session activity', 'durabl' ),
					'item_id'     => self::KEY . '-' . ( ++$number ),
					'data'        => $data,
				);
			}
		}

		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Deletes the account's recorded session activity.
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public function erase( string $email_address, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- core's callback signature.
		$user    = get_user_by( 'email', $email_address );
		$removed = $user instanceof \WP_User
			&& '' !== get_user_meta( $user->ID, SessionActivity::META_KEY, true )
			&& delete_user_meta( $user->ID, SessionActivity::META_KEY );

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
