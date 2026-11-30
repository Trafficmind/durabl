<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Scanner\Checks\FileIndexCheck;
use Durabl\Plugin\Scanner\LocalSignatureScanner;
use Durabl\Plugin\Scanner\MalwareFileScanPolicy;
use Durabl\Plugin\Scanner\MalwareSignaturesProvider;
use Durabl\Plugin\Scanner\ScanPathPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * The synchronous upload check: tests a file arriving through a WordPress
 * upload API against the local signature pool before WordPress accepts it, and
 * answers whether the upload may go on.
 *
 * Its own switch (OPTION_ENABLED, network-scoped, off unless the network
 * administrator turns it on under Scan settings → Advanced Scan Options) and
 * nothing else turns it on: background monitoring is a separate choice, neither
 * implies the other.
 *
 * Contract — the validated set. Only a file the background pipeline would
 * consider in scope is read: a path ScanPathPolicy accepts (top level,
 * content-scannable name, not excluded) with the engine switch for its class
 * on. Everything else passes untouched; this is a signature gate, not a promise
 * that any unsafe file is refused.
 *
 * Within that set it fails closed: a file is accepted only after a complete
 * pass with no match and no signature the regex engine failed to evaluate. A
 * missing platform catalogue (no full scan has fetched one yet), a read error,
 * the deadline or any exception refuses the upload. Nothing in an upload
 * contacts the platform — the catalogue comes from the cache alone, as in the
 * background worker without its remote opt-in; only turning the switch on
 * fetches one (update()).
 *
 * Size follows the background pipeline's FileIndexCheck::MAX_FILE_SIZE, with
 * one asymmetry: a non-code format past it (a video, an archive) passes
 * unread, as the worker leaves it `oversized`, while a code file past it is
 * refused — padding a script past the limit must not be a way around the gate.
 *
 * Answers are null (go on) or a fixed, translated message for the client; the
 * cause goes to the log with whitelisted keys only, never a path, a file name
 * or the matched bytes.
 */
class UploadValidationService {

	/** Wall-clock budget of one synchronous pass; past it the upload is refused. */
	public const SYNC_DEADLINE_SECONDS = 10;

	/**
	 * The switch. Network-scoped like every input of the check (catalogue,
	 * exclusions, engine switches) and born there, so it has no per-blog row to
	 * copy up; read on upload requests only, so it is not primed either.
	 */
	public const OPTION_ENABLED = DURABL_PREFIX . 'upload_validation';

	public const DEFAULT_ENABLED = false;

	/**
	 * Names of the files status() places in the current upload directory to ask
	 * whether an upload there would be checked at all — a script, and an image
	 * standing for every non-code format, which has its own switch. Never
	 * written: only the paths are classified.
	 */
	private const COVERAGE_PROBE          = 'durabl-upload-probe.js';
	private const NON_CODE_COVERAGE_PROBE = 'durabl-upload-probe.jpg';

	/**
	 * Refusal reasons that repeat on every attempt with the same file — a retry
	 * cannot help, so their message does not invite one. `deadline` is not one:
	 * the budget is wall-clock time, so the same file can pass on a less loaded
	 * server.
	 */
	private const DETERMINISTIC_REASONS = array(
		'pcre_error' => true,
		'oversized'  => true,
	);

	/** @var ScanPathPolicy */
	private $policy;
	/** @var LocalSignatureScanner */
	private $scanner;
	/** @var MalwareSignaturesProvider */
	private $signatures;
	/** @var MalwareFileScanPolicy */
	private $file_policy;
	/** @var FileChangeTrackingService */
	private $tracking;

	/**
	 * MD5s of the bytes this request has scanned and accepted. Request-local and
	 * never persisted: it is what lets the backstop trust a prefilter verdict for
	 * exactly the bytes that verdict was about, and nothing else.
	 *
	 * @var array<string,true>
	 */
	private $verified = array();

	/**
	 * The merged pool, read once per request: the catalogue option is the
	 * largest value the plugin stores, and every check would decode it again.
	 *
	 * @var array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}>|null
	 */
	private $pool;

