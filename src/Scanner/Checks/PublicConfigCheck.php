<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Scanner\DeletePolicy;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

class PublicConfigCheck extends AbstractCheck {

	// Paths relative to site root mapped to their finding severity.
	// # must be percent-encoded so wp_parse_url does not treat it as a fragment.
	/** @var array<string, string> Home-relative URL path => finding severity. */
	private static $sensitive_paths = array(
		// wp-config.php and its backup/editor variants
		'/wp-config.php'          => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.php.bak'      => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.php.bak.a2'   => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.php.swo'      => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.php.swp'      => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.php.save'     => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.php~'         => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.php.old'      => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.php.original' => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.php.orig'     => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.php_bak'      => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.txt'          => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.bak'          => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.save'         => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.old'          => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.original'     => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config.orig'         => CheckFinding::SEVERITY_CRITICAL,
		'/%23wp-config.php%23'    => CheckFinding::SEVERITY_CRITICAL,
		'/.wp-config.php.swp'     => CheckFinding::SEVERITY_CRITICAL,
		'/wp-config-sample.php'   => CheckFinding::SEVERITY_MEDIUM,
		// Environment and credential files
		'/.env'                   => CheckFinding::SEVERITY_CRITICAL,
		'/.env.backup'            => CheckFinding::SEVERITY_CRITICAL,
		'/.env.local'             => CheckFinding::SEVERITY_CRITICAL,
		// Version control exposure
		'/.git/HEAD'              => CheckFinding::SEVERITY_CRITICAL,
		'/.git/config'            => CheckFinding::SEVERITY_CRITICAL,
		// Diagnostic and admin tools
		'/phpinfo.php'            => CheckFinding::SEVERITY_CRITICAL,
		'/searchreplacedb2.php'   => CheckFinding::SEVERITY_CRITICAL,
		// Log and debug output ('/wp-content/debug.log' is added dynamically by
		// content_relative_probes() so a relocated content dir is probed correctly).
		'/debug.log'              => CheckFinding::SEVERITY_HIGH,
		// PHP ini override files
		'/.user.ini'              => CheckFinding::SEVERITY_HIGH,
		// Dependency manifests ('wp-content/uploads/.htaccess' is added dynamically by
		// content_relative_probes(), resolved against the live uploads location).
		'/composer.json'          => CheckFinding::SEVERITY_HIGH,
		// Informational files
		'/xmlrpc.php'             => CheckFinding::SEVERITY_MEDIUM,
		'/readme.html'            => CheckFinding::SEVERITY_LOW,
		'/license.txt'            => CheckFinding::SEVERITY_LOW,
	);

	// Paths whose served output is an execution result, not source bytes, so a
	// first-bytes file match would never confirm exposure. These are confirmed
	// by a signature regex against the response body instead (ExposureConfirmation
	// MATCH_REGEX). Every other path defaults to MATCH_RAW (byte comparison).
	/** @var array<string, string> Home-relative URL path => body signature pattern. */
	private static $signature_paths = array(
		'/phpinfo.php'          => '/<title>phpinfo\(\)|PHP Version|phpinfo\(\)/i',
		'/searchreplacedb2.php' => '/Search and Replace|searchreplacedb/i',
	);

	public function id(): string {
		return ScanSettings::CHECK_PUBLIC_CONFIG;
	}

	public function label(): string {
		return __( 'Checking for publicly accessible sensitive files', 'durabl' );
	}

