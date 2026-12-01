<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Scanner\Settings\ScanAdvanced;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Tools\LoopbackDetector;

defined( 'ABSPATH' ) || exit;

/**
 * What the web server tells every visitor: whether it lists directories, which versions
 * it discloses, and which security headers its pages carry. Three options modulate the
 * one check ({@see ScanGeneral::OPTION_DIRECTORY_LISTING}, `OPTION_VERSION_DISCLOSURE`,
 * `OPTION_SECURITY_HEADERS}); each probe is a loopback GET through the same transport the
 * public-file checks use, one per step so a slow server pauses the check instead of
 * running past the stage budget.
 *
 * The answer is the origin's. A proxy in front of it (the Trafficmind edge, another CDN)
 * may add or strip headers on the way to a visitor, which a request sent straight to the
 * web server cannot see — the findings say what this server sends. One exception: when
 * the web server answers the plain-HTTP loopback with a redirect to the https form of
 * the same address, the home page is read once more at that public address, and the
 * answer is then the visitor's, the proxy's included.
 *
 * Anchored to the network's URLs like {@see PublicConfigCheck}: one docroot serves every
 * blog, so per-blog probes would repeat identical requests.
 */
class SiteHardeningCheck extends AbstractCheck {

	/** Enough of a page to reach the generator tag past inline styles in `<head>`. */
	private const PAGE_CAP_BYTES = 65536;

	/** `Index of /…` is the title Apache, nginx and LiteSpeed give a generated listing. */
	private const LISTING_PATTERN = '/<title>\s*Index of\s|<h1>\s*Index of\s/i';

	private const GENERATOR_PATTERN = '/<meta[^>]+name=["\']generator["\'][^>]+content=["\']WordPress\s*([0-9][^"\']*)["\']/i';

	public function id(): string {
		return ScanSettings::CHECK_SITE_HARDENING;
	}

	public function label(): string {
		return __( 'Checking directory listing, version disclosure and security headers', 'durabl' );
	}

