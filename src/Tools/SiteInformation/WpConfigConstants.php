<?php

namespace Durabl\Plugin\Tools\SiteInformation;

use Durabl\Plugin\Access\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * The wp-config.php constants Tools → Site Information shows, in the screen's groups.
 *
 * Only the constants listed here are read, so no credential can reach the report: never
 * the database login, the keys and salts or the proxy's login.
 *
 * A constant is `not_set`, `default` (the value WordPress uses when wp-config.php leaves
 * it out) or `set`. Which file defined a constant cannot be told at runtime, so one written
 * into wp-config.php with WordPress's own value reads as `default`.
 */
class WpConfigConstants {

	private const GROUPS = array(
		'debugging' => array( 'WP_DEBUG', 'WP_DEBUG_LOG', 'WP_DEBUG_DISPLAY', 'SCRIPT_DEBUG', 'SAVEQUERIES', 'WP_DISABLE_FATAL_ERROR_HANDLER' ),
		'paths'     => array( 'WP_SITEURL', 'WP_HOME', 'ABSPATH', 'WP_CONTENT_DIR', 'WP_CONTENT_URL', 'WP_PLUGIN_DIR', 'WP_LANG_DIR', 'UPLOADS', 'TEMPLATEPATH', 'STYLESHEETPATH' ),
		'database'  => array( 'DB_CHARSET', 'DB_COLLATE', 'CUSTOM_USER_TABLE', 'CUSTOM_USER_META_TABLE', 'WP_ALLOW_REPAIR', 'DO_NOT_UPGRADE_GLOBAL_TABLES' ),
		'memory'    => array( 'WP_MEMORY_LIMIT', 'WP_MAX_MEMORY_LIMIT', 'WP_CACHE', 'CONCATENATE_SCRIPTS' ),
		'updates'   => array( 'WP_AUTO_UPDATE_CORE', 'AUTOMATIC_UPDATER_DISABLED', 'DISALLOW_FILE_EDIT', 'DISALLOW_FILE_MODS', 'FS_CHMOD_DIR', 'FS_CHMOD_FILE', 'IMAGE_EDIT_OVERWRITE' ),
		'security'  => array( 'FORCE_SSL_ADMIN', 'WP_HTTP_BLOCK_EXTERNAL', 'WP_ACCESSIBLE_HOSTS', 'WP_PROXY_HOST', 'WP_PROXY_PORT' ),
		'cron'      => array( 'DISABLE_WP_CRON', 'ALTERNATE_WP_CRON', 'WP_CRON_LOCK_TIMEOUT' ),
		'content'   => array( 'AUTOSAVE_INTERVAL', 'WP_POST_REVISIONS', 'EMPTY_TRASH_DAYS', 'WPLANG' ),
		'cookies'   => array( 'COOKIE_DOMAIN', 'COOKIEPATH', 'SITECOOKIEPATH', 'ADMIN_COOKIE_PATH', 'PLUGINS_COOKIE_PATH' ),
		'multisite' => array( 'MULTISITE', 'WP_ALLOW_MULTISITE', 'SUNRISE', 'SUBDOMAIN_INSTALL', 'VHOST', 'DOMAIN_CURRENT_SITE', 'PATH_CURRENT_SITE', 'BLOG_ID_CURRENT_SITE', 'NOBLOGREDIRECT' ),
	);

	/**
	 * The constants of this site.
	 *
	 * @return array{set_count: int, groups: array<int, array{group: string, constants: array<int, array{name: string, state: string, value: mixed}>}>}
	 */
	public static function collect(): array {
		$defined = array();
		foreach ( self::GROUPS as $names ) {
			foreach ( $names as $name ) {
				if ( defined( $name ) ) {
					$defined[ $name ] = constant( $name );
				}
			}
		}

		return self::report( $defined, self::defaults() );
	}

	/**
	 * The report of the given values against the given defaults.
	 *
	 * @param array<string, mixed>             $defined  The defined constants and their values.
	 * @param array<string, array<int, mixed>> $defaults The values WordPress uses for each constant.
	 * @return array{set_count: int, groups: array<int, array{group: string, constants: array<int, array{name: string, state: string, value: mixed}>}>}
	 */
	public static function report( array $defined, array $defaults ): array {
		$set    = 0;
		$groups = array();
		foreach ( self::GROUPS as $group => $names ) {
			$constants = array();
			foreach ( $names as $name ) {
				$state = 'not_set';
				$value = null;
				if ( array_key_exists( $name, $defined ) ) {
					$value = is_scalar( $defined[ $name ] ) ? $defined[ $name ] : null;
					$state = in_array( $value, $defaults[ $name ] ?? array(), true ) ? 'default' : 'set';
				}
				if ( 'set' === $state ) {
					++$set;
				}
				$constants[] = array(
					'name'  => $name,
					'state' => $state,
					'value' => $value,
				);
			}
			$groups[] = array(
				'group'     => $group,
				'constants' => $constants,
			);
		}

		return array(
			'set_count' => $set,
			'groups'    => $groups,
		);
	}

