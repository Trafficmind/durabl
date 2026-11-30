<?php

namespace Durabl\Plugin\ActionLog;

use Durabl\Plugin\Model\ActionLogEvent;
use Durabl\Plugin\Service\ActionLogsService;

defined( 'ABSPATH' ) || exit;

/**
 * Plugins, themes & updates events: plugins and themes installed, activated, switched,
 * updated and deleted, and WordPress itself updated.
 *
 * Hooked on every request but cheap: the log is resolved only when one of these fires.
 */
final class UpdateEvents {

	public const PLUGIN_INSTALLED   = 'plugin_installed';
	public const PLUGIN_ACTIVATED   = 'plugin_activated';
	public const PLUGIN_DEACTIVATED = 'plugin_deactivated';
	public const PLUGIN_UPDATED     = 'plugin_updated';
	public const PLUGIN_DELETED     = 'plugin_deleted';
	public const THEME_INSTALLED    = 'theme_installed';
	public const THEME_SWITCHED     = 'theme_switched';
	public const THEME_UPDATED      = 'theme_updated';
	public const THEME_DELETED      = 'theme_deleted';
	public const CORE_UPDATED       = 'core_updated';

	/** @var callable(): ActionLogsService */
	private static $log;

	/**
	 * Versions before an update and names before a deletion, by plugin file or theme
	 * stylesheet: afterwards the files say something else, or nothing.
	 *
	 * @var array<string, array{name: string, version: string}>
	 */
	private static $before = array();