	/**
	 * Runs the check.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		$steps    = $this->steps();
		$total    = count( $steps );
		$position = (int) ( $state['step'] ?? 0 );
		$failed   = (int) ( $state['failed'] ?? 0 );
		// The home page alone carries version disclosure and the headers; its loss is
		// a gap whatever the directory probes answered.
		$page_failed = ! empty( $state['page_failed'] );
		$findings    = array();

		$allow = static function () {
			return true;
		};
		add_filter( 'http_request_host_is_external', $allow );

		try {
			while ( $position < $total ) {
				if ( null !== $this->timer && $this->timer->exceeded() ) {
					return new CheckRunResult(
						$findings,
						array(
							'step'        => $position,
							'failed'      => $failed,
							'page_failed' => $page_failed,
						)
					);
				}

				$step = $steps[ $position ];
				++$position;

				$result = 'page' === $step['kind'] ? $this->inspect_page( $step['url'] ) : $this->inspect_directory( $step['url'], $step['path'] );
				if ( null === $result ) {
					++$failed;
					$page_failed = $page_failed || 'page' === $step['kind'];
					continue;
				}
				$findings = array_merge( $findings, $result );
			}
		} finally {
			remove_filter( 'http_request_host_is_external', $allow );
		}

		$this->log_info(
			'site_hardening_checked',
			sprintf(
				/* translators: %d: number of URLs requested */
				__( 'Checked %d URL(s) for directory listing, version disclosure and security headers', 'durabl' ),
				$total
			),
			array(
				'total'  => $total,
				'failed' => $failed,
			)
		);

		if ( $failed > 0 && $failed >= (int) ceil( $total / 2 ) ) {
			$findings[] = $this->low(
				CheckFinding::TYPE_CONFIG_ISSUE,
				__( 'Server hardening check could not be completed', 'durabl' ),
				sprintf(
					/* translators: 1: failed request count, 2: total request count */
					__( '%1$d of %2$d HTTP requests back to this site did not return a usable answer, so directory listing, version disclosure and security headers could not all be verified. This usually means the server cannot send HTTP requests to its own site URL.', 'durabl' ),
					$failed,
					$total
				),
				array(
					'failed'                        => $failed,
					'total'                         => $total,
					CheckFinding::DATA_COVERAGE_GAP => true,
				)
			);
		}

		return $page_failed ? $this->complete_unverified( $findings ) : $this->complete( $findings );
	}

	/**
	 * The probes the enabled options ask for, in a fixed order so a resumed step's
	 * position still names the same probe.
	 *
	 * @return array<int,array{kind:'page',url:string}|array{kind:'directory',url:string,path:string}>
	 */
	private function steps(): array {
		$steps = array();

		if ( $this->is_general_option_enabled( ScanGeneral::OPTION_VERSION_DISCLOSURE ) || $this->is_general_option_enabled( ScanGeneral::OPTION_SECURITY_HEADERS ) ) {
			$steps[] = array(
				'kind' => 'page',
				'url'  => network_home_url( '/' ),
			);
		}

		if ( $this->is_general_option_enabled( ScanGeneral::OPTION_DIRECTORY_LISTING ) ) {
			$base = rtrim( network_site_url( '/' ), '/' );
			foreach ( $this->listing_candidates() as $path ) {
				$steps[] = array(
					'kind' => 'directory',
					'url'  => $base . '/' . $path,
					'path' => $path,
				);
			}
		}

		return $steps;
	}

	/**
	 * Directories that ship without an index file, relative to the WordPress root:
	 * `wp-includes/`, and the uploads tree with this year's folder, which is the one a
	 * listing exposes most. Built from the filesystem, never from a URL helper this
	 * plugin's own rewriters filter.
	 *
	 * @return string[]
	 */
	private function listing_candidates(): array {
		$paths = array( WPINC . '/' );

		$uploads = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : array();
		$basedir = isset( $uploads['basedir'] ) ? wp_normalize_path( (string) $uploads['basedir'] ) : '';
		$root    = wp_normalize_path( ABSPATH );
		if ( '' !== $basedir && 0 === strpos( $basedir, $root ) ) {
			$relative = trim( (string) substr( $basedir, strlen( $root ) ), '/' );
			if ( '' !== $relative ) {
				$paths[] = $relative . '/';
				$paths[] = $relative . '/' . gmdate( 'Y' ) . '/';
			}
		}

		return $paths;
	}

	/**
	 * Version disclosure and security headers, read off the home page.
	 *
	 * @return CheckFinding[]|null Null when the page gave no usable answer.
	 */
	private function inspect_page( string $url ): ?array {
		$response = $this->fetch( $url, self::PAGE_CAP_BYTES );
		if ( null === $response ) {
			return null;
		}

		// A redirect or an error page says nothing about the headers a page is served with,
		// and the probe follows no redirect — so the page checks did not run, and that is
		// reported on its own rather than as one failed request among the directory probes.
		// The one redirect worth a second read is the plain-HTTP loopback being sent to the
		// https form of the same address.
		$code = (int) wp_remote_retrieve_response_code( $response );
		$tls  = $this->served_over_tls( $url );
		if ( $code < 200 || $code >= 300 ) {
			$location = self::header_value( $response, 'location' );
			$upgraded = $this->read_upgraded_page( $url, $code, $location, $tls );
			if ( null === $upgraded ) {
				return array( $this->page_not_checked( $url, $code, $location ) );
			}
			$response = $upgraded;
			$tls      = true;
		}

		$findings = array();
		if ( $this->is_general_option_enabled( ScanGeneral::OPTION_VERSION_DISCLOSURE ) ) {
			$findings = array_merge( $findings, $this->version_findings( $response ) );
		}
		if ( $this->is_general_option_enabled( ScanGeneral::OPTION_SECURITY_HEADERS ) ) {
			$findings = array_merge( $findings, $this->header_findings( $response, $tls ) );
			if ( $tls && null !== $this->status ) {
				$this->status->mark_hsts_judged();
			}
		}

		return $findings;
	}

	/**
	 * The home page read once at the https address the web server redirected the plain-HTTP
	 * loopback to: a request sent straight to the server cannot say it came in over TLS.
	 * Only that redirect qualifies; a language redirect, another host or a "coming soon"
	 * page leaves the page unchecked.
	 *
	 * @return array<string,mixed>|null The 2xx response, null when nothing usable was read.
	 */
	private function read_upgraded_page( string $url, int $code, string $location, bool $tls ): ?array {
		if ( $tls || ! self::is_scheme_upgrade( $url, $code, $location ) ) {
			return null;
		}

		$response = $this->fetch_public( $location, self::PAGE_CAP_BYTES );
		if ( null === $response ) {
			return null;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		return $status >= 200 && $status < 300 ? $response : null;
	}

	/**
	 * Whether `$location` is the https form of `$url`: a redirect to the same host, path and
	 * query, on the default https port, with nothing else changed.
	 */
	private static function is_scheme_upgrade( string $url, int $code, string $location ): bool {
		if ( $code < 300 || $code >= 400 || '' === $location ) {
			return false;
		}

		$from = wp_parse_url( $url );
		$to   = wp_parse_url( $location );
		if ( ! is_array( $from ) || ! is_array( $to ) || empty( $from['host'] ) || empty( $to['host'] ) ) {
			return false;
		}

		// A site on a custom port is redirected to another port, not to the same address.
		if ( isset( $from['port'] ) || isset( $to['user'] ) || isset( $to['pass'] ) ) {
			return false;
		}
		if ( isset( $to['port'] ) && 443 !== (int) $to['port'] ) {
			return false;
		}

		return 'https' === strtolower( (string) ( $to['scheme'] ?? '' ) )
			&& strtolower( (string) $from['host'] ) === strtolower( (string) $to['host'] )
			&& (string) ( $from['path'] ?? '/' ) === (string) ( $to['path'] ?? '/' )
			&& (string) ( $from['query'] ?? '' ) === (string) ( $to['query'] ?? '' );
	}

	/**
	 * The home page answered, but not with a page: version disclosure and the security
	 * headers were not checked. The title stays fixed for the ignore identity; the status
	 * and the redirect target go in the description and the data.
	 */
	private function page_not_checked( string $url, int $code, string $location ): CheckFinding {
		if ( $code >= 300 && $code < 400 ) {
			$description = '' !== $location
				? sprintf(
					/* translators: 1: home page URL, 2: HTTP status code, 3: redirect target */
					__( 'The home page (%1$s) answered with a redirect (HTTP %2$d to %3$s), so version disclosure and security headers were not checked. A language redirect or a "coming soon" page can cause this; the headers of the page visitors land on may still need attention.', 'durabl' ),
					$url,
					$code,
					$location
				)
				: sprintf(
					/* translators: 1: home page URL, 2: HTTP status code */
					__( 'The home page (%1$s) answered with a redirect (HTTP %2$d), so version disclosure and security headers were not checked. A language redirect or a "coming soon" page can cause this; the headers of the page visitors land on may still need attention.', 'durabl' ),
					$url,
					$code
				);
		} else {
			$description = sprintf(
				/* translators: 1: home page URL, 2: HTTP status code */
				__( 'The home page (%1$s) answered with HTTP %2$d instead of a page, so version disclosure and security headers were not checked. A maintenance or "coming soon" page can cause this.', 'durabl' ),
				$url,
				$code
			);
		}

		return $this->low(
			CheckFinding::TYPE_CONFIG_ISSUE,
			__( 'Home page could not be checked for version disclosure and security headers', 'durabl' ),
			$description,
			array(
				'url'                           => $url,
				'status'                        => $code,
				'location'                      => $location,
				CheckFinding::DATA_COVERAGE_GAP => true,
			)
		);
	}

	/**
	 * A generated directory listing at one candidate path.
	 *
	 * @return CheckFinding[]|null Null when the request gave no usable answer.
	 */
	private function inspect_directory( string $url, string $path ): ?array {
		$response = $this->fetch( $url, ExposureConfirmation::RESPONSE_CAP_BYTES );
		if ( null === $response ) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 || 1 !== preg_match( self::LISTING_PATTERN, (string) wp_remote_retrieve_body( $response ) ) ) {
			return array();
		}

		return array(
			$this->medium(
				CheckFinding::TYPE_DIRECTORY_LISTING,
				sprintf(
					/* translators: directory path */
					__( 'Directory listing is enabled: /%s', 'durabl' ),
					$path
				),
				__( 'The web server shows a list of every file in this directory to anyone who opens it. Attackers use such listings to find backups, uploads and plugin files to target. Turn off directory indexes (Options -Indexes on Apache, autoindex off on nginx).', 'durabl' ),
				array(
					'url'  => $url,
					'path' => $path,
				)
			),
		);
	}

	/**
	 * The versions the page and its headers name.
	 *
	 * @param array<string,mixed> $response
	 * @return CheckFinding[]
	 */
	private function version_findings( array $response ): array {
		$findings = array();

		if ( 1 === preg_match( self::GENERATOR_PATTERN, (string) wp_remote_retrieve_body( $response ), $match ) ) {
			$findings[] = $this->low(
				CheckFinding::TYPE_VERSION_DISCLOSURE,
				__( 'WordPress version is shown in the page source', 'durabl' ),
				sprintf(
					/* translators: WordPress version */
					__( 'Every page carries a generator tag naming WordPress %s, which lets an attacker look up the vulnerabilities of that exact release. Turn on Hide WordPress version in Durabl → Settings → Site hardening, or remove the tag (WordPress prints it through the wp_generator action).', 'durabl' ),
					$match[1]
				),
				array(
					'source'  => 'generator',
					'version' => $match[1],
				)
			);
		}

		$powered = self::header_value( $response, 'x-powered-by' );
		if ( 1 === preg_match( '/\d+\.\d+/', $powered ) ) {
			$findings[] = $this->low(
				CheckFinding::TYPE_VERSION_DISCLOSURE,
				__( 'PHP version is sent in the X-Powered-By header', 'durabl' ),
				sprintf(
					/* translators: X-Powered-By header value */
					__( 'The X-Powered-By header exposes your PHP version (%s). Set expose_php = Off in php.ini to hide this information.', 'durabl' ),
					$powered
				),
				array(
					'source' => 'x-powered-by',
					'value'  => $powered,
				)
			);
		}

		$server = self::header_value( $response, 'server' );
		if ( 1 === preg_match( '/\/\s*\d+\.\d+/', $server ) ) {
			$findings[] = $this->low(
				CheckFinding::TYPE_VERSION_DISCLOSURE,
				__( 'Web server version is sent in the Server header', 'durabl' ),
				sprintf(
					/* translators: Server header value */
					__( 'The server identifies itself as "%s" on every response. Hide the version (ServerTokens Prod on Apache, server_tokens off on nginx).', 'durabl' ),
					$server
				),
				array(
					'source' => 'server',
					'value'  => $server,
				)
			);
		}

		return $findings;
	}

	/**
	 * The recommended security headers the page lacks or sets badly.
	 *
	 * @param array<string,mixed> $response
	 * @return CheckFinding[]
	 */
	private function header_findings( array $response, bool $tls ): array {
		$findings = array();
		$header   = static function ( string $name ) use ( $response ): string {
			return self::header_value( $response, $name );
		};

		if ( 'nosniff' !== strtolower( $header( 'x-content-type-options' ) ) ) {
			$findings[] = $this->low(
				CheckFinding::TYPE_SECURITY_HEADER,
				__( 'X-Content-Type-Options header is missing', 'durabl' ),
				__( 'The X-Content-Type-Options header is missing, so a browser may run an uploaded file as a script. Set it to nosniff under Durabl → Settings → Security headers → Essential security headers.', 'durabl' ),
				array( 'header' => 'x-content-type-options' )
			);
		}

		$frame_ancestors = 1 === preg_match( '/frame-ancestors/i', $header( 'content-security-policy' ) );
		if ( '' === $header( 'x-frame-options' ) && ! $frame_ancestors ) {
			$findings[] = $this->medium(
				CheckFinding::TYPE_SECURITY_HEADER,
				__( 'X-Frame-Options header is missing', 'durabl' ),
				__( 'Any other site can show these pages inside a frame and trick visitors into clicking on them (clickjacking). Add "X-Frame-Options: SAMEORIGIN" or a Content-Security-Policy with frame-ancestors. Durabl can send X-Frame-Options: turn it on in Durabl → Settings → Security headers → Essential security headers.', 'durabl' ),
				array( 'header' => 'x-frame-options' )
			);
		}

		if ( '' === $header( 'referrer-policy' ) ) {
			$findings[] = $this->low(
				CheckFinding::TYPE_SECURITY_HEADER,
				__( 'Referrer-Policy header is missing', 'durabl' ),
				__( 'Without a Referrer-Policy, the full address of a page, including its query string, can be sent to every site it links to. Add "Referrer-Policy: strict-origin-when-cross-origin". Durabl can send it: turn it on in Durabl → Settings → Security headers → Essential security headers.', 'durabl' ),
				array( 'header' => 'referrer-policy' )
			);
		}

		$xss = $header( 'x-xss-protection' );
		if ( '' !== $xss && '0' !== $xss ) {
			$findings[] = $this->low(
				CheckFinding::TYPE_SECURITY_HEADER,
				__( 'X-XSS-Protection header uses an outdated value', 'durabl' ),
				sprintf(
					/* translators: X-XSS-Protection header value */
					__( 'The X-XSS-Protection header uses an outdated browser filter (current value: %s). Remove the header or set it to 0, and use a Content-Security-Policy for modern browser protection.', 'durabl' ),
					$xss
				),
				array(
					'header' => 'x-xss-protection',
					'value'  => $xss,
				)
			);
		}

		if ( $tls && '' === $header( 'strict-transport-security' ) ) {
			$findings[] = $this->medium(
				CheckFinding::TYPE_SECURITY_HEADER,
				__( 'Strict-Transport-Security header is missing', 'durabl' ),
				__( 'Without HSTS a browser may still open the site over plain HTTP, where the connection can be intercepted. Add "Strict-Transport-Security: max-age=31536000". Durabl can send it on pages served over HTTPS: turn it on in Durabl → Settings → Security headers → HTTP Strict Transport Security (HSTS).', 'durabl' ),
				array( 'header' => 'strict-transport-security' )
			);
		}

		return $findings;
	}

	/**
	 * One response header as a string. A header sent more than once (two X-Powered-By
	 * lines on Plesk) comes back from WordPress as an array, which a cast would turn into
	 * "Array"; its values are joined instead.
	 *
	 * @param array<string,mixed> $response
	 */
	private static function header_value( array $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );
		return is_array( $value ) ? implode( ', ', array_map( 'trim', array_map( 'strval', $value ) ) ) : trim( (string) $value );
	}

	/**
	 * HSTS is only owed on a response that arrived over HTTPS; a loopback that reaches
	 * the web server on plain HTTP behind a TLS terminator says nothing about it.
	 */
	private function served_over_tls( string $url ): bool {
		$loopback = LoopbackDetector::for_url( $url, ScanAdvanced::force_ipv4_start() );
		return 'https' === wp_parse_url( $loopback['url'], PHP_URL_SCHEME );
	}

	/**
	 * One loopback GET with the probe checks' transport, capped to `$cap` bytes.
	 *
	 * @return array<string,mixed>|null The response, or null on a transport failure.
	 */
	private function fetch( string $url, int $cap ): ?array {
		$loopback = LoopbackDetector::for_url( $url, ScanAdvanced::force_ipv4_start() );
		return $this->request(
			$url,
			$loopback['url'],
			array_merge( $loopback['headers'], LoopbackDetector::loopback_header( $loopback['url'] ) ),
			$cap
		);
	}

	/**
	 * One GET at the public address itself. It is sent unsigned: the scanner's token must not
	 * leave the server, because this request goes over unverified TLS and through any proxy.
	 *
	 * @return array<string,mixed>|null The response, or null on a transport failure.
	 */
	private function fetch_public( string $url, int $cap ): ?array {
		return $this->request( $url, $url, array(), $cap );
	}

	/**
	 * The GET both transports share: no redirect followed, body capped to `$cap` bytes.
	 *
	 * @param string               $url     The address the check is about, for the log.
	 * @param string               $target  The address actually requested.
	 * @param array<string,string> $headers Request headers.
	 * @return array<string,mixed>|null The response, or null on a transport failure.
	 */
	private function request( string $url, string $target, array $headers, int $cap ): ?array {
		$response = wp_remote_get(
			$target,
			array(
				'timeout'             => 2,
				'redirection'         => 0,
				'sslverify'           => false,
				'limit_response_size' => $cap,
				'user-agent'          => 'DurablScanner/1.0',
				'headers'             => $headers,
			)
		);

		if ( is_wp_error( $response ) ) {
			Logger::log_warning(
				'Site hardening check: loopback GET request failed.',
				array(
					'api_url' => $url,
					'error'   => $response->get_error_message(),
				)
			);
			return null;
		}

		return $response;
	}
}