	public function __construct(
		ScanPathPolicy $policy,
		LocalSignatureScanner $scanner,
		MalwareSignaturesProvider $signatures,
		MalwareFileScanPolicy $file_policy,
		FileChangeTrackingService $tracking
	) {
		$this->policy      = $policy;
		$this->scanner     = $scanner;
		$this->signatures  = $signatures;
		$this->file_policy = $file_policy;
		$this->tracking    = $tracking;
	}

	/** Whether the upload check is on (one option read; off by default). */
	public static function enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_ENABLED, self::DEFAULT_ENABLED );
	}

	/** Turns the upload check on or off for the network. */
	public static function set_enabled( bool $enabled ): void {
		NetworkOptions::update( self::OPTION_ENABLED, $enabled ? 1 : 0, false );
	}

	/**
	 * What the settings screen shows beside the switch: whether it is on, whether
	 * a platform catalogue is cached (without one every file in the validated set
	 * is refused), whether a script uploaded now would be checked at all — it is
	 * not when the upload directory lies outside the install root (a Bedrock
	 * layout), is excluded from the scan, or file-content scanning is off — and
	 * whether images, media and archives would be, which needs the non-code
	 * switch (off by default) on top of that.
	 *
	 * @return array{enabled:bool,catalogue_ready:bool,covers_uploads:bool,covers_non_code:bool}
	 */
	public function status(): array {
		$dir = wp_upload_dir( null, false )['path'];
		return array(
			'enabled'         => self::enabled(),
			'catalogue_ready' => ! empty( $this->signatures->cached_file_signatures() ),
			'covers_uploads'  => $this->in_scope( $dir . '/' . self::COVERAGE_PROBE ),
			'covers_non_code' => $this->in_scope( $dir . '/' . self::NON_CODE_COVERAGE_PROBE ),
		);
	}

	/**
	 * Turns the check on or off and answers status(). Turning it on fetches the
	 * platform catalogue when none is cached yet (the same unauthenticated,
	 * conditional download a scan makes), so the gate does not start by refusing
	 * every script until the first full scan; a failed fetch leaves
	 * `catalogue_ready` false for the screen to report.
	 *
	 * @return array{enabled:bool,catalogue_ready:bool,covers_uploads:bool,covers_non_code:bool}
	 */
	public function update( bool $enabled ): array {
		self::set_enabled( $enabled );
		if ( $enabled && empty( $this->signatures->cached_file_signatures() ) ) {
			try {
				$this->signatures->file_signatures();
			} catch ( \Throwable $e ) {
				self::log(
					array(
						'reason'    => 'not_ready',
						'exception' => get_class( $e ),
					),
					'Upload validation: the malware signatures could not be fetched.'
				);
			}
		}
		return $this->status();
	}

	/**
	 * Wires the gates to a lazily resolved instance, one per request.
	 *
	 * The prefilters run last (`PHP_INT_MAX`): they check the bytes every other
	 * prefilter left behind — the ones core is about to move — and leave alone an
	 * upload an earlier one already refused. The backstop on `wp_handle_upload`
	 * runs first (`PHP_INT_MIN`): it decides on the stored file before TM-2758
	 * queues it (priority 10) and before any later filter processes it. Other PHP
	 * code in the process is trusted — a hook cannot bound what it does after the
	 * gate has spoken; TM-2758 sees such changes afterwards.
	 *
	 * Nothing is resolved while the gate is off; a failure to build the service
	 * refuses the upload, since a gate that is on but could not look is not a
	 * pass.
	 *
	 * @param callable():self $resolve
	 */
	public static function register_hooks( callable $resolve ): void {
		$instance = null;
		$service  = static function () use ( $resolve, &$instance ): self {
			if ( null === $instance ) {
				$instance = $resolve();
			}
			return $instance;
		};

		$prefilter = static function ( $file, string $action ) use ( $service ) {
			if ( ! is_array( $file ) || ! self::enabled() ) {
				return $file;
			}
			try {
				return $service()->filter_prefilter( $file, $action );
			} catch ( \Throwable $e ) {
				self::log(
					array(
						'reason'    => 'failed',
						'exception' => get_class( $e ),
					)
				);
				$file['error'] = self::message( 'failed' );
				return $file;
			}
		};

		add_filter(
			'wp_handle_upload_prefilter',
			static function ( $file ) use ( $prefilter ) {
				return $prefilter( $file, 'wp_handle_upload' );
			},
			PHP_INT_MAX
		);
		add_filter(
			'wp_handle_sideload_prefilter',
			static function ( $file ) use ( $prefilter ) {
				return $prefilter( $file, 'wp_handle_sideload' );
			},
			PHP_INT_MAX
		);
		add_filter(
			'wp_upload_bits',
			static function ( $data ) use ( $service ) {
				if ( ! is_array( $data ) || ! self::enabled() ) {
					return $data;
				}
				try {
					return $service()->filter_upload_bits( $data );
				} catch ( \Throwable $e ) {
					self::log(
						array(
							'kind'      => 'bits',
							'reason'    => 'failed',
							'exception' => get_class( $e ),
						)
					);
					return self::message( 'failed' );
				}
			},
			PHP_INT_MAX
		);
		add_filter(
			'wp_handle_upload',
			static function ( $upload ) use ( $service ) {
				if ( ! is_array( $upload ) || ! empty( $upload['error'] ) || empty( $upload['file'] ) || ! self::enabled() ) {
					return $upload;
				}
				try {
					return $service()->filter_stored( $upload );
				} catch ( \Throwable $e ) {
					// The service could not be built, so there is no queue to hand
					// a leftover to; the deletion is still verified and logged.
					self::log(
						array(
							'kind'      => 'stored',
							'reason'    => 'failed',
							'exception' => get_class( $e ),
						)
					);
					self::delete_refused( (string) $upload['file'] );
					return array( 'error' => self::message( 'failed' ) );
				}
			},
			PHP_INT_MIN
		);
	}

	/**
	 * The `{$action}_prefilter` gate: checks the temp file before
	 * _wp_handle_upload() moves it, and refuses through the one channel core
	 * honours there — a non-numeric `error`, which stops the upload before the
	 * file reaches the uploads directory.
	 *
	 * A file core is about to reject anyway (an upload error already set, a temp
	 * path that is not a readable regular file or, for a form upload, not an
	 * uploaded one) is left to core's own tests and never read.
	 *
	 * @param array<string,mixed> $file   A `$_FILES`-shaped element.
	 * @param string              $action `wp_handle_upload` or `wp_handle_sideload`.
	 * @return array<string,mixed>
	 */
	public function filter_prefilter( array $file, string $action ): array {
		if ( ! empty( $file['error'] ) ) {
			return $file;
		}
		$tmp = (string) ( $file['tmp_name'] ?? '' );
		if ( '' === $tmp || ! is_file( $tmp ) || ! is_readable( $tmp ) ) {
			return $file;
		}
		if ( 'wp_handle_upload' === $action && ! is_uploaded_file( $tmp ) ) {
			return $file;
		}

		// Where core will store it: the scope is decided by that path, the bytes
		// are read from the temp file. `false` keeps wp_upload_dir() from creating
		// anything; an `upload_dir` filter the caller added (fonts) still applies.
		$logical = wp_upload_dir( null, false )['path'] . '/' . sanitize_file_name( (string) ( $file['name'] ?? '' ) );
		$message = $this->check_file( $logical, $tmp, 'wp_handle_upload' === $action ? 'upload' : 'sideload' );
		if ( null !== $message ) {
			$file['error'] = $message;
		}
		return $file;
	}

	/**
	 * The `wp_upload_bits` gate (XML-RPC media, plugins writing bytes): checks
	 * the bytes before anything is written.
	 *
	 * Core reads only a **non-array** return as an error and then writes the
	 * original `$bits`, never the filtered array — so the refusal must be the
	 * message string itself; an array carrying `error` would be ignored and the
	 * file written.
	 *
	 * @param array<string,mixed> $data `{name, bits, time}` as core passes it.
	 * @return array<string,mixed>|string The data unchanged, or the refusal message.
	 */
	public function filter_upload_bits( array $data ) {
		$logical = wp_upload_dir( $data['time'] ?? null, false )['path'] . '/' . sanitize_file_name( (string) ( $data['name'] ?? '' ) );
		$message = $this->check_bytes( $logical, (string) ( $data['bits'] ?? '' ), 'bits' );
		return $message ?? $data;
	}

	/**
	 * The backstop on the `wp_handle_upload` filter: the file is already at its
	 * final, public path. It decides only what the prefilter could not — an
	 * upload whose prefilter never ran (a custom `$overrides['action']` fires
	 * `"{custom}_prefilter"`), bytes that changed after the prefilter accepted
	 * them, or a name core corrected into the validated set. Bytes this request
	 * already accepted are trusted by their MD5 alone.
	 *
	 * A refusal deletes the stored file and returns `error`, which every core
	 * caller testing `isset( $result['error'] )` reports as a failed upload and
	 * TM-2758 does not queue. Weaker than the prefilter by construction: the file
	 * was reachable while it was checked, and the delete can fail — then the
	 * upload is still reported as failed, the file is made unreadable where its
	 * mode can still be changed, the failure is logged as an error and the path
	 * is handed to TM-2758. That hand-off becomes a finding only while background
	 * monitoring is on (its worker does not run otherwise); with monitoring off,
	 * the error line is the only record of the leftover.
	 *
	 * @param array<string,mixed> $upload `{file, url, type}` as core passes it.
	 * @return array<string,mixed>
	 */
	public function filter_stored( array $upload ): array {
		$path = (string) $upload['file'];
		try {
			$message = $this->check_stored( $path );
		} catch ( \Throwable $e ) {
			$message = $this->refuse( 'stored', 'failed', array( 'exception' => get_class( $e ) ) );
		}
		if ( null === $message ) {
			return $upload;
		}

		if ( ! self::delete_refused( $path ) ) {
			try {
				$this->tracking->track_files( array( $path ) );
			} catch ( \Throwable $e ) {
				self::log(
					array(
						'kind'      => 'stored',
						'reason'    => 'failed',
						'exception' => get_class( $e ),
					)
				);
			}
		}
		return array( 'error' => $message );
	}

	/**
	 * The backstop's decision on a stored file, before any deletion: null when
	 * there is nothing to decide here, otherwise the client message.
	 */
	private function check_stored( string $path ): ?string {
		if ( ! is_file( $path ) || ! $this->in_scope( $path ) ) {
			// Not on this disk (a pre_move_uploaded_file handler stored it
			// elsewhere), or outside the validated set under its final name.
			return null;
		}
		clearstatcache( true, $path );
		$size = (int) filesize( $path );
		if ( $size > FileIndexCheck::MAX_FILE_SIZE ) {
			// Decided without hashing a file that may be gigabytes long.
			return $this->oversized( $path, $size, 'stored' );
		}
		$md5 = (string) md5_file( $path );
		if ( '' !== $md5 && isset( $this->verified[ $md5 ] ) ) {
			return null;
		}
		return $this->check_file( $path, $path, 'stored' );
	}

	/**
	 * Deletes a refused stored file and verifies it is gone. Every backstop
	 * refusal goes through here, so a failed deletion is always logged at error
	 * level; false tells the caller the file is still at its public path.
	 *
	 * A file that survives the delete is contained by `chmod( 0 )`: an unlink
	 * usually fails on the directory's permissions, which a mode change does not
	 * need — only ownership of the file this request has just written. Mode 000
	 * keeps it from being served or executed by any process not running as root.
	 * It is deliberately not renamed: a rename needs the same directory
	 * permission the unlink lacked, and an appended suffix stays executable under
	 * Apache's `AddHandler … .php`, which matches any extension segment. The log
	 * line carries both outcomes, so it says whether the file is still reachable.
	 */
	private static function delete_refused( string $path ): bool {
		wp_delete_file( $path );
		clearstatcache( true, $path );
		if ( ! file_exists( $path ) ) {
			return true;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Best-effort containment of a file that could not be deleted; WP_Filesystem may need credentials an upload request does not have.
		$changed = @chmod( $path, 0 );
		clearstatcache( true, $path );
		$perms = fileperms( $path );
		self::log(
			array(
				'kind'      => 'stored',
				'reason'    => 'delete_failed',
				// Read back rather than trusted from chmod()'s return value.
				'contained' => $changed && false !== $perms && 0 === ( $perms & 0777 ),
			),
			'Upload validation: a refused file could not be deleted.',
			'error'
		);
		return false;
	}

	/**
	 * Checks a file on disk.
	 *
	 * @param string $logical_abs Path that decides the scope: where the file is or will be stored.
	 * @param string $real        Path whose bytes are read (a temp file before the move).
	 * @param string $kind        Entry point, for the log (`upload`, `sideload`, `stored`).
	 * @return string|null Null to let the upload go on, otherwise the client message.
	 */
	public function check_file( string $logical_abs, string $real, string $kind ): ?string {
		if ( ! self::enabled() ) {
			return null;
		}
		try {
			if ( ! $this->in_scope( $logical_abs ) ) {
				return null;
			}
			clearstatcache( true, $real );
			$size = (int) filesize( $real );
			if ( $size > FileIndexCheck::MAX_FILE_SIZE ) {
				return $this->oversized( $logical_abs, $size, $kind );
			}
			$pool = $this->pool();
			if ( null === $pool ) {
				return $this->refuse( $kind, 'not_ready' );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming read of the uploaded file; WP_Filesystem has no stream API.
			$handle = fopen( $real, 'rb' );
			if ( false === $handle ) {
				return $this->refuse( $kind, 'failed', array( 'size' => $size ) );
			}
			try {
				$scan = $this->scanner->scan_stream( $handle, $pool, $size, $this->deadline(), $logical_abs );
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs the fopen above.
				fclose( $handle );
			}
			return $this->verdict( $scan, $kind, $size, (string) $scan['md5'] );
		} catch ( \Throwable $e ) {
			return $this->refuse( $kind, 'failed', array( 'exception' => get_class( $e ) ) );
		}
	}

	/**
	 * Checks bytes about to be written (wp_upload_bits()).
	 *
	 * @param string $logical_abs Path the bytes will be stored under.
	 * @return string|null Null to let the write go on, otherwise the client message.
	 */
	public function check_bytes( string $logical_abs, string $bytes, string $kind ): ?string {
		if ( ! self::enabled() ) {
			return null;
		}
		try {
			if ( ! $this->in_scope( $logical_abs ) ) {
				return null;
			}
			if ( strlen( $bytes ) > FileIndexCheck::MAX_FILE_SIZE ) {
				return $this->oversized( $logical_abs, strlen( $bytes ), $kind );
			}
			$pool = $this->pool();
			if ( null === $pool ) {
				return $this->refuse( $kind, 'not_ready' );
			}
			$scan              = $this->scanner->scan_bytes( $bytes, $pool, $this->deadline(), $logical_abs );
			$scan['timed_out'] = ! $scan['complete'];
			return $this->verdict( $scan, $kind, strlen( $bytes ), md5( $bytes ) );
		} catch ( \Throwable $e ) {
			return $this->refuse( $kind, 'failed', array( 'exception' => get_class( $e ) ) );
		}
	}

	/**
	 * The validated set: the path the background pipeline would monitor, with
	 * the engine switch for its class on — the same
	 * MalwareFileScanPolicy::signature_scan_enabled_for() TargetedScanService
	 * asks for a file that is not a modified component file.
	 */
	private function in_scope( string $logical_abs ): bool {
		$rel = $this->policy->rel_from_abs( $logical_abs );
		if ( null === $rel || ! $this->policy->validate_logical( $rel )['ok'] ) {
			return false;
		}
		return $this->file_policy->signature_scan_enabled_for( $logical_abs );
	}

	/**
	 * A file in the validated set past FileIndexCheck::MAX_FILE_SIZE. A non-code
	 * format passes unread, as the background worker leaves it `oversized`; a
	 * code file is refused, since a script has no legitimate reason to be that
	 * large and padding it past the limit would otherwise walk around the gate.
	 */
	private function oversized( string $logical_abs, int $size, string $kind ): ?string {
		$ext = strtolower( (string) pathinfo( $logical_abs, PATHINFO_EXTENSION ) );
		if ( isset( FileIndexCheck::NON_CODE_EXTENSIONS[ $ext ] ) ) {
			self::log(
				array(
					'kind'   => $kind,
					'reason' => 'oversized',
					'size'   => $size,
				),
				'Upload validation passed a file larger than the scan size limit unread.',
				'info'
			);
			return null;
		}
		return $this->refuse( $kind, 'oversized', array( 'size' => $size ) );
	}

	/**
	 * The merged pool from the cache, or null when the platform catalogue has
	 * never been cached: operator patterns alone are a supplement, not an
	 * engine the gate may accept a file on.
	 *
	 * @return array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}>|null
	 */
	private function pool(): ?array {
		if ( null === $this->pool && ! empty( $this->signatures->cached_file_signatures() ) ) {
			$this->pool = $this->scanner->signatures( false );
		}
		return $this->pool;
	}

	private function deadline(): float {
		return microtime( true ) + self::SYNC_DEADLINE_SECONDS;
	}

	/**
	 * Maps one scanner result to the answer. A match outranks an incomplete
	 * pass or an unevaluated signature; neither of those is ever a pass. An
	 * accepted pass records the MD5 of the bytes it covered.
	 *
	 * @param array<string,mixed> $scan
	 */
	private function verdict( array $scan, string $kind, int $size, string $md5 ): ?string {
		if ( is_array( $scan['match'] ?? null ) ) {
			return $this->refuse(
				$kind,
				'unsafe',
				array(
					'id'       => (string) ( $scan['match']['id'] ?? '' ),
					'severity' => (string) ( $scan['match']['severity'] ?? '' ),
					'size'     => $size,
				)
			);
		}
		if ( empty( $scan['complete'] ) ) {
			return $this->refuse( $kind, empty( $scan['timed_out'] ) ? 'failed' : 'deadline', array( 'size' => $size ) );
		}
		if ( null !== ( $scan['pcre_error'] ?? null ) ) {
			// At error level: the fault is the signature, not the file — it is the
			// operator's pattern or the catalogue that needs fixing, and the id says
			// which. Every later upload it fails on is refused the same way.
			return $this->refuse(
				$kind,
				'pcre_error',
				array(
					'id'   => (string) $scan['pcre_error'],
					'size' => $size,
				),
				'error'
			);
		}
		if ( '' !== $md5 ) {
			$this->verified[ $md5 ] = true;
		}
		return null;
	}

	/**
	 * Logs the refusal and returns the client message for it.
	 *
	 * @param array<string,mixed> $context Whitelisted Logger keys only.
	 */
	private function refuse( string $kind, string $reason, array $context = array(), string $level = 'warning' ): string {
		self::log(
			array_merge(
				array(
					'kind'   => $kind,
					'reason' => $reason,
				),
				$context
			),
			'Upload validation refused a file.',
			$level
		);
		return self::message( $reason );
	}

	/**
	 * Best effort: a refusal must stand even when it cannot be logged, and an
	 * exception from the logger must never escape into the upload request.
	 *
	 * @param array<string,mixed> $context Whitelisted Logger keys only.
	 */
	private static function log( array $context, string $message = 'Upload validation refused a file.', string $level = 'warning' ): void {
		try {
			if ( 'error' === $level ) {
				Logger::log_error( $message, $context );
			} elseif ( 'info' === $level ) {
				Logger::log_info( $message, $context );
			} else {
				Logger::log_warning( $message, $context );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * The client message for a refusal: one for a signature match, one for a
	 * check that cannot complete on this file whatever the attempt (too large, a
	 * signature the regex engine could not evaluate), and one for a check that
	 * may complete later (no catalogue yet, a read error, the time budget).
	 * Fixed text — no name, path or signature.
	 */
	private static function message( string $reason ): string {
		if ( 'unsafe' === $reason ) {
			return __( 'This file was not uploaded because it matches a known malware signature', 'durabl' );
		}
		if ( isset( self::DETERMINISTIC_REASONS[ $reason ] ) ) {
			return __( 'This file could not be fully checked for malware, so it was not uploaded. Uploading it again will not help; contact the site administrator.', 'durabl' );
		}
		return __( 'This file could not be checked for malware, so it was not uploaded. Please try again later.', 'durabl' );
	}
}
