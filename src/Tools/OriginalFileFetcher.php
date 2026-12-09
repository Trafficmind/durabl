<?php

namespace Durabl\Plugin\Tools;

use Durabl\Plugin\Client\PluginBuild;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches original (released) file content from WordPress.org SVN.
 *
 * Cached in **site** transients: a released file's content at a version is the same
 * answer for every blog, exactly as {@see \Durabl\Plugin\Scanner\FileHash\ChecksumsFetcher}'s
 * checksums are, and the only consumer is the network-scoped scanner. Core stores site
 * transients in the same `wp_options` rows on single-site, so nothing changes there.
 *
 * Successful responses are cached for 1 hour; 404 responses for 10 minutes
 * (released file content never changes, but short error TTL allows quick
 * retry on stale data).  Network errors are not cached — the next request
 * retries immediately.
 *
 * Inputs (slug, version, path) are validated before URL construction to
 * prevent SSRF via data stored in the issues table.
 */
class OriginalFileFetcher {

	const CACHE_TTL       = HOUR_IN_SECONDS;
	const ERROR_TTL       = 10 * MINUTE_IN_SECONDS;
	const REQUEST_TIMEOUT = 10;

	/** Maximum cached content size (512 KB). Larger files are fetched but not stored. */
	const MAX_CACHE_SIZE = 524288;

	/**
	 * Fetches a WordPress core file from the official SVN.
	 *
	 * @param string $version  WordPress version string, e.g. "6.7.2".
	 * @param string $rel_path Path relative to ABSPATH, e.g. "wp-admin/admin.php".
	 * @return string|null     File content, or null on failure.
	 */
	public function core( string $version, string $rel_path ): ?string {
		if ( ! $this->is_valid_version( $version ) || ! $this->is_valid_path( $rel_path ) ) {
			return null;
		}
		$url = 'https://core.svn.wordpress.org/tags/' . rawurlencode( $version ) . '/' . $this->encode_path( $rel_path );
		return $this->fetch( 'core', $version, $rel_path, $url );
	}

	/**
	 * Fetches a plugin file from the WordPress.org plugin SVN.
	 *
	 * @param string $slug     Plugin slug, e.g. "akismet".
	 * @param string $version  Plugin version, e.g. "5.3.1".
	 * @param string $rel_path Path relative to plugin root, e.g. "akismet.php".
	 * @return string|null     File content, or null on failure.
	 */
	public function plugin( string $slug, string $version, string $rel_path ): ?string {
		if ( ! $this->is_valid_slug( $slug ) || ! $this->is_valid_version( $version ) || ! $this->is_valid_path( $rel_path ) ) {
			return null;
		}
		$url = 'https://plugins.svn.wordpress.org/' . rawurlencode( $slug ) . '/tags/' . rawurlencode( $version ) . '/' . $this->encode_path( $rel_path );
		return $this->fetch( 'plugin_' . $slug, $version, $rel_path, $url );
	}

	/**
	 * Fetches a theme file from the WordPress.org theme SVN.
	 *
	 * @param string $slug     Theme slug, e.g. "twentytwentyfour".
	 * @param string $version  Theme version, e.g. "2.0".
	 * @param string $rel_path Path relative to theme root, e.g. "style.css".
	 * @return string|null     File content, or null on failure.
	 */
	public function theme( string $slug, string $version, string $rel_path ): ?string {
		if ( ! $this->is_valid_slug( $slug ) || ! $this->is_valid_version( $version ) || ! $this->is_valid_path( $rel_path ) ) {
			return null;
		}
		// Theme SVN uses {slug}/{version}/ without a "tags/" directory.
		$url = 'https://themes.svn.wordpress.org/' . rawurlencode( $slug ) . '/' . rawurlencode( $version ) . '/' . $this->encode_path( $rel_path );
		return $this->fetch( 'theme_' . $slug, $version, $rel_path, $url );
	}

	/**
	 * Fetches content from $url with transient caching.
	 *
	 * Only 200 responses with content are cached.  404 responses are cached as
	 * null so we stop retrying definitively absent files.  Other errors (5xx,
	 * WP_Error) are not cached — the next request will retry.
	 *
	 * @return string|null
	 */
	private function fetch( string $component, string $version, string $rel_path, string $url ): ?string {
		$key    = DURABL_PREFIX . 'origfile_' . substr( md5( $component . '_' . $version . '_' . $rel_path ), 0, 16 );
		$cached = get_site_transient( $key );

		if ( false !== $cached ) {
			return array_key_exists( 'content', $cached ) ? $cached['content'] : null;
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => self::REQUEST_TIMEOUT,
				// The plugin's own, never the site's address.
				'user-agent' => PluginBuild::user_agent(),
			)
		);

		if ( is_wp_error( $response ) ) {
			Logger::log_warning(
				'Original file fetch failed: network error.',
				array(
					'api_url' => $url,
					'error'   => $response->get_error_message(),
				)
			);
			return null;
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( 404 === $code ) {
			set_site_transient( $key, array( 'content' => null ), self::ERROR_TTL );
			return null;
		}

		if ( 200 !== $code ) {
			Logger::log_warning(
				'Original file fetch failed: unexpected HTTP status.',
				array(
					'api_url' => $url,
					'status'  => $code,
				)
			);
			return null;
		}

		$content = wp_remote_retrieve_body( $response );

		if ( strlen( $content ) <= self::MAX_CACHE_SIZE ) {
			set_site_transient( $key, array( 'content' => $content ), self::CACHE_TTL );
		}

		return $content;
	}

	/** Validates a WP.org slug (lowercase alphanumeric + hyphens). */
	private function is_valid_slug( string $slug ): bool {
		return '' !== $slug && 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug );
	}

	/** Validates a version string (digits, dots, hyphens, alphanumeric pre-release). */
	private function is_valid_version( string $version ): bool {
		return '' !== $version && 1 === preg_match( '/^[0-9]+(?:[.\-][0-9a-z]+)*$/', $version );
	}

	/**
	 * Validates a relative file path.
	 * Rejects empty paths, leading slashes, traversal segments, and query/fragment characters.
	 */
	private function is_valid_path( string $path ): bool {
		if ( '' === $path || '/' === $path[0] ) {
			return false;
		}
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '..' === $segment || '' === $segment || Str::contains( $segment, '?' ) || Str::contains( $segment, '#' ) ) {
				return false;
			}
		}
		return true;
	}

	/** URL-encodes each path segment individually, preserving the slash separators. */
	private function encode_path( string $path ): string {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}
}
