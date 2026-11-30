<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Repository\ScanFileEntriesRepository;
use Durabl\Plugin\Scanner\DeletePolicy;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Queries the file index for .suspected files and checks whether they are
 * still publicly reachable via HTTP.
 *
 * Requires the file index (requires_file_index() = true): FileIndexCheck indexes
 * all *.suspected files via HASH_ONLY_EXTENSIONS before this check runs.
 *
 * Phase 2 (HTTP accessibility check): resumable by file offset.
 *   HTTP_BATCH_SIZE HEAD requests per loopback request.
 *
 * State shape:
 *   Phase 2 in progress: array{files:string[], offset:int, error_count:int, first_error:?string}
 */
class SuspectedFilesCheck extends AbstractCheck {

	// GET requests per resume slice.
	const HTTP_BATCH_SIZE = 10;

	/** @var ScanFileEntriesRepository */
	private $file_index;

	public function __construct( ScanFileEntriesRepository $file_index ) {
		$this->file_index = $file_index;
	}

	public function id(): string {
		return ScanSettings::CHECK_SUSPECTED_FILES;
	}

	public function label(): string {
		return __( 'Scanning filesystem for quarantined .suspected files', 'durabl' );
	}

	public function requires_file_index(): bool {
		return true;
	}

	/**
	 * Runs the check.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		if ( is_array( $state ) && isset( $state['files'] ) ) {
			return $this->run_phase2( $state );
		}

		$files = $this->file_index->get_suspected_files();

		if ( empty( $files ) ) {
			return $this->complete( array() );
		}

		return $this->run_phase2(
			array(
				'files'  => $files,
				'offset' => 0,
			)
		);
	}

	/**
	 * Phase 2 — HTTP GET each collected path to check public accessibility.
	 * Processes HTTP_BATCH_SIZE files per request; resumes via state['offset'].
	 * Anchored to the network's home URL: one docroot, served by every blog.
	 *
	 * @param array<string, mixed> $state Phase-2 state: the collected files and the offset.
	 */
	private function run_phase2( array $state ): CheckRunResult {
		$files       = (array) $state['files'];
		$offset      = (int) ( $state['offset'] ?? 0 );
		$error_count = (int) ( $state['error_count'] ?? 0 );
		$first_error = $state['first_error'] ?? null;
		$findings    = array();
		$base        = rtrim( ABSPATH, '/' );
		$base_url    = rtrim( network_home_url( '/' ), '/' );
		$total       = count( $files );

		$allow = static function () {
			return true;
		};
		add_filter( 'http_request_host_is_external', $allow );

		$batch_end = min( $offset + self::HTTP_BATCH_SIZE, $total );

		// Per-directory soft-404 verdict cache for this step (the catch-all
		// behaviour is a property of the server/directory, not the file), so we
		// issue at most one control probe per distinct directory.
		$catchall_cache = array();

		// Declared before the loop: the offset to resume from is read after it.
		$i = $offset;
		for ( ; $i < $batch_end; $i++ ) {
			$abs_path  = $files[ $i ];
			$rel_path  = '/' . ltrim( (string) substr( $abs_path, strlen( $base ) ), '/' );
			$probe_url = LoopbackProbe::url( $base_url, $rel_path );
			$response  = LoopbackProbe::get( $probe_url );

			if ( is_wp_error( $response ) ) {
				// Transport failure — accessibility is UNKNOWN, not "blocked".
				// Count it so the completion step can report degraded coverage.
				++$error_count;
				if ( null === $first_error ) {
					$first_error = $response->get_error_message();
					Logger::log_warning(
						'Suspected files check: loopback GET request failed.',
						array(
							'api_url' => $probe_url,
							'error'   => $first_error,
						)
					);
				}
			} else {
				$code = wp_remote_retrieve_response_code( $response );
				// A 2xx status alone is not exposure: the server may answer with a
				// blank 200 or a stub page. Confirm the body before reporting.
				if ( $code >= 200 && $code < 300
					&& $this->is_exposed( (string) wp_remote_retrieve_body( $response ), $abs_path, $rel_path, $catchall_cache, $error_count, $first_error ) ) {
					// A `.suspected` copy is no release file and WordPress never loads it, so the policy may free it (`in_release` false); it still refuses the paths it protects.
					$flags = $this->delete_flags( DeletePolicy::relative_to_root( $abs_path ), false );
					$text  = sprintf(
						/* translators: file path */
						__( 'The file %s has the .suspected extension, meaning a security tool quarantined it, but it is still reachable from the internet. The web server is not blocking access to this file.', 'durabl' ),
						$rel_path
					);
					$text .= ! empty( $flags['can_delete'] )
						? ' ' . __( 'Delete it or configure the server to deny public access', 'durabl' )
						: ' ' . __( 'Configure the server to deny public access. Deletion is not offered for this file.', 'durabl' );

					$findings[] = $this->critical(
						CheckFinding::TYPE_SUSPECTED_FILE,
						sprintf(
							/* translators: file path */
							__( 'Quarantined file is publicly accessible: %s', 'durabl' ),
							$rel_path
						),
						$text,
						array_merge(
							array(
								'url'       => $probe_url,
								'http_code' => $code,
								'real_file' => $abs_path,
								'file'      => ltrim( $rel_path, '/' ),
							),
							$flags
						)
					);
				}
			}

			if ( null !== $this->timer && $this->timer->exceeded() ) {
				++$i; // Advance past the file just processed before saving the offset.
				break;
			}
		}

		remove_filter( 'http_request_host_is_external', $allow );

		if ( $i < $total ) {
			return new CheckRunResult(
				$findings,
				array(
					'files'       => $files,
					'offset'      => $i,
					'error_count' => $error_count,
					'first_error' => $first_error,
				)
			);
		}

		if ( $error_count > 0 ) {
			Logger::log_warning(
				'Suspected files check completed with failed loopback requests.',
				array(
					'failed'      => $error_count,
					'total'       => $total,
					'first_error' => $first_error,
				)
			);
		}

		// When half or more of the probes never produced an HTTP response, the
		// result is not trustworthy — surface the degradation to the user instead
		// of silently reporting "nothing found" (same pattern as PublicConfigCheck).
		if ( $error_count >= (int) ceil( $total / 2 ) ) {
			$findings[] = $this->low(
				CheckFinding::TYPE_CONFIG_ISSUE,
				__( 'Quarantined file exposure check could not be completed', 'durabl' ),
				sprintf(
					/* translators: 1: failed request count, 2: total request count, 3: first error message */
					__( '%1$d of %2$d HTTP requests back to this site failed (first error: %3$s). The scanner could not verify whether quarantined .suspected files are publicly accessible. This usually means the server cannot send HTTP requests to its own site URL; results for this check are incomplete.', 'durabl' ),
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

	/**
	 * Decides whether a 2xx response means the quarantined file is actually
	 * reachable.
	 *
	 * A byte match with the on-disk file is definitive — the server serves it
	 * raw. Otherwise the body is either a blank/soft-404 stub OR the output of an
	 * executed backdoor (a server running `*.php.suspected` through a legacy
	 * `AddHandler` config executes the file, so the body is its output, not its
	 * source — a strict byte match would miss the most dangerous case). We tell
	 * those apart with a soft-404 baseline probe: if a made-up sibling in the
	 * same directory is answered with a non-empty 2xx, the directory has a
	 * catch-all and the 2xx on the real path cannot be trusted.
	 *
	 * @param array<string,bool> $catchall_cache Per-directory verdict cache (by reference).
	 * @param int                $error_count    Running probe-failure tally (by reference).
	 * @param string|null        $first_error    First probe error message seen (by reference).
	 */
	private function is_exposed( string $body, string $abs_path, string $rel_path, array &$catchall_cache, int &$error_count, ?string &$first_error ): bool {
		// Served raw — the body begins with the file's bytes. Definitive.
		if ( ExposureConfirmation::confirmed( $body, ExposureConfirmation::MATCH_RAW, $abs_path ) ) {
			return true;
		}

		// Blank / whitespace-only stub — never an exposure.
		if ( '' === trim( $body ) ) {
			return false;
		}

		// Non-empty body that is not the source: an executed backdoor or a
		// soft-404 page. Trust the 2xx only when the directory has no catch-all.
		return ! $this->directory_has_catchall( $rel_path, $catchall_cache, $error_count, $first_error );
	}

	/**
	 * Probes a made-up, certainly-nonexistent sibling of $rel_path to learn
	 * whether the server returns a soft-404 (non-empty 2xx) for missing files in
	 * that directory. Cached per directory for the current step. A transport
	 * failure on the control probe is treated as "no catch-all" (fail-loud): we
	 * would rather surface a possible exposure than silently drop a backdoor. The
	 * failure is also counted into $error_count so the degraded-coverage finding
	 * (≥50% of probes failed → TYPE_CONFIG_ISSUE) reflects an unreliable catch-all
	 * verdict instead of silently trusting the fail-loud fallback.
	 *
	 * @param array<string,bool> $cache       Per-directory verdict cache (by reference).
	 * @param int                $error_count Running probe-failure tally (by reference).
	 * @param string|null        $first_error First probe error message seen (by reference).
	 */
	private function directory_has_catchall( string $rel_path, array &$cache, int &$error_count, ?string &$first_error ): bool {
		$dir = $this->parent_dir( $rel_path );
		if ( isset( $cache[ $dir ] ) ) {
			return $cache[ $dir ];
		}

		$base_url = rtrim( network_home_url( '/' ), '/' );
		$probe    = LoopbackProbe::url( $base_url, $dir . '/tm-404-probe-' . uniqid( '', true ) . '.suspected' );
		$response = LoopbackProbe::get( $probe );

		$catchall = false;
		if ( is_wp_error( $response ) ) {
			// Control probe never produced a response — the catch-all verdict is
			// UNKNOWN. Keep fail-loud (catchall stays false so a possible exposure
			// is still surfaced) but count the failure so degraded coverage shows
			// up in the completion summary rather than being silently trusted.
			++$error_count;
			if ( null === $first_error ) {
				$first_error = $response->get_error_message();
				Logger::log_warning(
					'Suspected files check: loopback catch-all control probe failed.',
					array(
						'api_url' => $probe,
						'error'   => $first_error,
					)
				);
			}
		} else {
			$code = wp_remote_retrieve_response_code( $response );
			$body = (string) wp_remote_retrieve_body( $response );
			// A non-empty 2xx for a path that cannot exist means the server serves
			// a soft-404 / landing page for everything in this directory.
			$catchall = ( $code >= 200 && $code < 300 ) && ( '' !== trim( $body ) );
		}

		$cache[ $dir ] = $catchall;
		return $catchall;
	}

	/**
	 * Returns the site-relative parent directory of $rel_path ('' for the root),
	 * normalised without a trailing slash, for building the control-probe URL.
	 */
	private function parent_dir( string $rel_path ): string {
		$dir = str_replace( '\\', '/', dirname( $rel_path ) );
		return '/' === $dir ? '' : rtrim( $dir, '/' );
	}
}
