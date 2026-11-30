<?php

namespace Durabl\Plugin\ActionLog;

use Durabl\Plugin\Model\ActionLogEvent;
use Durabl\Plugin\Service\ActionLogsService;

defined( 'ABSPATH' ) || exit;

/**
 * Content events, recorded in the "All events" mode only: posts, pages and other
 * content types with an admin screen published, updated, trashed, restored and deleted,
 * and media uploaded and deleted.
 *
 * Autosaves, revisions and auto-drafts are left out: they are the editor working, not
 * someone changing the site.
 */
final class ContentEvents {

	public const POST_PUBLISHED = 'post_published';
	public const POST_UPDATED   = 'post_updated';
	public const POST_TRASHED   = 'post_trashed';
	public const POST_RESTORED  = 'post_restored';
	public const POST_DELETED   = 'post_deleted';
	public const MEDIA_UPLOADED = 'media_uploaded';
	public const MEDIA_DELETED  = 'media_deleted';

	/** Content types with an admin screen that are still not content anyone edits. */
	private const SKIPPED_TYPES = array( 'attachment', 'revision', 'nav_menu_item', 'customize_changeset', 'custom_css', 'oembed_cache', 'user_request', 'wp_global_styles', 'wp_font_family', 'wp_font_face' );

	/** @var callable(): ActionLogsService */
	private static $log;

	/**
	 * Hook the events; `$log` resolves the action log when one fires.
	 *
	 * @param callable(): ActionLogsService $log
	 */
	public static function register_hooks( callable $log ): void {
		self::$log = $log;

		add_action( 'transition_post_status', array( self::class, 'on_transition' ), 10, 3 );
		add_action( 'post_updated', array( self::class, 'on_updated' ), 10, 3 );
		add_action( 'before_delete_post', array( self::class, 'on_delete' ) );
		add_action( 'add_attachment', array( self::class, 'on_media_uploaded' ) );
		add_action( 'delete_attachment', array( self::class, 'on_media_deleted' ) );
	}

	/**
	 * `transition_post_status`: published, trashed, restored.
	 *
	 * @param string        $new_status
	 * @param string        $old_status
	 * @param \WP_Post|null $post
	 */
	public static function on_transition( $new_status, $old_status = '', $post = null ): void {
		if ( $new_status === $old_status || ! self::is_content( $post ) ) {
			return;
		}

		if ( 'trash' === $new_status ) {
			self::add( self::POST_TRASHED, $post );
		} elseif ( 'trash' === $old_status ) {
			self::add( self::POST_RESTORED, $post );
		} elseif ( 'publish' === $new_status ) {
			self::add( self::POST_PUBLISHED, $post );
		}
	}

	/**
	 * `post_updated`: a save that kept the status and changed the title or the content.
	 * A status change is the transition's to record.
	 *
	 * @param int           $post_id
	 * @param \WP_Post|null $after
	 * @param \WP_Post|null $before
	 */
	public static function on_updated( $post_id, $after = null, $before = null ): void {
		if ( ! $before instanceof \WP_Post || ! self::is_content( $after ) || $after->post_status !== $before->post_status || 'trash' === $after->post_status ) {
			return;
		}
		if ( $after->post_title !== $before->post_title || $after->post_content !== $before->post_content ) {
			self::add( self::POST_UPDATED, $after );
		}
	}

	/**
	 * `before_delete_post`: while the post can still be read. WordPress also empties
	 * old auto-drafts here every day, which `is_content()` leaves out.
	 *
	 * @param int $post_id
	 */
	public static function on_delete( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( self::is_content( $post ) ) {
			self::add( self::POST_DELETED, $post );
		}
	}

	/**
	 * `add_attachment`.
	 *
	 * @param int $post_id
	 */
	public static function on_media_uploaded( $post_id ): void {
		self::add_media( self::MEDIA_UPLOADED, (int) $post_id );
	}

	/**
	 * `delete_attachment`.
	 *
	 * @param int $post_id
	 */
	public static function on_media_deleted( $post_id ): void {
		self::add_media( self::MEDIA_DELETED, (int) $post_id );
	}

