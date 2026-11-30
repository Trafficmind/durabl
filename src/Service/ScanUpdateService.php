<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\ScanLockGuard;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Tools\Filesystem\WpFilesystem;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Installs the updates WordPress has on offer for plugins, themes or core, from the Scan
 * page — through core's own upgraders, so maintenance mode, the core update lock,
 * re-activation and the `upgrader_process_complete` listeners (the CDN invalidation
 * among them) behave exactly as on Dashboard → Updates.
 *
 * Only what the update transients offer is installed: an item with no pending update is
 * reported as such rather than reinstalled. Each item's outcome is answered in a 200; an
 * upgrader's own message is logged, never returned, since it can carry server paths.
 *
 * After the installs, the latest closed run's update findings whose installed version has
 * caught up with the version they offered are closed and the run's counters recounted —
 * an update resolves its finding at once rather than on the next scan.
 */
class ScanUpdateService {

	public const TYPE_CORE   = 'core';
	public const TYPE_PLUGIN = 'plugin';
	public const TYPE_THEME  = 'theme';

	public const TYPES = array( self::TYPE_CORE, self::TYPE_PLUGIN, self::TYPE_THEME );

	/**
	 * Serialises installs across the network: two upgraders over the same directory can
	 * leave a half-replaced plugin, and `bulk_upgrade()` takes no lock of its own.
	 */
	private const LOCK = 'scan_updates';

	public const CAPABILITIES = array(
		self::TYPE_CORE   => 'update_core',
		self::TYPE_PLUGIN => 'update_plugins',
		self::TYPE_THEME  => 'update_themes',
	);

	/** @var ScanIssuesRepository|null */
	private $issues;

	/** @var ScanRunsRepository|null */
	private $runs;

	/** @var ScanRunRecount|null */
	private $recount;

	/** @var ScanLockGuard|null */
	private $scan_lock;

	/**
	 * The repositories and the recount are what closing resolved update findings
	 * takes, and the scan guard what refuses an install during a scan; all four are
	 * autowired in production and absent where the service is exercised without a
	 * database.
	 */
	public function __construct( ?ScanIssuesRepository $issues = null, ?ScanRunsRepository $runs = null, ?ScanRunRecount $recount = null, ?ScanLockGuard $scan_lock = null ) {
		$this->issues    = $issues;
		$this->runs      = $runs;
		$this->recount   = $recount;
		$this->scan_lock = $scan_lock;
	}

	/**
	 * Installs the pending updates of the given items.
	 *
	 * @param string   $type  One of {@see TYPES}.
	 * @param string[] $items Plugin files or theme stylesheets; ignored for core.
	 * @return array{results:array<int,array{item:string,updated:bool,version:?string,error:?string}>}|\WP_Error
	 */
	public function update( string $type, array $items ) {
		// The route's enum admits only the known types; an unknown one has no capability to hold.
		if ( ! isset( self::CAPABILITIES[ $type ] ) || ! current_user_can( self::CAPABILITIES[ $type ] ) ) {
			return ApiError::permission( 'update_not_allowed', __( 'You are not allowed to install updates', 'durabl' ) );
		}

		// A scan hashes the files an upgrader replaces, so an install during one
		// corrupts that run's results. Asked again inside the lock, before any install.
		if ( $this->scan_running() ) {
			return self::scan_in_progress();
		}

		$result = NamedLock::with_network(
			self::LOCK,
			0,
			function () use ( $type, $items ) {
				return $this->install( $type, $items );
			}
		);
		if ( null !== $result ) {
			return $result;
		}
		if ( NamedLock::held_network( self::LOCK ) ) {
			return ApiError::precondition( 'update_in_progress', __( 'Another update is being installed. Try again when it finishes.', 'durabl' ) );
		}

		// Nobody holds the lock, so the server cannot take one at all (a proxy or managed
		// database without advisory locks): install unserialised rather than never.
		return $this->install( $type, $items );
	}

	private function scan_running(): bool {
		return null !== $this->scan_lock && $this->scan_lock->is_in_progress();
	}

	private static function scan_in_progress(): \WP_Error {
		return ApiError::precondition( 'scan_in_progress', __( 'Wait for the scan to finish before installing updates', 'durabl' ) );
	}

	/**
	 * Runs the upgraders, or asks for filesystem credentials first. An install outlives a
	 * short `max_execution_time` and must not stop half-way when the browser goes, or the
	 * site is left in maintenance mode.
	 *
	 * @param string[] $items
	 * @return array{results:array<int,array{item:string,updated:bool,version:?string,error:?string}>}|\WP_Error
	 */
	private function install( string $type, array $items ) {
		if ( $this->scan_running() ) {
			return self::scan_in_progress();
		}

		self::load_upgrader();

		if ( null === WpFilesystem::init() ) {
			// Not a failure: the request was understood and the UI must collect
			// filesystem credentials first — the same answer Repair and Delete give.
			return new \WP_Error( 'needs_filesystem_credentials', __( 'Filesystem credentials are required to install updates.', 'durabl' ), array( 'status' => 200 ) );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- disabled on some hosts; the install runs either way.
		}
		ignore_user_abort( true );
		wp_raise_memory_limit( 'admin' );

		switch ( $type ) {
			case self::TYPE_PLUGIN:
				$results = $this->update_plugins( $items );
				break;
			case self::TYPE_THEME:
				$results = $this->update_themes( $items );
				break;
			default:
				$results = array( $this->update_core() );
		}

		// The installs are done and their outcome is the answer; closing the findings
		// they resolved must not turn it into an error.
		try {
			$this->close_resolved_findings( $results );
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'Scanner: closing resolved update findings failed.', array( 'exception' => get_class( $e ) ) );
		}

