<?php

namespace Durabl\Plugin\Tools;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\OriginAuthKeys;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Service\DomainSettingsService;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies the TM-Origin-Auth header the Trafficmind edge signs every proxied
 * request with. Format and verdicts: contract/origin-auth/README.md.
 */
final class OriginAuth {

	public const SERVER_KEY = 'HTTP_TM_ORIGIN_AUTH';

	/** Filter: more hosts of this zone the site answers on (a domain per language, an alias). */
	public const HOSTS_FILTER = DURABL_PREFIX . 'origin_auth_hosts';

	public const VALID           = 'valid';
	public const MISSING         = 'missing';
	public const MALFORMED       = 'malformed';
	public const UNKNOWN_KID     = 'unknown_kid';
	public const BAD_SIGNATURE   = 'bad_signature';
	public const HOST_MISMATCH   = 'host_mismatch';
	public const METHOD_MISMATCH = 'method_mismatch';
	public const LENGTH_MISMATCH = 'length_mismatch';
	public const FUTURE          = 'future';
	public const EXPIRED         = 'expired';

	public const FUTURE_WINDOW = 300;

	// How long a captured header can be replayed. Long only for a body of known
	// length, which a slow upload needs and a replay must match; a request with no
	// body (l=0) reaches PHP at once, and l=- binds no body at all.
	public const PAST_WINDOW         = 3600;
	public const PAST_WINDOW_NO_BODY = 300;

	private const MAX_LENGTH = 512;

	private const PATTERN = '/^v=1;kid=([A-Za-z0-9_-]{1,16});t=(0|[1-9][0-9]{0,11});h=([a-z0-9.-]{1,253});m=([A-Z]{1,16});l=([0-9]{1,15}|-);r=([A-Za-z0-9-]{1,64});sig=([A-Za-z0-9_-]{43})$/D';

	/**
	 * Verdict for one request; the first failing check wins.
	 *
	 * @param string|null           $header         Raw header value.
	 * @param array<string, string> $keys           kid => raw 32-byte key.
	 * @param string[]              $site_hosts     Hosts the request may be signed for.
	 * @param string                $method         Request method.
	 * @param string                $content_length CONTENT_LENGTH as PHP sees it; '' when absent.
	 */
	public static function verify( ?string $header, array $keys, array $site_hosts, string $method, string $content_length, int $now ): string {
		if ( null === $header || '' === $header ) {
			return self::MISSING;
		}

		if ( strlen( $header ) > self::MAX_LENGTH || 1 !== preg_match( self::PATTERN, $header, $m ) ) {
			return self::MALFORMED;
		}

		[ , $kid, $t, $h, $signed_method, $length, $request_id, $sig ] = $m;

		if ( ! isset( $keys[ $kid ] ) ) {
			return self::UNKNOWN_KID;
		}

		$expected = self::base64url( hash_hmac( 'sha256', self::canonical( $kid, $t, $h, $signed_method, $length, $request_id ), $keys[ $kid ], true ) );
		if ( ! hash_equals( $expected, $sig ) ) {
			return self::BAD_SIGNATURE;
		}

		if ( ! in_array( $h, array_map( array( self::class, 'normalize_host' ), $site_hosts ), true ) ) {
			return self::HOST_MISMATCH;
		}

		if ( $method !== $signed_method ) {
			return self::METHOD_MISMATCH;
		}

		if ( '-' !== $length && ( '' === $content_length ? '0' : $content_length ) !== $length ) {
			return self::LENGTH_MISMATCH;
		}

		if ( (int) $t > $now + self::FUTURE_WINDOW ) {
			return self::FUTURE;
		}

		$past_window = ( '0' === $length || '-' === $length ) ? self::PAST_WINDOW_NO_BODY : self::PAST_WINDOW;
		if ( (int) $t < $now - $past_window ) {
			return self::EXPIRED;
		}

		return self::VALID;
	}