	/**
	 * Anchored to the network's home URL: the probed files live in one docroot every blog
	 * serves, so a per-blog anchor would multiply identical requests by the site count.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		$path_offset = (int) ( $state['path_offset'] ?? 0 );
		$error_count = (int) ( $state['error_count'] ?? 0 );
		$first_error = $state['first_error'] ?? null;
		$findings    = array();
		$base_url    = rtrim( network_home_url( '/' ), '/' );

		$paths = self::$sensitive_paths;

		// Dynamically add the server's user_ini.filename if it differs from .user.ini
		// (php.ini allows configuring a custom name, e.g. .php.ini).
		$user_ini_file = (string) ini_get( 'user_ini.filename' );
		if ( '' !== $user_ini_file && '.user.ini' !== $user_ini_file ) {
			$paths[ '/' . ltrim( $user_ini_file, '/' ) ] = CheckFinding::SEVERITY_HIGH;
		}

		// Content-directory-relative probes resolved against the live content/uploads
		// location, so a relocated/renamed content dir (WP Ghost, custom WP_CONTENT_DIR)
		// is probed at its real URL and byte-compared against its real file. real_file
		// for these overrides the default "ABSPATH . path" mapping used below.
		$content             = $this->content_relative_probes();
		$paths              += $content['paths'];
		$real_file_overrides = $content['real_files'];

		// Loopback URL may point to a private IP (127.x, 172.16-31.x) that WordPress
		// blocks by default — bypass the check for all probe requests in this check.
		$allow = static function () {
			return true;
		};
		add_filter( 'http_request_host_is_external', $allow );

		$position = $path_offset;
		foreach ( array_slice( $paths, $path_offset, null, true ) as $path => $severity ) {
			// Each GET request can take up to its 2s timeout — pause before starting
			// one the stage budget cannot cover, and resume from this path next step.
			if ( null !== $this->timer && $this->timer->exceeded() ) {
				remove_filter( 'http_request_host_is_external', $allow );
				return $this->pause( $findings, $position, $error_count, $first_error );
			}

			$probe_url = $base_url . $path;
			$response  = LoopbackProbe::get( $probe_url );

			++$position;

			if ( is_wp_error( $response ) ) {
				// Transport failure (DNS, refused connection, cURL timeout) — the
				// path's accessibility is UNKNOWN, not "safe". Count it so the check
				// can report degraded coverage on completion instead of a silent pass.
				++$error_count;
				if ( null === $first_error ) {
					$first_error = $response->get_error_message();
					Logger::log_warning(
						'Public config check: loopback GET request failed.',
						array(
							'api_url' => $probe_url,
							'error'   => $first_error,
						)
					);
				}
				continue;
			}

			$code = wp_remote_retrieve_response_code( $response );
			if ( $code >= 200 && $code < 300 ) {
				// A 2xx status alone is not exposure: a server may answer filtered
				// paths with a blank 200 or a soft-404 stub. Confirm against the body.
				$real_file = $real_file_overrides[ $path ] ?? ABSPATH . ltrim( urldecode( $path ), '/' );
				$mode      = isset( self::$signature_paths[ $path ] )
					? ExposureConfirmation::MATCH_REGEX
					: ExposureConfirmation::MATCH_RAW;
				$matcher   = self::$signature_paths[ $path ] ?? '';

				if ( ! ExposureConfirmation::confirmed( (string) wp_remote_retrieve_body( $response ), $mode, $real_file, $matcher ) ) {
					continue;
				}

				// The file's own location, not the URL's: a relocated content directory differs.
				$flags      = $this->delete_flags( DeletePolicy::relative_to_root( $real_file ), null );
				$findings[] = $this->finding(
					$severity,
					CheckFinding::TYPE_PUBLIC_FILE,
					sprintf(
						/* translators: file path */
						__( 'Sensitive file publicly accessible: %s', 'durabl' ),
						$path
					),
					$this->description( $path, ! empty( $flags['can_delete'] ) ),
					array_merge(
						array(
							'url'       => $probe_url,
							'http_code' => $code,
							'file'      => ltrim( urldecode( $path ), '/' ),
							'real_file' => $real_file,
							'can_block' => true,
						),
						$flags
					)
				);
			}
		}

		remove_filter( 'http_request_host_is_external', $allow );

		$total = count( $paths );

		$this->log_info(
			'urls_checked',
			sprintf(
				/* translators: %d: number of sensitive URLs probed */
				__( 'Checked %d sensitive URL(s) for public exposure', 'durabl' ),
				$total
			),
			array(
				'total'  => $total,
				'failed' => $error_count,
			)
		);

		if ( $error_count > 0 ) {
			Logger::log_warning(
				'Public config check completed with failed loopback requests.',
				array(
					'failed'      => $error_count,
					'total'       => $total,
					'first_error' => $first_error,
				)
			);
		}

		// When half or more of the probes never produced an HTTP response, the
		// result is not trustworthy — surface the degradation to the user instead
		// of silently reporting "nothing found" (same pattern as the unreachable
		// findings in KnownVulnerabilitiesCheck / SpamCheck).
		if ( $error_count >= (int) ceil( $total / 2 ) ) {
			$findings[] = $this->low(
				CheckFinding::TYPE_CONFIG_ISSUE,
				__( 'Public file exposure check could not be completed', 'durabl' ),
				sprintf(
					/* translators: 1: failed request count, 2: total request count, 3: first error message */
					__( '%1$d of %2$d HTTP requests back to this site failed (first error: %3$s). The scanner could not verify whether sensitive files such as wp-config.php backups are publicly accessible. This usually means the server cannot send HTTP requests to its own site URL; results for this check are incomplete.', 'durabl' ),
					$error_count,
					$total,
					(string) $first_error
				),
				array(
					'failed'                        => $error_count,
					'total'                         => $total,
					'error'                         => $first_error,
					CheckFinding::DATA_COVERAGE_GAP => true,
				)
			);
		}

		return $this->complete( $findings );
	}

	/** What an exposed file at $path gives away, and how to close it where the plugin can. */
	private function description( string $path, bool $deletable = true ): string {
		if ( '/readme.html' === $path ) {
			return __( 'The default WordPress readme.html is publicly accessible and confirms that the site runs WordPress. Turn on Delete readme.html from the site root under Durabl → Settings → Site hardening. WordPress updates may restore the file.', 'durabl' );
		}
		if ( ! $deletable && '/.user.ini' === $path ) {
			return __( 'The file /.user.ini is publicly accessible and may expose sensitive settings or credentials. Use Block access to restrict it; file deletion is not available here.', 'durabl' );
		}
		if ( ! $deletable && '/license.txt' === $path ) {
			return __( 'The file /license.txt is publicly accessible. Restrict access if it is not intended to be public; deletion is unavailable here.', 'durabl' );
		}

		$text = sprintf(
			/* translators: file path */
			__( 'The file %s is accessible from the internet. It may expose sensitive configuration data or credentials.', 'durabl' ),
			$path
		);

		return $deletable ? $text : $text . ' ' . __( 'Deletion is not offered for this file. Use Block access.', 'durabl' );
	}

	/**
	 * Content-directory-relative probes (debug.log, uploads/.htaccess) resolved
	 * against the live WP_CONTENT_DIR / uploads location, via URL sources that no
	 * filter can rewrite ({@see self::content_base_url()}, {@see self::uploads_base_url()}).
	 *
	 * A security plugin (WP Ghost) or a custom WP_CONTENT_DIR relocates/renames the
	 * content dir, moving both its public URL and its on-disk path together. Probing
	 * the hardcoded "/wp-content/..." URL would then miss a genuinely exposed file
	 * (false negative) and, even on a hit, byte-compare against the wrong local file.
	 *
	 * Keys are home-relative URL paths (same shape as $sensitive_paths) so run()
	 * appends "base_url . path" uniformly; the companion real_files map overrides the
	 * default "ABSPATH . path" file mapping for these entries. In a standard layout
	 * this reproduces exactly "/wp-content/debug.log" and "/wp-content/uploads/.htaccess".
	 *
	 * @return array{paths: array<string,string>, real_files: array<string,string>}
	 */
	protected function content_relative_probes(): array {
		$paths      = array();
		$real_files = array();

		$home_path = trim( (string) wp_parse_url( network_home_url( '/' ), PHP_URL_PATH ), '/' );
		$home_path = '' === $home_path ? '' : '/' . $home_path;

		// Maps a full URL to a path relative to the site's home URL (strips the
		// subdirectory-install prefix so run() does not double it onto base_url).
		$to_rel = static function ( string $url ) use ( $home_path ): ?string {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( '' === $path ) {
				return null;
			}
			if ( '' !== $home_path && Str::starts_with( $path, $home_path ) ) {
				$path = (string) substr( $path, strlen( $home_path ) );
			}
			return '/' . trim( $path, '/' );
		};

		$content_url = $this->content_base_url();
		$content_dir = rtrim( $this->content_base_dir(), '/\\' );

		if ( '' !== $content_url && '' !== $content_dir ) {
			$rel = $to_rel( $content_url );
			if ( null !== $rel && '/' !== $rel ) {
				$url_path                = $rel . '/debug.log';
				$paths[ $url_path ]      = CheckFinding::SEVERITY_HIGH;
				$real_files[ $url_path ] = $content_dir . '/debug.log';
			}
		}

		if ( function_exists( 'wp_get_upload_dir' ) ) {
			// wp_get_upload_dir() passes its whole array through the `upload_dir` filter,
			// so neither the array nor its members can be assumed well-typed — a plugin
			// returning a non-string basedir/baseurl must not fatal a scan step.
			$uploads = wp_get_upload_dir();
			$uploads = is_array( $uploads ) && empty( $uploads['error'] ) ? $uploads : array();
			$basedir = rtrim( $this->string_value( $uploads, 'basedir' ), '/\\' );
			$baseurl = $this->uploads_base_url( $basedir, $this->string_value( $uploads, 'baseurl' ), $content_url, $content_dir );

			if ( '' !== $basedir && '' !== $baseurl ) {
				$rel = $to_rel( $baseurl );
				if ( null !== $rel && '/' !== $rel ) {
					$url_path                = $rel . '/.htaccess';
					$paths[ $url_path ]      = CheckFinding::SEVERITY_HIGH;
					$real_files[ $url_path ] = $basedir . '/.htaccess';
				}
			}
		}

		return array(
			'paths'      => $paths,
			'real_files' => $real_files,
		);
	}

	/**
	 * The content directory's URL, taken from the `WP_CONTENT_URL` constant rather
	 * than `content_url()`.
	 *
	 * `content_url()` is `WP_CONTENT_URL` plus the `content_url` filter — which this
	 * plugin's own URL rewriters hook, and which offload/CDN plugins hook too. A
	 * filtered value carrying a path prefix (`https://cdn/site123/wp-content`) would
	 * become the probe path, so the probe would GET a URL that does not exist and
	 * miss a genuinely exposed file. Only the path is ever used, so losing
	 * `set_url_scheme()` does not matter. Seam for tests (constants are process-wide).
	 */
	protected function content_base_url(): string {
		// @phpstan-ignore phpstanWP.wpConstant.fetch (deliberately not content_url(): its filter can add a path prefix to the probe path; see above.)
		return defined( 'WP_CONTENT_URL' ) ? (string) WP_CONTENT_URL : '';
	}

	/** The content directory on disk. Companion seam to {@see self::content_base_url()}. */
	protected function content_base_dir(): string {
		return defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '';
	}

	/**
	 * A string member of a filter-supplied array, or '' when it is absent or of any
	 * other type — never cast, so an array member cannot become the string "Array".
	 *
	 * @param array<string, mixed> $data
	 */
	private function string_value( array $data, string $key ): string {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
	}

	/**
	 * The uploads directory's URL, preferring an unfiltered derivation over the
	 * `upload_dir`-filtered `baseurl`.
	 *
	 * When the uploads dir lives under the content dir — core's default, and true of
	 * a relocated content dir too — its URL is the content URL plus the same relative
	 * path, which is exactly how core builds it (`WP_CONTENT_URL . '/uploads'`) and
	 * keeps the probe URL and the byte-compared file derived from one filesystem
	 * relationship. Only an uploads dir outside the content tree (`upload_url_path`
	 * option, a custom `UPLOADS`) has no such derivation; there the filtered value is
	 * the only thing available.
	 */
	private function uploads_base_url( string $basedir, string $filtered_baseurl, string $content_url, string $content_dir ): string {
		if ( '' === $basedir ) {
			return '';
		}

		$dir_prefix = $content_dir . '/';
		if ( '' !== $content_url && '' !== $content_dir && Str::starts_with( $basedir . '/', $dir_prefix ) ) {
			$rel = trim( (string) substr( $basedir . '/', strlen( $dir_prefix ) ), '/' );
			return '' === $rel ? $content_url : rtrim( $content_url, '/' ) . '/' . $rel;
		}

		return $filtered_baseurl;
	}

	/**
	 * Builds a paused CheckRunResult that resumes at $path_offset within the
	 * sensitive-path list. The list is rebuilt identically on every step
	 * (static map + deterministic user_ini.filename append), so a positional
	 * offset is stable across resumes. Error accounting is carried along so
	 * the completion step sees failures from every slice.
	 *
	 * @param CheckFinding[] $findings
	 */
	private function pause( array $findings, int $path_offset, int $error_count, ?string $first_error ): CheckRunResult {
		return new CheckRunResult(
			$findings,
			array(
				'path_offset' => $path_offset,
				'error_count' => $error_count,
				'first_error' => $first_error,
			)
		);
	}
}