		return array( 'results' => $results );
	}

	/**
	 * Updates the given plugins that have an update on offer — never Durabl itself: the
	 * upgrader replaces its files while this request still runs its code (the rest of the
	 * install, the findings sweep, the response, the request recorder at shutdown), and a
	 * class first loaded after the swap comes from the new release while the classes and
	 * the authoritative classmap already in memory are the old one's.
	 *
	 * @param string[] $files
	 * @return array<int,array{item:string,updated:bool,version:?string,error:?string}>
	 */
	private function update_plugins( array $files ): array {
		$updates = get_site_transient( 'update_plugins' );
		$pending = is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ? $updates->response : array();

		$results = array();
		if ( in_array( DURABL_PLUGIN_BASENAME, $files, true ) ) {
			$files     = array_values( array_diff( $files, array( DURABL_PLUGIN_BASENAME ) ) );
			$results[] = array(
				'item'    => DURABL_PLUGIN_BASENAME,
				'updated' => false,
				'version' => null,
				'error'   => __( 'Durabl cannot update itself from this page. Update it from Dashboard → Updates.', 'durabl' ),
			);
		}

		list( $offered, $refused ) = $this->split_offered( $files, array_keys( $pending ) );
		$results                   = array_merge( $results, $refused );
		if ( array() === $offered ) {
			return $results;
		}

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		$outcomes = $upgrader->bulk_upgrade( $offered );
		wp_clean_plugins_cache();

		$installed = get_plugins();
		foreach ( $offered as $file ) {
			$version   = isset( $installed[ $file ]['Version'] ) ? (string) $installed[ $file ]['Version'] : null;
			$results[] = $this->outcome( $file, is_array( $outcomes ) ? ( $outcomes[ $file ] ?? null ) : null, $version, $skin );
		}

		return $results;
	}

	/**
	 * Updates the given themes that have an update on offer.
	 *
	 * @param string[] $stylesheets
	 * @return array<int,array{item:string,updated:bool,version:?string,error:?string}>
	 */
	private function update_themes( array $stylesheets ): array {
		$updates = get_site_transient( 'update_themes' );
		$pending = is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ? $updates->response : array();

		list( $offered, $results ) = $this->split_offered( $stylesheets, array_keys( $pending ) );
		if ( array() === $offered ) {
			return $results;
		}

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Theme_Upgrader( $skin );
		$outcomes = $upgrader->bulk_upgrade( $offered );
		wp_clean_themes_cache();

		foreach ( $offered as $stylesheet ) {
			$theme     = wp_get_theme( $stylesheet );
			$version   = $theme->exists() ? (string) $theme->get( 'Version' ) : null;
			$results[] = $this->outcome( $stylesheet, is_array( $outcomes ) ? ( $outcomes[ $stylesheet ] ?? null ) : null, $version, $skin );
		}

		return $results;
	}

	/**
	 * Updates WordPress to the release on offer.
	 *
	 * @return array{item:string,updated:bool,version:?string,error:?string}
	 */
	private function update_core(): array {
		$offer = null;
		foreach ( (array) get_core_updates() as $candidate ) {
			if ( is_object( $candidate ) && 'upgrade' === ( $candidate->response ?? '' ) ) {
				$offer = $candidate;
				break;
			}
		}

		if ( null === $offer ) {
			return $this->not_offered( 'WordPress' );
		}

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Core_Upgrader( $skin );
		$outcome  = $upgrader->upgrade( $offer );

		// The upgrade replaces the files this request booted from; `$wp_version` in
		// memory still names the old release, so the new one is read from its offer.
		return $this->outcome( 'WordPress', is_wp_error( $outcome ) || ! (bool) $outcome ? $outcome : true, (string) ( $offer->current ?? '' ), $skin );
	}

	/**
	 * Splits the requested items into those an update is on offer for and the reports
	 * for the rest.
	 *
	 * @param string[]               $requested
	 * @param array<int, int|string> $pending The update transient's response keys: PHP reads a
	 *                                        numeric name as an int key, which the strict
	 *                                        comparison below then does not match.
	 * @return array{0:string[],1:array<int,array{item:string,updated:bool,version:?string,error:?string}>}
	 */
	private function split_offered( array $requested, array $pending ): array {
		$offered = array();
		$results = array();
		foreach ( array_unique( array_map( 'strval', $requested ) ) as $item ) {
			if ( in_array( $item, $pending, true ) ) {
				$offered[] = $item;
			} else {
				$results[] = $this->not_offered( $item );
			}
		}

		return array( $offered, $results );
	}

	/**
	 * The report for an item no update is on offer for.
	 *
	 * @return array{item:string,updated:bool,version:?string,error:?string}
	 */
	private function not_offered( string $item ): array {
		return array(
			'item'    => $item,
			'updated' => false,
			'version' => null,
			'error'   => __( 'No update is available for this item.', 'durabl' ),
		);
	}

	/**
	 * The report for an item the upgrader ran on, logging a failure.
	 *
	 * @param mixed $outcome What the upgrader answered for this item.
	 * @return array{item:string,updated:bool,version:?string,error:?string}
	 */
	private function outcome( string $item, $outcome, ?string $version, \WP_Ajax_Upgrader_Skin $skin ): array {
		$updated = null !== $outcome && false !== $outcome && ! is_wp_error( $outcome );
		if ( ! $updated ) {
			Logger::log_warning(
				'Scanner: an update could not be installed.',
				array(
					'path'        => $item,
					'error_code'  => is_wp_error( $outcome ) ? $outcome->get_error_code() : null,
					'first_error' => (string) $skin->get_error_messages(),
				)
			);
		}

		return array(
			'item'    => $item,
			'updated' => $updated,
			'version' => $updated ? $version : null,
			'error'   => $updated ? null : __( 'The update could not be installed.', 'durabl' ),
		);
	}

	/**
	 * Closes the latest closed run's open update findings whose component now sits at or
	 * past the version the finding named — an update installed here (or anywhere since
	 * the scan ran) resolves the finding, and leaving it open until the next scan would
	 * keep reporting a version no longer installed. The rows go, as the page's own
	 * "Mark as fixed" deletes, and the run's counters are re-counted to match.
	 *
	 * Findings without an `available` version in their context, or naming a component
	 * that is gone, are left alone.
	 *
	 * @param array<int,array{item:string,updated:bool,version:?string,error:?string}> $results
	 */
	private function close_resolved_findings( array $results ): void {
		if ( null === $this->issues || null === $this->runs ) {
			return;
		}

		$run = $this->runs->latest_closed();
		if ( null === $run ) {
			return;
		}

		$findings = $this->issues->find_open_by_types(
			$run->id,
			array(
				CheckFinding::TYPE_CORE_UPDATE,
				CheckFinding::TYPE_PLUGIN_UPDATE,
				CheckFinding::TYPE_THEME_UPDATE,
			)
		);
		if ( array() === $findings ) {
			return;
		}

		// A core upgrade replaced the files this request booted from, so get_bloginfo()
		// still names the old release; the version the upgrader reported stands in.
		$core_version = (string) get_bloginfo( 'version' );
		foreach ( $results as $result ) {
			if ( $result['updated'] && null !== $result['version'] && 'WordPress' === $result['item'] ) {
				$core_version = $result['version'];
			}
		}

		$plugins = get_plugins(); // plugin.php is loaded by load_upgrader().

		$closed = array();
		foreach ( $findings as $finding ) {
			$context   = is_array( $finding->context ) ? $finding->context : array();
			$available = (string) ( $context['available'] ?? '' );
			if ( '' === $available ) {
				continue;
			}

			$installed = $this->installed_version( $finding->type, (string) ( $context['c_key'] ?? '' ), $core_version, $plugins );
			if ( null !== $installed && version_compare( $installed, $available, '>=' ) ) {
				$closed[] = $finding->id;
			}
		}

		if ( array() === $closed ) {
			return;
		}

		$this->issues->delete_by_ids( $closed );

		if ( null !== $this->recount ) {
			$this->recount->recount_run( $run->id );
		}

		Logger::log_info(
			'Scanner: update findings closed by an installed update.',
			array(
				'run_id' => $run->id,
				'count'  => count( $closed ),
			)
		);
	}

	/**
	 * Version of the component an update finding names, as installed now — null when
	 * the component is gone. A plugin finding's `c_key` is its plugin file.
	 *
	 * @param array<string,array<string,mixed>> $plugins The installed plugins.
	 */
	private function installed_version( string $type, string $c_key, string $core_version, array $plugins ): ?string {
		switch ( $type ) {
			case CheckFinding::TYPE_CORE_UPDATE:
				return $core_version;
			case CheckFinding::TYPE_PLUGIN_UPDATE:
				return isset( $plugins[ $c_key ] ) ? (string) ( $plugins[ $c_key ]['Version'] ?? '' ) : null;
			default:
				if ( '' === $c_key ) {
					return null;
				}
				$theme = wp_get_theme( $c_key );
				return $theme->exists() ? (string) $theme->get( 'Version' ) : null;
		}
	}

	private static function load_upgrader(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		if ( ! class_exists( '\WP_Ajax_Upgrader_Skin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-ajax-upgrader-skin.php';
		}
	}
}
