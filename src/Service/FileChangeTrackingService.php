<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanPathQueueItem;
use Durabl\Plugin\Repository\ScanPathQueueRepository;
use Durabl\Plugin\Scanner\IncrementalScanCron;
use Durabl\Plugin\Scanner\ScanPathPolicy;
use Durabl\Plugin\Scanner\Settings\ScanAdvanced;

defined( 'ABSPATH' ) || exit;

/**
 * The WordPress half of change detection: the events that name the files they
 * touched. Uploads and attachment writes queue exact paths; plugin, theme and
 * core updates register their subtrees for a restricted delta pass.
 *
 * A hook never reads or hashes a file — it normalises the path, keeps it only if
 * it is inside the monitoring scope, and writes one multi-row enqueue. It never
 * breaks the upload or update it runs inside: every failure is logged and
 * swallowed. What a hook misses (FTP, a direct write, a rename) the delta walk
 * finds.
 *
 * Registration is static and costs nothing; the service graph is built only when
 * an event fires with monitoring on.
 */
class FileChangeTrackingService {

	/** @var ScanPathPolicy */
	private $policy;
	/** @var ScanPathQueueRepository */
	private $queue;
	/** @var FileDeltaScanService */
	private $delta;

	public function __construct(
		ScanPathPolicy $policy,
		ScanPathQueueRepository $queue,
		FileDeltaScanService $delta
	) {
		$this->policy = $policy;
		$this->queue  = $queue;
		$this->delta  = $delta;
	}

	/** Whether background monitoring is on (a cheap option read). */
	public static function enabled(): bool {
		return ScanAdvanced::incremental_monitoring();
	}

	/**
	 * Wires the hooks to a lazily resolved instance.
	 *
	 * @param callable():self $resolve
	 */
	public static function register_hooks( callable $resolve ): void {
		/**
		 * Calls one tracking method on the resolved instance while monitoring is on.
		 *
		 * @param 'track_files'|'track_attachment'|'track_upgrade'|'track_automatic_updates' $method
		 * @param mixed[]                                                                     $args
		 */
		$run = static function ( string $method, array $args ) use ( $resolve ): void {
			if ( ! self::enabled() ) {
				return;
			}
			try {
				$service = $resolve();
				switch ( $method ) {
					case 'track_files':
						$service->track_files( ...$args );
						break;
					case 'track_attachment':
						$service->track_attachment( ...$args );
						break;
					case 'track_upgrade':
						$service->track_upgrade( ...$args );
						break;
					case 'track_automatic_updates':
						$service->track_automatic_updates( ...$args );
						break;
				}
			} catch ( \Throwable $e ) {
				Logger::log_warning( 'Incremental scan: a file-change hook failed.', array( 'exception' => get_class( $e ) ) );
			}
		};

		add_filter(
			'wp_handle_upload',
			static function ( $upload ) use ( $run ) {
				if ( is_array( $upload ) && ! empty( $upload['file'] ) && empty( $upload['error'] ) ) {
					$run( 'track_files', array( array( (string) $upload['file'] ) ) );
				}
				return $upload;
			}
		);
		$attachment = static function ( $post_id ) use ( $run ) {
			$run( 'track_attachment', array( (int) $post_id, null ) );
		};
		add_action( 'add_attachment', $attachment );
		add_action( 'edit_attachment', $attachment );
		add_action( 'delete_attachment', $attachment );
		add_filter(
			'wp_update_attachment_metadata',
			static function ( $data, $attachment_id = 0 ) use ( $run ) {
				if ( ! is_numeric( $attachment_id ) ) {
					return $data;
				}
				$run( 'track_attachment', array( (int) $attachment_id, is_array( $data ) ? $data : null ) );
				return $data;
			},
			10,
			2
		);
		add_action(
			'upgrader_process_complete',
			static function ( $upgrader, $hook_extra = null ) use ( $run ) {
				if ( ! is_array( $hook_extra ) ) {
					return;
				}
				$run( 'track_upgrade', array( $hook_extra, self::install_destination( $upgrader ) ) );
			},
			10,
			2
		);
		add_action(
			'automatic_updates_complete',
			static function ( $results ) use ( $run ) {
				$run( 'track_automatic_updates', array( is_array( $results ) ? $results : array() ) );
			}
		);
	}

	/**
	 * Queues the monitored ones among absolute paths WordPress handed us.
	 *
	 * @param string[] $abs_paths
	 */
	public function track_files( array $abs_paths ): void {
		$rels = array();
		foreach ( $abs_paths as $abs ) {
			$rel = $this->policy->rel_from_abs( (string) $abs );
			if ( null !== $rel && $this->policy->validate_logical( $rel )['ok'] ) {
				$rels[] = $rel;
			}
		}
		if ( empty( $rels ) ) {
			return;
		}
		if ( $this->queue->enqueue( $rels, ScanPathQueueItem::SOURCE_HOOK, time() ) ) {
			IncrementalScanCron::book_targeted_now();
		} else {
			Logger::log_warning( 'Incremental scan: queuing uploaded files failed; the delta walk will find them.' );
		}
	}

