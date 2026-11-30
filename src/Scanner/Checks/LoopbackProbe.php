<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Scanner\Settings\ScanAdvanced;
use Durabl\Plugin\Tools\LoopbackDetector;

defined( 'ABSPATH' ) || exit;

/**
 * Shared loopback GET for the public-file probe checks (PublicConfigCheck,
 * SuspectedFilesCheck). Both request site URLs back through
 * LoopbackDetector::for_url() and then confirm exposure against the response
 * body (see ExposureConfirmation) — so they need the body, hence GET not HEAD.
 *
 * The caller is responsible for the http_request_host_is_external bypass around
 * its request loop (loopback URLs may resolve to private IPs WordPress blocks).
 */
class LoopbackProbe {

	/**
	 * The URL of a site-relative path read from disk, in the form it travels in.
	 *
	 * The token is signed over the path as passed, and the HTTP library sends the path
	 * encoded: a space, any non-ASCII byte (every script alike), `%`, `[`, `{`, `|` and the
	 * like become `%XX`, and `#` and `?` would cut the address and request another file. A
	 * path signed raw is then not the one the WAF verifies, and a name with `#` or `?` is
	 * never the file asked for. So the bytes outside a path's own alphabet are encoded here;
	 * everything the library already leaves alone (letters, digits, `-._~`, `!$&'()*+,;=:@`
	 * and `/`) is kept, so the URL of a name that worked before is unchanged.
	 *
	 * @param string $base_url The site URL without a trailing slash.
	 * @param string $path     Site-relative path, `/`-separated, as found on disk.
	 */
	public static function url( string $base_url, string $path ): string {
		return $base_url . (string) preg_replace_callback(
			'#[^A-Za-z0-9\-._~!$&\'()*+,;=:@/]+#',
			static function ( array $bytes ): string {
				return rawurlencode( $bytes[0] );
			},
			$path
		);
	}

	/**
	 * Issues a loopback GET to a full site URL.
	 *
	 * The body is capped to ExposureConfirmation::RESPONSE_CAP_BYTES so a probe
	 * never downloads a large file just to compare its first bytes.
	 *
	 * @param string $url Full URL produced by the caller's base (network_home_url())
	 *                    plus a site-relative path.
	 * @return array<string, mixed>|\WP_Error WP HTTP response array, or WP_Error on transport failure.
	 */
	public static function get( string $url ) {
		$loopback = LoopbackDetector::for_url( $url, ScanAdvanced::force_ipv4_start() );

		return wp_remote_get(
			$loopback['url'],
			array(
				'timeout'             => 2,
				'redirection'         => 0,
				'sslverify'           => false,
				'limit_response_size' => ExposureConfirmation::RESPONSE_CAP_BYTES,
				'user-agent'          => 'DurablScanner/1.0',
				'headers'             => array_merge(
					$loopback['headers'],
					LoopbackDetector::loopback_header( $loopback['url'] )
				),
			)
		);
	}
}
