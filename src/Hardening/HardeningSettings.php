<?php

namespace Durabl\Plugin\Hardening;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * The switches on Settings → Site hardening: one network-scoped option holding
 * a boolean per switch, every switch off by default.
 *
 * One answer for the installation, because every switch acts on something the blogs
 * share: one code base, one `wp-includes`, one uploads tree, one set of capabilities.
 */
final class HardeningSettings {

	public const HIDE_WP_VERSION        = 'hide_wp_version';
	public const DISABLE_FILE_EDITOR    = 'disable_file_editor';
	public const PROTECT_SYSTEM_FOLDERS = 'protect_system_folders';
	public const DISABLE_XMLRPC         = 'disable_xmlrpc';
	public const DISABLE_FEEDS          = 'disable_feeds';
	public const REMOVE_README          = 'remove_readme';

	public const SWITCHES = array(
		self::HIDE_WP_VERSION,
		self::DISABLE_FILE_EDITOR,
		self::PROTECT_SYSTEM_FOLDERS,
		self::DISABLE_XMLRPC,
		self::DISABLE_FEEDS,
		self::REMOVE_README,
	);

	/**
	 * The switches the setup checklist turns on. XML-RPC and feeds are left to the
	 * operator: connected apps and feed readers depend on them.
	 */
	public const RECOMMENDED = array(
		self::HIDE_WP_VERSION,
		self::DISABLE_FILE_EDITOR,
		self::PROTECT_SYSTEM_FOLDERS,
		self::REMOVE_README,
	);

	/**
	 * Read on every request by {@see SiteHardening::register_hooks()}: autoloaded on
	 * single-site, primed on multisite.
	 */
	public const OPTION = DURABL_PREFIX . 'site_hardening';

	/**
	 * Every switch with its stored state; a missing or malformed entry reads as off.
	 * A stored key that is not a switch is ignored, and the next save drops it.
	 *
	 * @return array<string, bool>
	 */
	public static function all(): array {
		$stored = NetworkOptions::get( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$settings = array();
		foreach ( self::SWITCHES as $name ) {
			$settings[ $name ] = ! empty( $stored[ $name ] );
		}

		return $settings;
	}

	/**
	 * Whether this server can turn the switch on: folder protection needs a server that
	 * reads `.htaccess` ({@see FolderProtection::supported()}), and a save refuses it elsewhere.
	 */
	public static function supported( string $name ): bool {
		return self::PROTECT_SYSTEM_FOLDERS !== $name || FolderProtection::supported();
	}

	/**
	 * The recommended switches still off that this server can turn on.
	 *
	 * @return string[]
	 */
	public static function recommended_off(): array {
		$settings = self::all();
		$off      = array();
		foreach ( self::RECOMMENDED as $name ) {
			if ( ! $settings[ $name ] && self::supported( $name ) ) {
				$off[] = $name;
			}
		}

		return $off;
	}

	public static function enabled( string $name ): bool {
		$settings = self::all();

		return ! empty( $settings[ $name ] );
	}

	/**
	 * Store one switch, leaving the others as they are. The option is re-read from the
	 * database first, so the other switches are written back as stored now, never as
	 * this request read them earlier.
	 */
	public static function set( string $name, bool $enabled ): bool {
		if ( ! in_array( $name, self::SWITCHES, true ) ) {
			return false;
		}

		NetworkOptions::flush_cache( self::OPTION );
		$settings          = self::all();
		$settings[ $name ] = $enabled;

		return NetworkOptions::put( self::OPTION, $settings, true );
	}

	/**
	 * Seed the row autoloaded, so single-site does not pay a SELECT per request for an
	 * option that was never saved. Never overwrites a stored value.
	 */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION, array_fill_keys( self::SWITCHES, false ), true );
	}
}