	/**
	 * The label and description of one of these events, or `[]` for another type.
	 *
	 * @return array{0?: string, 1?: string}
	 */
	public static function texts( ActionLogEvent $event ): array {
		$title = $event->subject;
		$id    = (int) ( $event->data['post_id'] ?? 0 );
		$kind  = (string) ( $event->data['type_name'] ?? '' );

		switch ( $event->type ) {
			case self::POST_PUBLISHED:
				/* translators: 1: content type name, e.g. "Post", 2: title, 3: post ID. */
				return array( __( 'Content published', 'durabl' ), sprintf( __( '%1$s "%2$s" (ID %3$d) was published', 'durabl' ), $kind, $title, $id ) );
			case self::POST_UPDATED:
				/* translators: 1: content type name, e.g. "Post", 2: title, 3: post ID. */
				return array( __( 'Content updated', 'durabl' ), sprintf( __( '%1$s "%2$s" (ID %3$d) was updated', 'durabl' ), $kind, $title, $id ) );
			case self::POST_TRASHED:
				/* translators: 1: content type name, e.g. "Post", 2: title, 3: post ID. */
				return array( __( 'Content moved to trash', 'durabl' ), sprintf( __( '%1$s "%2$s" (ID %3$d) was moved to the trash', 'durabl' ), $kind, $title, $id ) );
			case self::POST_RESTORED:
				/* translators: 1: content type name, e.g. "Post", 2: title, 3: post ID. */
				return array( __( 'Content restored', 'durabl' ), sprintf( __( '%1$s "%2$s" (ID %3$d) was restored from the trash', 'durabl' ), $kind, $title, $id ) );
			case self::POST_DELETED:
				/* translators: 1: content type name, e.g. "Post", 2: title, 3: post ID. */
				return array( __( 'Content deleted', 'durabl' ), sprintf( __( '%1$s "%2$s" (ID %3$d) was deleted permanently', 'durabl' ), $kind, $title, $id ) );
			case self::MEDIA_UPLOADED:
				/* translators: 1: file name, 2: attachment ID. */
				return array( __( 'Media uploaded', 'durabl' ), sprintf( __( 'The file %1$s (ID %2$d) was uploaded', 'durabl' ), $title, $id ) );
			case self::MEDIA_DELETED:
				/* translators: 1: file name, 2: attachment ID. */
				return array( __( 'Media deleted', 'durabl' ), sprintf( __( 'The file %1$s (ID %2$d) was deleted', 'durabl' ), $title, $id ) );
		}

		return array();
	}

	/**
	 * Whether a post is content someone edits, as opposed to the editor's own working copies.
	 *
	 * @param mixed $post
	 * @phpstan-assert-if-true \WP_Post $post
	 */
	private static function is_content( $post ): bool {
		if ( ! $post instanceof \WP_Post || in_array( $post->post_type, self::SKIPPED_TYPES, true ) || 'auto-draft' === $post->post_status ) {
			return false;
		}
		if ( (bool) wp_is_post_revision( $post ) || (bool) wp_is_post_autosave( $post ) ) {
			return false;
		}
		$type = get_post_type_object( $post->post_type );

		return null !== $type && ! empty( $type->show_ui );
	}

	private static function add( string $type, \WP_Post $post ): void {
		$object = get_post_type_object( $post->post_type );
		self::record(
			$type,
			'' !== $post->post_title ? $post->post_title : __( '(no title)', 'durabl' ),
			array(
				'post_id'   => (int) $post->ID,
				'post_type' => $post->post_type,
				'type_name' => null !== $object ? (string) $object->labels->singular_name : $post->post_type,
			)
		);
	}

	private static function add_media( string $type, int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$file = get_post_meta( $post_id, '_wp_attached_file', true );

		self::record( $type, is_string( $file ) && '' !== $file ? wp_basename( $file ) : $post->post_title, array( 'post_id' => $post_id ) );
	}

	/**
	 * Record one event.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function record( string $type, string $subject, array $data ): void {
		if ( null !== self::$log ) {
			( self::$log )()->add( ActionLogsService::CATEGORY_CONTENT, $type, $subject, $data );
		}
	}
}