	/**
	 * Hook the events; `$log` resolves the action log when one fires.
	 *
	 * @param callable(): ActionLogsService $log
	 */
	public static function register_hooks( callable $log ): void {
		self::$log = $log;

		add_action( 'activated_plugin', array( self::class, 'on_activated' ), 10, 2 );
		add_action( 'deactivated_plugin', array( self::class, 'on_deactivated' ), 10, 2 );
		add_action( 'delete_plugin', array( self::class, 'remember_plugin' ) );
		add_action( 'deleted_plugin', array( self::class, 'on_plugin_deleted' ), 10, 2 );
		add_filter( 'upgrader_pre_install', array( self::class, 'remember_before_update' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( self::class, 'on_upgrader_complete' ), 10, 2 );
		// Fired on success only, with the new version: `$wp_version` still holds the old one.
		add_action( '_core_updated_successfully', array( self::class, 'on_core_updated' ) );
		add_action( 'switch_theme', array( self::class, 'on_switch_theme' ), 10, 3 );
		add_action( 'deleted_theme', array( self::class, 'on_theme_deleted' ), 10, 2 );
	}

	/**
	 * `activated_plugin`.
	 *
	 * @param string $plugin
	 * @param bool   $network_wide
	 */
	public static function on_activated( $plugin, $network_wide = false ): void {
		self::add_plugin( self::PLUGIN_ACTIVATED, (string) $plugin, array( 'network_wide' => (bool) $network_wide ) );
	}

	/**
	 * `deactivated_plugin`.
	 *
	 * @param string $plugin
	 * @param bool   $network_wide
	 */
	public static function on_deactivated( $plugin, $network_wide = false ): void {
		self::add_plugin( self::PLUGIN_DEACTIVATED, (string) $plugin, array( 'network_wide' => (bool) $network_wide ) );
	}

	/**
	 * `delete_plugin`: the name, while the file is still there.
	 *
	 * @param string $plugin
	 */
	public static function remember_plugin( $plugin ): void {
		self::$before[ (string) $plugin ] = self::plugin( (string) $plugin );
	}

	/**
	 * `deleted_plugin`.
	 *
	 * @param string $plugin
	 * @param bool   $deleted
	 */
	public static function on_plugin_deleted( $plugin, $deleted = false ): void {
		$info = self::$before[ (string) $plugin ] ?? null;
		if ( $deleted && null !== $info ) {
			self::add( self::PLUGIN_DELETED, $info['name'], array( 'plugin' => (string) $plugin ) + $info );
		}
	}

	/**
	 * `upgrader_pre_install`: the version an update replaces. Returns the answer untouched.
	 *
	 * @param mixed                $response
	 * @param array<string, mixed> $hook_extra
	 * @return mixed
	 */
	public static function remember_before_update( $response, $hook_extra = array() ) {
		if ( is_array( $hook_extra ) && isset( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) ) {
			self::$before[ $hook_extra['plugin'] ] = self::plugin( $hook_extra['plugin'] );
		}
		if ( is_array( $hook_extra ) && isset( $hook_extra['theme'] ) && is_string( $hook_extra['theme'] ) ) {
			self::$before[ $hook_extra['theme'] ] = self::theme( $hook_extra['theme'] );
		}

		return $response;
	}

	/**
	 * `_core_updated_successfully`.
	 *
	 * @param string $version
	 */
	public static function on_core_updated( $version ): void {
		self::add( self::CORE_UPDATED, 'WordPress', array( 'version' => (string) $version ) );
	}

	/**
	 * `upgrader_process_complete`: plugin and theme installs and updates, one item or a
	 * bulk run. A bulk run lists every item asked for, so an update is recorded only when
	 * it was installed and the version changed.
	 *
	 * @param \WP_Upgrader|mixed        $upgrader
	 * @param array<string, mixed>|null $hook_extra
	 */
	public static function on_upgrader_complete( $upgrader, $hook_extra = null ): void {
		if ( ! is_array( $hook_extra ) ) {
			return;
		}
		$type   = $hook_extra['type'] ?? '';
		$action = $hook_extra['action'] ?? '';

		if ( 'install' === $action ) {
			if ( 'plugin' === $type && is_object( $upgrader ) && method_exists( $upgrader, 'plugin_info' ) && $upgrader->plugin_info() ) {
				self::add_plugin( self::PLUGIN_INSTALLED, (string) $upgrader->plugin_info() );
			}
			if ( 'theme' === $type && is_object( $upgrader ) && method_exists( $upgrader, 'theme_info' ) && $upgrader->theme_info() instanceof \WP_Theme ) {
				self::add_theme( self::THEME_INSTALLED, $upgrader->theme_info()->get_stylesheet() );
			}
			return;
		}

		if ( 'update' !== $action ) {
			return;
		}
		if ( 'plugin' === $type ) {
			foreach ( self::items( $hook_extra, 'plugin' ) as $plugin ) {
				if ( isset( self::$before[ $plugin ] ) && self::plugin( $plugin )['version'] !== self::$before[ $plugin ]['version'] ) {
					self::add_plugin( self::PLUGIN_UPDATED, $plugin, array( 'from' => self::$before[ $plugin ]['version'] ) );
				}
			}
		}
		if ( 'theme' === $type ) {
			foreach ( self::items( $hook_extra, 'theme' ) as $theme ) {
				if ( ! isset( self::$before[ $theme ] ) ) {
					continue;
				}
				// An automatic update leaves the theme cache as it was, with the headers read before it.
				wp_get_theme( $theme )->cache_delete();
				if ( self::theme( $theme )['version'] !== self::$before[ $theme ]['version'] ) {
					self::add_theme( self::THEME_UPDATED, $theme, array( 'from' => self::$before[ $theme ]['version'] ) );
				}
			}
		}
	}

	/**
	 * `switch_theme`.
	 *
	 * @param string         $new_name
	 * @param \WP_Theme|null $new_theme
	 * @param \WP_Theme|null $old_theme
	 */
	public static function on_switch_theme( $new_name, $new_theme = null, $old_theme = null ): void {
		self::add(
			self::THEME_SWITCHED,
			(string) $new_name,
			array(
				'name' => (string) $new_name,
				'from' => $old_theme instanceof \WP_Theme ? (string) $old_theme->get( 'Name' ) : '',
			)
		);
	}

	/**
	 * `deleted_theme` (WordPress 5.8+). The theme is gone by then, so its folder names it.
	 *
	 * @param string $stylesheet
	 * @param bool   $deleted
	 */
	public static function on_theme_deleted( $stylesheet, $deleted = false ): void {
		if ( $deleted ) {
			self::add(
				self::THEME_DELETED,
				(string) $stylesheet,
				array(
					'name'  => (string) $stylesheet,
					'theme' => (string) $stylesheet,
				)
			);
		}
	}

	/**
	 * The label and description of one of these events, or `[]` for another type.
	 *
	 * @return array{0?: string, 1?: string}
	 */
	public static function texts( ActionLogEvent $event ): array {
		$name = trim( ( $event->data['name'] ?? $event->subject ) . ' ' . ( $event->data['version'] ?? '' ) );
		$from = (string) ( $event->data['from'] ?? '' );
		$to   = (string) ( $event->data['version'] ?? '' );
		$wide = ! empty( $event->data['network_wide'] );

		switch ( $event->type ) {
			case self::PLUGIN_INSTALLED:
				/* translators: %s: plugin name and version. */
				return array( __( 'Plugin installed', 'durabl' ), sprintf( __( 'The plugin %s was installed', 'durabl' ), $name ) );
			case self::PLUGIN_ACTIVATED:
				return array(
					__( 'Plugin activated', 'durabl' ),
					/* translators: %s: plugin name and version. */
					sprintf( $wide ? __( 'The plugin %s was activated on the whole network', 'durabl' ) : __( 'The plugin %s was activated', 'durabl' ), $name ),
				);
			case self::PLUGIN_DEACTIVATED:
				return array(
					__( 'Plugin deactivated', 'durabl' ),
					/* translators: %s: plugin name and version. */
					sprintf( $wide ? __( 'The plugin %s was deactivated on the whole network', 'durabl' ) : __( 'The plugin %s was deactivated', 'durabl' ), $name ),
				);
			case self::PLUGIN_UPDATED:
				return array( __( 'Plugin updated', 'durabl' ), self::plugin_updated_text( $event->subject, $from, $to ) );
			case self::PLUGIN_DELETED:
				/* translators: %s: plugin name and version. */
				return array( __( 'Plugin deleted', 'durabl' ), sprintf( __( 'The plugin %s was deleted', 'durabl' ), $name ) );
			case self::THEME_INSTALLED:
				/* translators: %s: theme name and version. */
				return array( __( 'Theme installed', 'durabl' ), sprintf( __( 'The theme %s was installed', 'durabl' ), $name ) );
			case self::THEME_SWITCHED:
				$description = '' !== $from
					/* translators: 1: previous theme name, 2: new theme name. */
					? sprintf( __( 'The theme was switched from %1$s to %2$s', 'durabl' ), $from, $event->subject )
					/* translators: %s: new theme name. */
					: sprintf( __( 'The theme was switched to %s', 'durabl' ), $event->subject );

				return array( __( 'Theme switched', 'durabl' ), $description );
			case self::THEME_UPDATED:
				return array( __( 'Theme updated', 'durabl' ), self::theme_updated_text( $event->subject, $from, $to ) );
			case self::THEME_DELETED:
				/* translators: %s: theme folder name. */
				return array( __( 'Theme deleted', 'durabl' ), sprintf( __( 'The theme %s was deleted', 'durabl' ), $name ) );
			case self::CORE_UPDATED:
				/* translators: %s: WordPress version. */
				return array( __( 'WordPress updated', 'durabl' ), sprintf( __( 'WordPress was updated to %s', 'durabl' ), $to ) );
		}

		return array();
	}

	private static function plugin_updated_text( string $name, string $from, string $to ): string {
		if ( '' !== $from ) {
			/* translators: 1: plugin name, 2: previous version, 3: new version. */
			return sprintf( __( 'The plugin %1$s was updated from %2$s to %3$s', 'durabl' ), $name, $from, $to );
		}

		/* translators: 1: plugin name, 2: new version. */
		return sprintf( __( 'The plugin %1$s was updated to %2$s', 'durabl' ), $name, $to );
	}

	private static function theme_updated_text( string $name, string $from, string $to ): string {
		if ( '' !== $from ) {
			/* translators: 1: theme name, 2: previous version, 3: new version. */
			return sprintf( __( 'The theme %1$s was updated from %2$s to %3$s', 'durabl' ), $name, $from, $to );
		}

		/* translators: 1: theme name, 2: new version. */
		return sprintf( __( 'The theme %1$s was updated to %2$s', 'durabl' ), $name, $to );
	}

	/**
	 * The plugin files or theme stylesheets one upgrader run covered.
	 *
	 * @param array<string, mixed> $hook_extra
	 * @return string[]
	 */
	private static function items( array $hook_extra, string $type ): array {
		$items = $hook_extra[ $type . 's' ] ?? ( isset( $hook_extra[ $type ] ) ? array( $hook_extra[ $type ] ) : array() );

		return array_values( array_filter( (array) $items, 'is_string' ) );
	}

	/**
	 * A plugin's name and version from its header, its file name when it has none.
	 *
	 * @return array{name: string, version: string}
	 */
	private static function plugin( string $file ): array {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$path = WP_PLUGIN_DIR . '/' . $file;
		$data = is_file( $path ) ? get_plugin_data( $path, false, false ) : array();

		return array(
			'name'    => '' !== ( $data['Name'] ?? '' ) ? (string) $data['Name'] : $file,
			'version' => (string) ( $data['Version'] ?? '' ),
		);
	}

	/**
	 * A theme's name and version.
	 *
	 * @return array{name: string, version: string}
	 */
	private static function theme( string $stylesheet ): array {
		$theme = wp_get_theme( $stylesheet );

		return array(
			'name'    => $theme->exists() ? (string) $theme->get( 'Name' ) : $stylesheet,
			'version' => $theme->exists() ? (string) $theme->get( 'Version' ) : '',
		);
	}

	/**
	 * Record a plugin event, named by the plugin's own name.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function add_plugin( string $type, string $file, array $data = array() ): void {
		$info = self::plugin( $file );
		self::add( $type, $info['name'], array( 'plugin' => $file ) + $info + $data );
	}

	/**
	 * Record a theme event, named by the theme's own name.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function add_theme( string $type, string $stylesheet, array $data = array() ): void {
		$info = self::theme( $stylesheet );
		self::add( $type, $info['name'], array( 'theme' => $stylesheet ) + $info + $data );
	}

	/**
	 * Record one event.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function add( string $type, string $subject, array $data ): void {
		if ( null !== self::$log ) {
			( self::$log )()->add( ActionLogsService::CATEGORY_UPDATES, $type, $subject, $data );
		}
	}
}