	/**
	 * What WordPress uses when wp-config.php leaves a constant out. Some depend on the
	 * server or on the kind of install, so a constant can have more than one.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	private static function defaults(): array {
		$memory   = (string) ini_get( 'memory_limit' );
		$home     = self::path( (string) get_option( 'home' ) . '/' );
		$site     = self::path( (string) get_option( 'siteurl' ) . '/' );
		$network  = Scope::network_installation() ? get_network() : null;
		$net_path = null !== $network ? (string) $network->path : $site;

		return array(
			'WP_DEBUG'                       => array( false ),
			'WP_DEBUG_LOG'                   => array( false ),
			'WP_DEBUG_DISPLAY'               => array( true ),
			'SCRIPT_DEBUG'                   => array( false ),
			'SAVEQUERIES'                    => array( false ),
			'WP_DISABLE_FATAL_ERROR_HANDLER' => array( false ),
			'WP_CONTENT_DIR'                 => array( ABSPATH . 'wp-content' ),
			'WP_CONTENT_URL'                 => array( (string) get_option( 'siteurl' ) . '/wp-content' ),
			'WP_PLUGIN_DIR'                  => array( WP_CONTENT_DIR . '/plugins' ),
			'WP_LANG_DIR'                    => array( WP_CONTENT_DIR . '/languages', ABSPATH . WPINC . '/languages' ),
			'TEMPLATEPATH'                   => array( get_template_directory() ),
			'STYLESHEETPATH'                 => array( get_stylesheet_directory() ),
			'DB_COLLATE'                     => array( '' ),
			'WP_ALLOW_REPAIR'                => array( false ),
			'DO_NOT_UPGRADE_GLOBAL_TABLES'   => array( false ),
			'WP_MEMORY_LIMIT'                => array( '40M', '64M', $memory ),
			'WP_MAX_MEMORY_LIMIT'            => array( '256M', $memory ),
			'WP_CACHE'                       => array( false ),
			'CONCATENATE_SCRIPTS'            => array( true ),
			'DISALLOW_FILE_EDIT'             => array( false ),
			'DISALLOW_FILE_MODS'             => array( false ),
			'FS_CHMOD_DIR'                   => array( self::mode( ABSPATH, 0755 ) ),
			'FS_CHMOD_FILE'                  => array( self::mode( ABSPATH . 'index.php', 0644 ) ),
			'IMAGE_EDIT_OVERWRITE'           => array( false ),
			'FORCE_SSL_ADMIN'                => array( false ),
			'WP_HTTP_BLOCK_EXTERNAL'         => array( false ),
			'DISABLE_WP_CRON'                => array( false ),
			'ALTERNATE_WP_CRON'              => array( false ),
			'WP_CRON_LOCK_TIMEOUT'           => array( 60 ),
			'AUTOSAVE_INTERVAL'              => array( 60 ),
			'WP_POST_REVISIONS'              => array( true ),
			'EMPTY_TRASH_DAYS'               => array( 30 ),
			// Core defines it empty on a single site (default-constants.php), and
			// from the network's domain on a subdomain network.
			'COOKIE_DOMAIN'                  => array( false, '', null !== $network ? '.' . $network->cookie_domain : false ),
			'COOKIEPATH'                     => array( $home, $net_path ),
			'SITECOOKIEPATH'                 => array( $site, $net_path ),
			'ADMIN_COOKIE_PATH'              => array( $site . 'wp-admin', $net_path . 'wp-admin', $net_path ),
			'PLUGINS_COOKIE_PATH'            => array( self::path( plugins_url() ) ),
			// Defined false by wp-settings.php when wp-config.php leaves it out.
			'MULTISITE'                      => array( false ),
		);
	}

	/**
	 * A URL's path, the way WordPress turns its addresses into cookie paths.
	 */
	private static function path( string $url ): string {
		return (string) preg_replace( '|https?://[^/]+|i', '', $url );
	}

	/**
	 * The mode WordPress gives new folders or files when FS_CHMOD_* is left out: the
	 * existing one's mode with at least `$minimum`.
	 */
	private static function mode( string $path, int $minimum ): ?int {
		$mode = file_exists( $path ) ? fileperms( $path ) : false;

		return false !== $mode ? ( $mode & 0777 ) | $minimum : null;
	}
}
