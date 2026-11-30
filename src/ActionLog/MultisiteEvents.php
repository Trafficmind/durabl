<?php

namespace Durabl\Plugin\ActionLog;

use Durabl\Plugin\Model\ActionLogEvent;
use Durabl\Plugin\Service\ActionLogsService;

defined( 'ABSPATH' ) || exit;

/**
 * Multisite events: sites created, deleted, moved to another address and their status
 * changed (archived, spam, deleted, public, mature), and accounts added to and removed
 * from a site. Registered on a network only.
 *
 * The site events are WordPress 5.1's; below it they are not recorded.
 */
final class MultisiteEvents {

	public const SITE_CREATED           = 'site_created';
	public const SITE_DELETED           = 'site_deleted';
	public const SITE_MOVED             = 'site_moved';
	public const SITE_STATUS_CHANGED    = 'site_status_changed';
	public const USER_ADDED_TO_SITE     = 'user_added_to_site';
	public const USER_REMOVED_FROM_SITE = 'user_removed_from_site';

	private const STATUS_FLAGS = array( 'archived', 'spam', 'deleted', 'public', 'mature' );

	/** @var callable(): ActionLogsService */
	private static $log;

	/**
	 * Hook the events; `$log` resolves the action log when one fires.
	 *
	 * @param callable(): ActionLogsService $log
	 */
	public static function register_hooks( callable $log ): void {
		if ( ! is_multisite() ) {
			return;
		}
		self::$log = $log;

		add_action( 'wp_initialize_site', array( self::class, 'on_site_created' ) );
		add_action( 'wp_delete_site', array( self::class, 'on_site_deleted' ) );
		add_action( 'wp_update_site', array( self::class, 'on_site_updated' ), 10, 2 );
		add_action( 'add_user_to_blog', array( self::class, 'on_user_added' ), 10, 3 );
		add_action( 'remove_user_from_blog', array( self::class, 'on_user_removed' ), 10, 2 );
	}

	/**
	 * `wp_initialize_site`.
	 *
	 * @param \WP_Site $site
	 */
	public static function on_site_created( $site ): void {
		if ( $site instanceof \WP_Site ) {
			self::add( self::SITE_CREATED, self::address( $site ), array( 'blog_id' => (int) $site->blog_id ) );
		}
	}

	/**
	 * `wp_delete_site`.
	 *
	 * @param \WP_Site $site
	 */
	public static function on_site_deleted( $site ): void {
		if ( $site instanceof \WP_Site ) {
			self::add( self::SITE_DELETED, self::address( $site ), array( 'blog_id' => (int) $site->blog_id ) );
		}
	}

	/**
	 * `wp_update_site`: a new address, or a status flag that changed. Core also fires it
	 * on every post publication (the blog's `last_updated`), which matches neither.
	 *
	 * @param \WP_Site      $new_site
	 * @param \WP_Site|null $old_site
	 */
	public static function on_site_updated( $new_site, $old_site = null ): void {
		if ( ! $new_site instanceof \WP_Site || ! $old_site instanceof \WP_Site ) {
			return;
		}

		if ( self::address( $new_site ) !== self::address( $old_site ) ) {
			self::add(
				self::SITE_MOVED,
				self::address( $new_site ),
				array(
					'blog_id' => (int) $new_site->blog_id,
					'from'    => self::address( $old_site ),
				)
			);
		}

		foreach ( self::STATUS_FLAGS as $flag ) {
			if ( (string) $new_site->$flag !== (string) $old_site->$flag ) {
				self::add(
					self::SITE_STATUS_CHANGED,
					self::address( $new_site ),
					array(
						'blog_id' => (int) $new_site->blog_id,
						'flag'    => $flag,
						'value'   => (int) $new_site->$flag,
					)
				);
			}
		}
	}

	/**
	 * `add_user_to_blog`.
	 *
	 * @param int    $user_id
	 * @param string $role
	 * @param int    $blog_id
	 */
	public static function on_user_added( $user_id, $role = '', $blog_id = 0 ): void {
		if ( ! is_numeric( $blog_id ) || (int) $blog_id <= 0 ) {
			return;
		}

		self::add_membership( self::USER_ADDED_TO_SITE, (int) $user_id, (int) $blog_id, array( 'role' => (string) $role ) );
	}

