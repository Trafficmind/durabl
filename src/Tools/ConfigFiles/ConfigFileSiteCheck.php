<?php
namespace Durabl\Plugin\Tools\ConfigFiles;

use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Tools\LoopbackRequest;

defined( 'ABSPATH' ) || exit;

/**
 * Loopback health check of the site, run before and after a configuration file is replaced.
 *
 * It requests a few fixed pages of this site over HTTP (redirects are not followed), each with
 * a random cache-buster query argument, and reports for each, under a fixed probe name, its status
 * (0: no answer from the origin) and whether the body is a whole page ({@see self::is_page()}). The
 * body itself is dropped right away: nothing but the status and that flag is kept.
 */
class ConfigFileSiteCheck {

	/** Seconds each request may take. */
	private const TIMEOUT = 10;

	/**
	 * The function that answers the status and the body of a GET.
	 *
	 * @var callable(string, int): array{status: int, body: string}
	 */
	private $fetcher;

	/**
	 * A check that requests pages through $fetcher.
	 *
	 * @param (callable(string, int): array{status: int, body: string})|null $fetcher Returns the status and body of a GET; defaults to the loopback request.
	 */
	public function __construct( ?callable $fetcher = null ) {
		$this->fetcher = $fetcher ?? array( LoopbackRequest::class, 'fetch' );
	}

	/**
	 * The status of each probe and whether it answered a whole page.
	 *
	 * @return array<string, array{status: int, page: bool}>
	 */
	public function probe(): array {
		$urls = array(
			'home'  => home_url( '/' ),
			'login' => wp_login_url(),
			'admin' => admin_url( 'admin-ajax.php' ),
			'rest'  => get_rest_url(),
		);

		if ( is_multisite() ) {
			$others = (array) get_sites(
				array(
					'number'       => 1,
					'site__not_in' => array( (int) Network::main_site_id() ),
					'network_id'   => get_current_network_id(),
					'fields'       => 'ids',
				)
			);
			if ( array() !== $others ) {
				$urls['subsite'] = get_home_url( (int) reset( $others ), '/' );
			}
		}

		$results = array();
		foreach ( $urls as $name => $url ) {
			$answer           = (array) call_user_func(
				$this->fetcher,
				add_query_arg( 'durabl-check', wp_generate_password( 16, false ), $url ),
				self::TIMEOUT
			);
			$results[ $name ] = array(
				'status' => (int) ( $answer['status'] ?? 0 ),
				'page'   => self::is_page( (string) ( $answer['body'] ?? '' ) ),
			);
		}

		return $results;
	}

	/**
	 * Whether a body is a whole HTML page: it closes the document and is not WordPress' error page.
	 *
	 * An empty body (no theme, a fatal error before any output) and a page cut off by a fatal error
	 * have no `</html>`. A fatal error after the output started is answered by WordPress' recovery
	 * handler with its error page appended to the cut page (status 200 kept, the headers are gone);
	 * every version of `wp_die()`'s page has `id="error-page"`.
	 */
	public static function is_page( string $body ): bool {
		return false !== stripos( $body, '</html>' ) && false === stripos( $body, 'id="error-page"' );
	}

	/**
	 * Whether the site answers: at least one probe, every status from 100 to 499 and at least one 2xx.
	 *
	 * A site where every probe is refused (401 or 403: basic authentication, an edge that blocks
	 * this server) never ran PHP, so a broken `wp-config.php` could not be seen. One 2xx probe that
	 * stays 2xx, as {@see self::matches()} requires, shows that PHP ran after the write.
	 *
	 * @param array<string, array{status: int, page: bool}> $probes
	 */
	public static function healthy( array $probes ): bool {
		if ( array() === $probes ) {
			return false;
		}
		$ok = false;
		foreach ( $probes as $probe ) {
			$status = $probe['status'];
			if ( $status < 100 || $status > 499 ) {
				return false;
			}
			$ok = $ok || ( $status >= 200 && $status <= 299 );
		}

		return $ok;
	}

	/**
	 * The probes that may go from 4xx to 2xx when a file of this kind is written: for `.htaccess`, the
	 * REST API and a subdirectory network's site, which answer the server's 404 while the file is
	 * missing. None for `wp-config.php`, and never `home`, `login` or `admin`: a static catch-all
	 * (`RewriteRule .* /index.html`) would turn `admin-ajax.php`'s 400 into a 200 that no PHP ran for.
	 *
	 * @return string[]
	 */
	public static function may_start_working( string $kind ): array {
		return ConfigFileKind::HTACCESS === $kind ? array( 'rest', 'subsite' ) : array();
	}

	/**
	 * Whether the site answers at least as well as it did: the same probes, healthy, and each probe
	 *
	 * - is in its baseline status class, or 2xx where it was 4xx for a probe named in $may_start_working;
	 * - is a whole page wherever the baseline answered one with a 2xx: a 200 with an empty or cut body
	 *   (a `WP_CONTENT_DIR` that names no folder leaves the site without a theme) is a broken site.
	 *
	 * @param array<string, array{status: int, page: bool}> $baseline
	 * @param array<string, array{status: int, page: bool}> $after
	 * @param string[]                                      $may_start_working Probes allowed to go from 4xx to 2xx ({@see self::may_start_working()}).
	 */
	public static function matches( array $baseline, array $after, array $may_start_working = array() ): bool {
		if ( count( $baseline ) !== count( $after ) || ! self::healthy( $after ) ) {
			return false;
		}
		foreach ( $baseline as $name => $before ) {
			if ( ! array_key_exists( $name, $after ) ) {
				return false;
			}
			$was = intdiv( $before['status'], 100 );
			$now = intdiv( $after[ $name ]['status'], 100 );
			if ( $was !== $now && ! ( 4 === $was && 2 === $now && in_array( $name, $may_start_working, true ) ) ) {
				return false;
			}
			if ( 2 === $was && $before['page'] && ! $after[ $name ]['page'] ) {
				return false;
			}
		}

		return true;
	}
}
