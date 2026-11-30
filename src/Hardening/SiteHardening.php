<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * The request-path half of Site Hardening: the hooks behind each switch that is
 * enforced by WordPress filters rather than by files.
 *
 * Hooks are registered only for the switches that are on, so a switch turned off takes
 * effect on the next request and an installation with none on registers nothing.
 */
final class SiteHardening {

	/** Capabilities core withholds under `DISALLOW_FILE_EDIT`. */
	private const FILE_EDITOR_CAPS = array( 'edit_themes', 'edit_plugins', 'edit_files' );

	/** After every other provider of XML-RPC methods, so none survives. */
	private const XMLRPC_PRIORITY = PHP_INT_MAX;

	public static function register_hooks(): void {
		$settings = HardeningSettings::all();

		if ( $settings[ HardeningSettings::HIDE_WP_VERSION ] ) {
			remove_action( 'wp_head', 'wp_generator' );
			add_filter( 'the_generator', '__return_empty_string' );

			// Core's own admin script concatenation is left alone: only signed-in users see it.
			if ( ! is_admin() ) {
				add_filter( 'script_loader_src', array( self::class, 'mask_version_query' ) );
				add_filter( 'style_loader_src', array( self::class, 'mask_version_query' ) );
				// WordPress 6.5+: module tags, import map entries and modulepreload links.
				add_filter( 'script_module_loader_src', array( self::class, 'mask_version_query' ) );
			}
		}

		if ( $settings[ HardeningSettings::DISABLE_FILE_EDITOR ] ) {
			add_filter( 'map_meta_cap', array( self::class, 'deny_file_editor' ), 10, 2 );
		}

		if ( $settings[ HardeningSettings::DISABLE_XMLRPC ] ) {
			add_filter( 'xmlrpc_methods', '__return_empty_array', self::XMLRPC_PRIORITY );
			add_filter( 'wp_headers', array( self::class, 'drop_pingback_header' ) );
			remove_action( 'wp_head', 'rsd_link' );
			remove_action( 'wp_head', 'wlwmanifest_link' );
		}

		if ( $settings[ HardeningSettings::DISABLE_FEEDS ] ) {
			remove_action( 'wp_head', 'feed_links', 2 );
			remove_action( 'wp_head', 'feed_links_extra', 3 );

			if ( ! is_admin() ) {
				add_filter( 'request', array( self::class, 'refuse_feed' ) );
			}
		}

		if ( $settings[ HardeningSettings::REMOVE_README ] ) {
			add_action( '_core_updated_successfully', array( ReadmeFile::class, 'remove_again' ) );
			add_action( 'upgrader_process_complete', array( ReadmeFile::class, 'remove_after_upgrade' ), 10, 2 );
		}
	}

	/**
	 * `script_loader_src`, `style_loader_src` and `script_module_loader_src`: replace a
	 * `ver` equal to the WordPress release with a keyed hash of it, which still changes
	 * on every core update.
	 *
	 * @param mixed $src
	 * @return mixed
	 */
	public static function mask_version_query( $src ) {
		if ( ! is_string( $src ) || false === strpos( $src, 'ver=' ) ) {
			return $src;
		}

		$query = (string) wp_parse_url( $src, PHP_URL_QUERY );
		parse_str( $query, $args );
		$version = (string) get_bloginfo( 'version' );

		if ( ! isset( $args['ver'] ) || $version !== $args['ver'] ) {
			return $src;
		}

		return add_query_arg( 'ver', substr( wp_hash( $version ), 0, 12 ), $src );
	}

	/**
	 * `map_meta_cap`: what core does under `DISALLOW_FILE_EDIT`, without defining the
	 * constant, so turning the switch off restores the editors.
	 *
	 * @param string[] $caps
	 * @param string   $cap
	 * @return string[]
	 */
	public static function deny_file_editor( $caps, $cap = '' ) {
		if ( in_array( $cap, self::FILE_EDITOR_CAPS, true ) ) {
			$caps   = (array) $caps;
			$caps[] = 'do_not_allow';
		}

		return $caps;
	}

	/**
	 * `wp_headers`: the `X-Pingback` header advertises an endpoint that no longer answers.
	 *
	 * @param mixed $headers
	 * @return mixed
	 */
	public static function drop_pingback_header( $headers ) {
		if ( is_array( $headers ) ) {
			unset( $headers['X-Pingback'] );
		}

		return $headers;
	}

	/**
	 * `request`: turn a feed request into an ordinary 404 before `WP::send_headers()`
	 * runs, so core answers it as an HTML page — no feed `Content-Type`, `Last-Modified`,
	 * `ETag` or 304 — and the template loader never reaches `do_feed()`.
	 *
	 * The query is replaced as a whole, the way core queries a URL no rule matched. A REST
	 * request is left alone: its route is a query var too.
	 *
	 * @param mixed $query_vars
	 * @return mixed
	 */
	public static function refuse_feed( $query_vars ) {
		if ( ! is_array( $query_vars ) || ! isset( $query_vars['feed'] ) || '' === $query_vars['feed'] ) {
			return $query_vars;
		}

		if ( ! empty( $query_vars['rest_route'] ) ) {
			return $query_vars;
		}

		return array( 'error' => '404' );
	}
}
