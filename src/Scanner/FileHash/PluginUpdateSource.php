<?php

namespace Durabl\Plugin\Scanner\FileHash;

defined( 'ABSPATH' ) || exit;

/**
 * Tells whether an installed plugin is updated from somewhere other than wordpress.org,
 * in which case wordpress.org's checksums for its folder name describe another package.
 *
 * Two signals, either one enough:
 * - its `Update URI` header names a host other than w.org/wordpress.org (the check core
 *   makes since 5.8 before asking wordpress.org; `Update URI: false` included);
 * - its entry in the `update_plugins` site transient, which premium updaters (EDD Software
 *   Licensing, Freemius, WooCommerce.com, …) fill in, was not written by wordpress.org.
 *   wordpress.org's entries carry an `id` of `w.org/plugins/…`, and that `id` decides even
 *   when the package comes from a mirror (AspireUpdate, FAIR): the plugin is still the
 *   wordpress.org one. Without that `id`, a package from another host or no package at all
 *   (a vendor's entry for an expired licence) is another source's entry.
 *
 * A plugin with neither signal is treated as a wordpress.org plugin, as before. Updaters
 * that add their entry only on wp-admin requests are not seen from a cron or loopback step.
 * Both signals are written by the site, so neither proves the plugin is not wordpress.org's:
 * {@see PluginOrigin} weighs them against the files on disk.
 */
class PluginUpdateSource {

	private const WPORG_UPDATE_HOSTS = array( 'w.org', 'wordpress.org' );

	private const WPORG_PACKAGE_HOST = 'downloads.wordpress.org';

	/** @var array<string, mixed>|null Plugin file => update entry, read once per instance. */
	private $offers = null;

	/** @var array<string, bool> Folder => answer. */
	private $folders = array();

	/** Whether an `Update URI` header value names a host other than wordpress.org. */
	public static function update_uri_elsewhere( string $update_uri ): bool {
		if ( '' === $update_uri ) {
			return false;
		}
		// Cleaned as core cleans it, which gives a bare `w.org/plugin/x` its scheme.
		return ! in_array( wp_parse_url( esc_url_raw( $update_uri ), PHP_URL_HOST ), self::WPORG_UPDATE_HOSTS, true );
	}

	/**
	 * Whether this plugin is updated from somewhere other than wordpress.org.
	 *
	 * @param string               $plugin_file Plugin file relative to the plugins directory.
	 * @param array<string, mixed> $headers     Its headers, as from get_plugins().
	 */
	public function hosted_elsewhere( string $plugin_file, array $headers ): bool {
		if ( self::update_uri_elsewhere( (string) ( $headers['UpdateURI'] ?? '' ) ) ) {
			return true;
		}
		$offers = $this->offers();
		return isset( $offers[ $plugin_file ] ) && self::offer_elsewhere( $offers[ $plugin_file ] );
	}

	/** Whether any plugin installed in this folder is updated from somewhere else. */
	public function folder_hosted_elsewhere( string $folder ): bool {
		if ( isset( $this->folders[ $folder ] ) ) {
			return $this->folders[ $folder ];
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$this->folders[ $folder ] = false;
		foreach ( get_plugins() as $plugin_file => $headers ) {
			if ( 0 === strpos( (string) $plugin_file, $folder . '/' ) && is_array( $headers ) && $this->hosted_elsewhere( (string) $plugin_file, $headers ) ) {
				$this->folders[ $folder ] = true;
				break;
			}
		}
		return $this->folders[ $folder ];
	}

	/**
	 * The `update_plugins` entries, pending updates and up-to-date ones alike.
	 *
	 * @return array<string, mixed>
	 */
	private function offers(): array {
		if ( null !== $this->offers ) {
			return $this->offers;
		}
		$this->offers = array();
		$transient    = get_site_transient( 'update_plugins' );
		if ( ! is_object( $transient ) ) {
			return $this->offers;
		}
		// A pending update wins over the "up to date" entry of the same plugin.
		foreach ( array( 'no_update', 'response' ) as $list ) {
			if ( isset( $transient->$list ) && is_array( $transient->$list ) ) {
				$this->offers = array_merge( $this->offers, $transient->$list );
			}
		}
		return $this->offers;
	}

	/**
	 * Whether an update entry was written by a source other than wordpress.org.
	 *
	 * @param mixed $offer
	 */
	private static function offer_elsewhere( $offer ): bool {
		if ( ! is_object( $offer ) && ! is_array( $offer ) ) {
			return false;
		}
		$offer = (array) $offer;
		$id    = isset( $offer['id'] ) && is_string( $offer['id'] ) ? $offer['id'] : '';
		if ( 0 === strpos( $id, 'w.org/' ) ) {
			return false;
		}
		$package = isset( $offer['package'] ) && is_string( $offer['package'] ) ? trim( $offer['package'] ) : '';
		return '' === $package || self::WPORG_PACKAGE_HOST !== strtolower( (string) wp_parse_url( $package, PHP_URL_HOST ) );
	}
}
