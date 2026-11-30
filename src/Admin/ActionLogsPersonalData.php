<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Model\ActionLog;
use Durabl\Plugin\Repository\ActionLogsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Core's Export / Erase Personal Data tools for the action log.
 *
 * A record names the account that made the request, the email address it had at the
 * time, the IP address, country and browser it came from and the request itself. The
 * account matches by id and by that address, since a deleted or renamed account leaves
 * only the address behind. The export holds every stored field.
 *
 * The erasure removes all of that but the account id and role, and keeps the record —
 * who acted, what happened and when is the network's record — so it reports the
 * records as retained. Events naming the account (a login in "User created: …") stay.
 */
class ActionLogsPersonalData {

	private const PAGE_SIZE = 250;

	private const KEY = 'durabl-action-logs';

	/** @var ActionLogsRepository */
	private $log;

	public function __construct( ActionLogsRepository $log ) {
		$this->log = $log;
	}

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Adds the journal's exporter to core's list.
	 *
	 * @param  array<string, array<string, mixed>> $exporters
	 * @return array<string, array<string, mixed>>
	 */
	public function register_exporter( array $exporters ): array {
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Durabl audit log', 'durabl' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Adds the journal's eraser to core's list.
	 *
	 * @param  array<string, array<string, mixed>> $erasers
	 * @return array<string, array<string, mixed>>
	 */
	public function register_eraser( array $erasers ): array {
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Durabl audit log', 'durabl' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * One page of the account's audit log records.
	 *
	 * @return array{data: array<int, array<string, mixed>>, done: bool}|\WP_Error
	 */
	public function export( string $email_address, int $page = 1 ) {
		$rows = $this->log->find_for_account( $this->user_id( $email_address ), $email_address, ( max( 1, $page ) - 1 ) * self::PAGE_SIZE, self::PAGE_SIZE );

		if ( null === $rows ) {
			return new \WP_Error(
				DURABL_PREFIX . 'export_failed',
				__( 'Durabl could not read this account\'s audit log records: the database refused the query. No export was produced. See the site\'s error log for the reason, and run the export again once it is resolved.', 'durabl' )
			);
		}

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => self::KEY,
				'group_label' => __( 'Durabl audit log', 'durabl' ),
				'item_id'     => self::KEY . '-' . $row->id,
				'data'        => array(
					array(
						'name'  => __( 'Date', 'durabl' ),
						'value' => gmdate( 'c', (int) strtotime( $row->created_at . ' UTC' ) ),
					),
					array(
						'name'  => __( 'Events', 'durabl' ),
						'value' => self::events( $row ),
					),
					array(
						'name'  => __( 'Request', 'durabl' ),
						'value' => trim( $row->method . ' ' . $row->host . $row->path ),
					),
					array(
						'name'  => __( 'Email address', 'durabl' ),
						'value' => $row->email,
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
						'name'  => __( 'Browser', 'durabl' ),
						'value' => $row->user_agent,
					),
					array(
						'name'  => __( 'Referring page', 'durabl' ),
						'value' => $row->referer,
					),
					array(
						'name'  => __( 'Role', 'durabl' ),
						'value' => $row->role,
					),
					array(
						'name'  => __( 'Signed in with', 'durabl' ),
						'value' => $row->login_method,
					),
					array(
						'name'  => __( 'Request parameters', 'durabl' ),
						'value' => self::params( $row ),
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
	 * Removes what identifies the person from a chunk of the account's entries.
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}|\WP_Error
	 */
	public function erase( string $email_address, int $page = 1 ) {
		$changed = $this->log->anonymize_for_account( $this->user_id( $email_address ), $email_address, self::PAGE_SIZE );

		if ( null === $changed ) {
			return new \WP_Error(
				DURABL_PREFIX . 'erasure_failed',
				__( 'Durabl could not remove this account\'s personal data from the audit log: the database refused the change. It is still stored. See the site\'s error log for the reason, and run the erasure again once it is resolved.', 'durabl' )
			);
		}

		return array(
			'items_removed'  => $changed > 0,
			'items_retained' => $changed > 0,
			// Core lists every page's messages, so the note goes out once.
			'messages'       => $changed > 0 && 1 === max( 1, $page )
				? array( __( 'Durabl kept this account\'s audit log records (who acted, what happened and when) as the network\'s record, without the email address, IP address, country, browser, referring page and request parameters', 'durabl' ) )
				: array(),
			'done'           => 0 === $changed,
		);
	}

	/** The request's parameters as stored, one per line; a hidden one shows no value. */
	private static function params( ActionLog $row ): string {
		$lines = array();
		foreach ( $row->params as $param ) {
			$lines[] = empty( $param['hidden'] )
				? $param['key'] . '=' . $param['value']
				: $param['key'] . ' (' . __( 'hidden', 'durabl' ) . ')';
		}

		return implode( "\n", $lines );
	}

	/** The record's events as one line each: `type: subject`. */
	private static function events( ActionLog $row ): string {
		$lines = array();
		foreach ( $row->events as $event ) {
			$lines[] = '' !== $event->subject ? $event->type . ': ' . $event->subject : $event->type;
		}

		return implode( "\n", $lines );
	}

	/** The account's id, or -1 when the address names none (so no entry matches by id). */
	private function user_id( string $email_address ): int {
		$user = get_user_by( 'email', $email_address );

		return $user instanceof \WP_User ? (int) $user->ID : -1;
	}
}