	/**
	 * Verdict for the request being served, checked against the hosts this site
	 * serves. Never the Host the request carries: a client picks that, and could
	 * replay a header signed for any other host of the zone.
	 */
	public static function verify_current_request(): string {
		$header = isset( $_SERVER[ self::SERVER_KEY ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ self::SERVER_KEY ] ) ) : null;
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$length = isset( $_SERVER['CONTENT_LENGTH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['CONTENT_LENGTH'] ) ) : '';

		$verdict = self::verify( $header, OriginAuthKeys::keys(), self::site_hosts(), $method, $length, time() );

		// The REST API takes its method from ?_method= or X-HTTP-Method-Override,
		// whatever the request's own method is. wp-admin sends PUT/PATCH/DELETE as a
		// POST with the header, so a signed POST may carry any; a signed GET only one
		// that keeps it a read, or a captured GET header would replay as a DELETE.
		if ( 'POST' !== $method && self::VALID === $verdict && ! self::override_keeps_read() ) {
			return self::METHOD_MISMATCH;
		}

		return $verdict;
	}

	/** Whether every method override present is GET or HEAD, as the REST API reads it (case-insensitive). */
	private static function override_keeps_read(): bool {
		$overrides = array(
			isset( $_GET['_method'] ) ? sanitize_text_field( wp_unslash( $_GET['_method'] ) ) : null, // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- compared, never stored.
			isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) : null,
		);

		foreach ( $overrides as $override ) {
			if ( null !== $override && ! ( is_string( $override ) && in_array( strtoupper( $override ), array( 'GET', 'HEAD' ), true ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The hosts a request to this site may be signed for: the host connected in
	 * Connect your domain (what the edge proxies), then the blog's home and site
	 * hosts — each with its www / non-www twin, which a request reaches before
	 * WordPress redirects it to the canonical one — plus what HOSTS_FILTER adds.
	 * Never the zone's name: its apex may be another origin of the zone.
	 *
	 * The addresses as saved, not home_url(): many wp-config.php files build
	 * WP_HOME from $_SERVER['HTTP_HOST'], and core returns that through the option
	 * filters, so the client would pick the host it is checked against. A served
	 * address that differs from the saved one is refused: switching on checks the
	 * admin's own request against these hosts, and the card lists them.
	 *
	 * @return string[]
	 */
	public static function site_hosts(): array {
		$saved = wp_load_alloptions();

		$connected  = NetworkOptions::get( DomainSettingsService::OPTION_SITE_HOST, '' );
		$candidates = array( is_string( $connected ) ? $connected : '' );
		foreach ( array( 'home', 'siteurl' ) as $option ) {
			$url          = isset( $saved[ $option ] ) && is_string( $saved[ $option ] ) ? $saved[ $option ] : '';
			$candidates[] = (string) wp_parse_url( $url, PHP_URL_HOST );
		}

		$hosts = array();
		foreach ( $candidates as $candidate ) {
			$host = self::normalize_host( $candidate );
			if ( '' === $host ) {
				continue;
			}

			$hosts[] = $host;
			$hosts[] = Str::starts_with( $host, 'www.' ) ? (string) substr( $host, 4 ) : 'www.' . $host;
		}

		// Read at plugins_loaded -10, before themes and most plugins have loaded:
		// a must-use plugin is the place to add to it.
		$extra = apply_filters( self::HOSTS_FILTER, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		foreach ( is_array( $extra ) ? $extra : array() as $host ) {
			if ( is_string( $host ) && '' !== self::normalize_host( $host ) ) {
				$hosts[] = self::normalize_host( $host );
			}
		}

		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Whether a notification URL (an email link, an event's `site_url`/`report_url`) points to this site
	 * as it is saved, never to a host a request supplied. Every caller builds a link for an email.
	 *
	 * The supported model:
	 * - **Refused outright**: a URL with userinfo (`@`) or a backslash, and one without a host.
	 * - **Host**: lower case, without a trailing dot. It is the host of the saved `home` or `siteurl`
	 *   option or that host's `www.` twin, or another host of {@see self::site_hosts()} (the connected
	 *   site host, the hosts of {@see self::HOSTS_FILTER}).
	 * - **Port**: the port written in the URL, where the default port of the URL's own scheme (80 for
	 *   `http`, 443 for `https`) counts as no port. Against `home` or `siteurl` (and its twin) it must be
	 *   that saved URL's port read the same way; against any other host, which is saved without a port,
	 *   it must be no port. So `Host: example.com:8443` cannot put its port into a link of a site saved as
	 *   `https://example.com`.
	 * - **Scheme**: not compared beyond the default port. An admin link may be `https` while `home` is
	 *   `http` (`FORCE_SSL_ADMIN`).
	 */
	public static function url_has_saved_host( string $url ): bool {
		if ( false !== strpos( $url, '@' ) || false !== strpos( $url, '\\' ) ) {
			return false;
		}

		$host = self::normalize_host( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		$port = self::explicit_port( $url );

		$saved       = wp_load_alloptions();
		$saved_hosts = array();
		foreach ( array( 'home', 'siteurl' ) as $option ) {
			$saved_url  = isset( $saved[ $option ] ) && is_string( $saved[ $option ] ) ? $saved[ $option ] : '';
			$saved_host = self::normalize_host( (string) wp_parse_url( $saved_url, PHP_URL_HOST ) );
			if ( '' === $saved_host ) {
				continue;
			}
			$twin          = Str::starts_with( $saved_host, 'www.' ) ? (string) substr( $saved_host, 4 ) : 'www.' . $saved_host;
			$saved_hosts[] = $saved_host;
			$saved_hosts[] = $twin;
			if ( ( $host === $saved_host || $host === $twin ) && self::explicit_port( $saved_url ) === $port ) {
				return true;
			}
		}

		// The connected host and the filter's hosts are saved without a port.
		return 0 === $port && in_array( $host, array_diff( self::site_hosts(), $saved_hosts ), true );
	}

	/**
	 * The port a URL names, 0 for none or for the default port of its own scheme (80 for `http`,
	 * 443 for `https`).
	 */
	private static function explicit_port( string $url ): int {
		$port = wp_parse_url( $url, PHP_URL_PORT );
		if ( ! is_int( $port ) ) {
			return 0;
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );

		return ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ? 0 : $port;
	}

	/** The URL when {@see self::url_has_saved_host()} accepts it, otherwise ''. */
	public static function saved_host_url( string $url ): string {
		return self::url_has_saved_host( $url ) ? $url : '';
	}

	/**
	 * {@see self::saved_host_url()} against the saved hosts of another blog of the network, for a link
	 * to that blog built while the current one serves the request.
	 */
	public static function blog_saved_host_url( string $url, int $blog_id ): string {
		if ( ! is_multisite() || $blog_id <= 0 || get_current_blog_id() === $blog_id ) {
			return self::saved_host_url( $url );
		}

		switch_to_blog( $blog_id );
		try {
			return self::saved_host_url( $url );
		} finally {
			restore_current_blog();
		}
	}

	/** Lower case, no port, no trailing dot — the way the edge signs h. */
	public static function normalize_host( string $host ): string {
		$host = (string) preg_replace( '/:[0-9]+$/', '', $host );

		return rtrim( strtolower( $host ), '.' );
	}

	/** Raw key bytes from the unpadded base64url form, or null when it is not a 32-byte key. */
	public static function decode_key( string $encoded ): ?string {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/', $encoded ) ) {
			return null;
		}

		$raw = base64_decode( strtr( $encoded, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- key material, not obfuscation.

		return false !== $raw && 32 === strlen( $raw ) ? $raw : null;
	}

	private static function canonical( string $kid, string $t, string $h, string $method, string $length, string $request_id ): string {
		return implode( "\n", array( 'TM-Origin-Auth/1', $kid, $t, $h, $method, $length, $request_id ) );
	}

	private static function base64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- signature encoding, not obfuscation.
	}
}
