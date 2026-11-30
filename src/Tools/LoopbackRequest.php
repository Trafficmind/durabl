<?php

namespace Durabl\Plugin\Tools;

use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * A request this site makes to itself to find out how its web server treats a file or
 * a route, and the URL a directory on disk is served at for such a request.
 *
 * Used where the server's real answer matters rather than WordPress's view of it
 * ({@see \Durabl\Plugin\Hardening\FolderProtectionProbe}, the CSP learning collector's
 * self-check in {@see \Durabl\Plugin\Service\CspLearningService::collector_check()}).
 */
final class LoopbackRequest {

	/**
	 * The status of a GET for $url, redirects not followed; 0 for a transport error or
	 * for an answer an intermediary marked as its own challenge (Cloudflare's
	 * `cf-mitigated`), since neither comes from the origin.
	 */
	public static function status( string $url, int $timeout_seconds ): int {
		$response = self::request( $url, $timeout_seconds );

		return null === $response ? 0 : (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * {@see self::status()} together with the body, '' whenever the status is 0.
	 *
	 * @return array{status: int, body: string}
	 */
	public static function fetch( string $url, int $timeout_seconds ): array {
		return self::answer( self::request( $url, $timeout_seconds ) );
	}

	/**
	 * The status and body of a POST of the JSON text `$json` to $url, with the same rules
	 * as {@see self::fetch()}: redirects not followed, status 0 and no body for a
	 * transport error or an intermediary's challenge.
	 *
	 * @return array{status: int, body: string}
	 */
	public static function post_json( string $url, string $json, int $timeout_seconds ): array {
		return self::answer( self::request( $url, $timeout_seconds, $json ) );
	}

	/**
	 * The status and body of a response, or status 0 and no body when there is none.
	 *
	 * @param array<string, mixed>|null $response
	 * @return array{status: int, body: string}
	 */
	private static function answer( ?array $response ): array {
		if ( null === $response ) {
			return array(
				'status' => 0,
				'body'   => '',
			);
		}

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
		);
	}

	/**
	 * The response from the origin, or null when there is none: a GET, or a POST of
	 * `$json` as `application/json` when it is given.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function request( string $url, int $timeout_seconds, ?string $json = null ): ?array {
		$args = array(
			'timeout'     => $timeout_seconds,
			'redirection' => 0,
			/** This filter is documented in wp-includes/class-wp-http-streams.php */
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $url ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
		);

		if ( null === $json ) {
			$response = wp_remote_get( $url, $args );
		} else {
			$args['headers'] = array( 'Content-Type' => 'application/json' );
			$args['body']    = $json;
			$response        = wp_remote_post( $url, $args );
		}

		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return null;
		}

		// A string, or an array when the header repeats.
		$mitigated = wp_remote_retrieve_header( $response, 'cf-mitigated' );

		return '' !== $mitigated && array() !== $mitigated ? null : $response;
	}

	/**
	 * URL of directory $dir, with a trailing slash: its position under $abspath on the
	 * current blog's origin, or $fallback when it lies outside $abspath.
	 *
	 * Built from the filesystem, not from `content_url()`: on a subdirectory network a
	 * subsite's content URL carries the blog's path (`/blog2/wp-content/…`), which the
	 * server rewrites before it matches a rule. The directory's position under
	 * `ABSPATH`, appended to the path of the network's root URL, is the path the server
	 * actually matches. The scheme, host and port are the current blog's own
	 * (`site_url()`), so a subsite mapped to a domain of its own is probed on that domain.
	 */
	public static function dir_url( string $dir, string $abspath, string $fallback ): string {
		$dir     = trailingslashit( wp_normalize_path( $dir ) );
		$abspath = trailingslashit( wp_normalize_path( $abspath ) );

		return Str::starts_with( $dir, $abspath )
			? trailingslashit( self::on_blog_origin( network_site_url( '/' ) ) ) . substr( $dir, strlen( $abspath ) )
			: trailingslashit( $fallback );
	}

	/**
	 * $url with its scheme, host and port replaced by the current blog's, path kept.
	 * Left as it is when the blog's URL has no host to take.
	 */
	private static function on_blog_origin( string $url ): string {
		$blog = wp_parse_url( site_url( '/' ) );
		if ( ! is_array( $blog ) || empty( $blog['host'] ) ) {
			return $url;
		}

		$path = wp_parse_url( $url, PHP_URL_PATH );

		return ( $blog['scheme'] ?? 'http' ) . '://' . $blog['host']
			. ( isset( $blog['port'] ) ? ':' . $blog['port'] : '' )
			. ( is_string( $path ) ? $path : '/' );
	}
}