	/**
	 * An attachment's original and every generated size. Metadata about to be
	 * saved is passed in by its filter; otherwise the stored metadata is read.
	 *
	 * @param array<string,mixed>|null $metadata
	 */
	public function track_attachment( int $post_id, ?array $metadata ): void {
		$original = (string) get_attached_file( $post_id );
		if ( '' === $original ) {
			return;
		}
		$original = str_replace( '\\', '/', $original );
		$files    = array( $original );
		$meta     = $metadata ?? wp_get_attachment_metadata( $post_id );
		if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( is_array( $size ) && ! empty( $size['file'] ) ) {
					$files[] = dirname( $original ) . '/' . basename( (string) $size['file'] );
				}
			}
		}
		$this->track_files( array_unique( $files ) );
	}

	/**
	 * A plugin, theme or core install/update: subtrees become priority roots,
	 * single files are queued directly.
	 *
	 * @param array<string,mixed> $hook_extra  `{type, action, plugin(s)|theme(s)}` as core passes it.
	 * @param string|null         $destination Where an install unpacked the package.
	 */
	public function track_upgrade( array $hook_extra, ?string $destination = null ): void {
		$type = (string) ( $hook_extra['type'] ?? '' );

		// A fresh install (an uploaded ZIP included) names no plugin or theme in
		// $hook_extra — only the upgrader's result says where it landed.
		if ( 'install' === ( $hook_extra['action'] ?? '' ) && in_array( $type, array( 'plugin', 'theme' ), true ) && null !== $destination ) {
			$this->priority_root( $destination );
			return;
		}

		if ( 'plugin' === $type && defined( 'WP_PLUGIN_DIR' ) ) {
			foreach ( self::names( $hook_extra, 'plugins', 'plugin' ) as $plugin_file ) {
				$dir = dirname( $plugin_file );
				if ( '.' === $dir || '' === $dir ) {
					$this->track_files( array( WP_PLUGIN_DIR . '/' . $plugin_file ) );
				} else {
					$this->priority_root( WP_PLUGIN_DIR . '/' . $dir );
				}
			}
		}

		if ( 'theme' === $type ) {
			foreach ( self::names( $hook_extra, 'themes', 'theme' ) as $stylesheet ) {
				$this->priority_root( get_theme_root( $stylesheet ) . '/' . $stylesheet );
			}
		}

		if ( 'core' === $type ) {
			$this->priority_root( ABSPATH . 'wp-admin' );
			$this->priority_root( ABSPATH . WPINC );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_scandir -- A name listing of the install root; no file is read.
			$entries = scandir( ABSPATH );
			$root    = array();
			foreach ( false === $entries ? array() : $entries as $entry ) {
				if ( Str::ends_with( $entry, '.php' ) ) {
					$root[] = ABSPATH . $entry;
				}
			}
			$this->track_files( $root );
		}
	}

	/**
	 * WordPress' background auto-updates, re-expressed as upgrader payloads.
	 *
	 * @param array<string,mixed> $results `{plugin|theme|core: [(object){item}]}`.
	 */
	public function track_automatic_updates( array $results ): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$names = array();
			foreach ( (array) ( $results[ $type ] ?? array() ) as $result ) {
				$item = is_object( $result ) ? ( $result->item ?? null ) : null;
				$name = is_object( $item ) ? (string) ( $item->$type ?? '' ) : '';
				if ( '' !== $name ) {
					$names[] = $name;
				}
			}
			if ( ! empty( $names ) ) {
				$this->track_upgrade(
					array(
						'type'      => $type,
						$type . 's' => $names,
					)
				);
			}
		}
		if ( ! empty( $results['core'] ) ) {
			$this->track_upgrade( array( 'type' => 'core' ) );
		}
	}

	/**
	 * The directory an install unpacked into, from the upgrader's result.
	 *
	 * @param mixed $upgrader
	 */
	private static function install_destination( $upgrader ): ?string {
		$result = is_object( $upgrader ) && isset( $upgrader->result ) && is_array( $upgrader->result ) ? $upgrader->result : array();
		$dir    = isset( $result['destination'] ) ? rtrim( str_replace( '\\', '/', (string) $result['destination'] ), '/' ) : '';
		return '' !== $dir ? $dir : null;
	}

	private function priority_root( string $abs_dir ): void {
		$rel = $this->policy->rel_from_abs( $abs_dir );
		if ( null !== $rel ) {
			$this->delta->add_priority_root( $rel );
			IncrementalScanCron::book_delta_now();
		}
	}

	/**
	 * The identifiers in an upgrader payload, from the bulk key or the single one.
	 *
	 * @param array<string,mixed> $hook_extra
	 * @return string[]
	 */
	private static function names( array $hook_extra, string $bulk_key, string $single_key ): array {
		$values = $hook_extra[ $bulk_key ] ?? ( $hook_extra[ $single_key ] ?? array() );
		$out    = array();
		foreach ( is_array( $values ) ? $values : array( $values ) as $value ) {
			$value = trim( (string) $value );
			if ( '' !== $value ) {
				$out[] = $value;
			}
		}
		return $out;
	}
}