	/**
	 * `remove_user_from_blog`.
	 *
	 * @param int $user_id
	 * @param int $blog_id
	 */
	public static function on_user_removed( $user_id, $blog_id = 0 ): void {
		if ( ! is_numeric( $blog_id ) || (int) $blog_id <= 0 ) {
			return;
		}

		self::add_membership( self::USER_REMOVED_FROM_SITE, (int) $user_id, (int) $blog_id );
	}

	/**
	 * The label and description of one of these events, or `[]` for another type.
	 *
	 * @return array{0?: string, 1?: string}
	 */
	public static function texts( ActionLogEvent $event ): array {
		$site = (string) ( $event->data['site'] ?? $event->subject );

		switch ( $event->type ) {
			case self::SITE_CREATED:
				/* translators: %s: site address. */
				return array( __( 'Site created', 'durabl' ), sprintf( __( 'The site %s was created', 'durabl' ), $site ) );
			case self::SITE_DELETED:
				/* translators: %s: site address. */
				return array( __( 'Site deleted', 'durabl' ), sprintf( __( 'The site %s was deleted', 'durabl' ), $site ) );
			case self::SITE_MOVED:
				/* translators: 1: previous address, 2: new address. */
				return array( __( 'Site address changed', 'durabl' ), sprintf( __( 'The site %1$s moved to %2$s', 'durabl' ), (string) ( $event->data['from'] ?? '' ), $site ) );
			case self::SITE_STATUS_CHANGED:
				return array( __( 'Site status changed', 'durabl' ), self::status_text( $site, (string) ( $event->data['flag'] ?? '' ), ! empty( $event->data['value'] ) ) );
			case self::USER_ADDED_TO_SITE:
				/* translators: 1: username, 2: site address, 3: role name. */
				return array( __( 'User added to site', 'durabl' ), sprintf( __( '%1$s was added to %2$s as %3$s', 'durabl' ), $event->subject, $site, UserEvents::role_name( (string) ( $event->data['role'] ?? '' ) ) ) );
			case self::USER_REMOVED_FROM_SITE:
				/* translators: 1: username, 2: site address. */
				return array( __( 'User removed from site', 'durabl' ), sprintf( __( '%1$s was removed from %2$s', 'durabl' ), $event->subject, $site ) );
		}

		return array();
	}

	private static function status_text( string $site, string $flag, bool $on ): string {
		$texts = array(
			/* translators: %s: site address. */
			'archived' => $on ? __( 'The site %s was archived', 'durabl' ) : __( 'The site %s was unarchived', 'durabl' ),
			/* translators: %s: site address. */
			'spam'     => $on ? __( 'The site %s was marked as spam', 'durabl' ) : __( 'The site %s is no longer marked as spam', 'durabl' ),
			/* translators: %s: site address. */
			'deleted'  => $on ? __( 'The site %s was deactivated', 'durabl' ) : __( 'The site %s was activated', 'durabl' ),
			/* translators: %s: site address. */
			'public'   => $on ? __( 'The site %s is now visible to search engines', 'durabl' ) : __( 'The site %s now asks search engines not to index it', 'durabl' ),
			/* translators: %s: site address. */
			'mature'   => $on ? __( 'The site %s was marked as mature', 'durabl' ) : __( 'The site %s is no longer marked as mature', 'durabl' ),
		);

		return isset( $texts[ $flag ] ) ? sprintf( $texts[ $flag ], $site ) : '';
	}

	private static function address( \WP_Site $site ): string {
		return $site->domain . untrailingslashit( $site->path );
	}

	/**
	 * Record an account joining or leaving a site, named by the account.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function add_membership( string $type, int $user_id, int $blog_id, array $data = array() ): void {
		$user = get_userdata( $user_id );
		$site = get_site( $blog_id );
		if ( ! $user instanceof \WP_User || ! $site instanceof \WP_Site ) {
			return;
		}

		self::add(
			$type,
			$user->user_login,
			array(
				'user_id' => $user_id,
				'blog_id' => $blog_id,
				'site'    => self::address( $site ),
			) + $data
		);
	}

	/**
	 * Record one event.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function add( string $type, string $subject, array $data ): void {
		if ( null !== self::$log ) {
			( self::$log )()->add( ActionLogsService::CATEGORY_MULTISITE, $type, $subject, $data );
		}
	}
}
