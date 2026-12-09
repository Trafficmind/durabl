<?php

namespace Durabl\Plugin\Logging;

use FilesystemIterator;
use SplFileInfo;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Append-only JSON-lines logger with one file per day,
 * warning/error/fatal (SHIPPABLE_CHANNELS) share a single merged file under
 * the `shippable` dir:
 *
 *   {wp-content}/durabl/logs-<hex>/shippable/{YYYY-MM}/{YYYY-MM-DD}.log
 *
 * info/debug keep their own per-channel dir instead, since they're never
 * shipped:
 *
 *   {wp-content}/durabl/logs-<hex>/{channel}/{YYYY-MM}/{YYYY-MM-DD}.log
 *
 * The tree's name is random ({@see LogsDirectory}), so no file sits at a
 * guessable URL on a server that ignores `.htaccess`.
 *
 * Each line is a single JSON object of shape:
 *
 *   { "timestamp": "2026-05-22 14:30:01", "level": "error",
 *     "message": "...", "data": { ... } }
 *
 * The `data` key is omitted when the caller passes no payload. `level` mirrors
 * the channel, which is what makes merging warning/error/fatal into one file
 * safe — a line is self-describing without its path.
 *
 * Channels are fixed (info, error, warning, debug, fatal); the file rotates by
 * calendar day automatically via current_time( 'Y-m-d' ). In production only
 * warning/error/fatal are persisted — info/debug are verbose-only (gated by
 * {@see self::verbose_enabled()}) and never shipped; SHIPPABLE_CHANNELS is the
 * authoritative list of what the shipping pipeline reads.
 */
class Logger {
	protected const CHANNEL_INFO    = 'info';
	protected const CHANNEL_ERROR   = 'error';
	protected const CHANNEL_WARNING = 'warning';
	protected const CHANNEL_DEBUG   = 'debug';
	protected const CHANNEL_FATAL   = 'fatal';

	/**
	 * Channels persisted in production and read by the log-shipping pipeline.
	 * info/debug are deliberately excluded — they are verbose-only and never
	 * leave the site.
	 */
	public const SHIPPABLE_CHANNELS = array(
		self::CHANNEL_WARNING,
		self::CHANNEL_ERROR,
		self::CHANNEL_FATAL,
	);

	/** Directory the merged shippable-channel file lives under (see channel_dir()). */
	public const SHIPPABLE_DIR = 'shippable';

	/**
	 * Severities considered fatal for the shutdown handler. Each PHP error
	 * constant is a distinct power of two, so the bitmask correctly tests
	 * the single value returned by error_get_last().
	 */
	private const FATAL_TYPES = E_ERROR
		| E_PARSE
		| E_CORE_ERROR
		| E_COMPILE_ERROR
		| E_USER_ERROR
		| E_RECOVERABLE_ERROR;

	/**
	 * Resolve the absolute path of today's log file for the given channel,
	 * creating the directory hierarchy if it does not yet exist.
	 *
	 * Returns false when the directory cannot be created so write() can fall
	 * back to the system error log rather than silently dropping the entry.
	 *
	 * @param string $channel One of the CHANNEL_* constants.
	 * @return string|false Absolute filesystem path to the day's log file, or false on FS error.
	 */
	private static function log_path( string $channel ) {
		// UTC ($gmt = true) so the file's date bucket shares the basis of the
		// per-entry timestamp and the rest of the plugin's stored times.
		$now      = current_time( 'Y-m-d', true );
		$date_dir = substr( $now, 0, 7 );
		$dir      = self::channel_dir( $channel ) . $date_dir . '/';

		// A name the option did not keep is one nothing ships or reclaims; see
		// LogsDirectory::persisted(). write() falls back to the system error log.
		if ( ! LogsDirectory::persisted() ) {
			return false;
		}

		if ( ! is_dir( $dir ) ) {
			PrivateStorage::ensure_dir( LogsDirectory::name() );
			if ( ! wp_mkdir_p( $dir ) ) {
				return false;
			}
		}

		return $dir . $now . '.log';
	}

	private static function channel_dir( string $channel ): string {
		if ( in_array( $channel, self::SHIPPABLE_CHANNELS, true ) ) {
			return static::logs_root() . '/' . self::SHIPPABLE_DIR . '/';
		}
		return static::logs_root() . '/' . $channel . '/';
	}

	/**
	 * Build a single JSON-encoded log entry. The `data` key is omitted when
	 * the payload is empty so simple messages stay short. Returns false when
	 * JSON encoding fails (e.g. unserializable value in $data).
	 *
	 * @param string              $level   Channel/level name (CHANNEL_* value).
	 * @param string              $message Human-readable message.
	 * @param array<string,mixed> $data    Structured context attached to the entry.
	 * @return string|false JSON-encoded line (without trailing newline), or false on failure.
	 */
	private static function prepare_json( string $level, string $message, array $data = array() ) {
		$entry = array(
			// UTC ($gmt = true) to match the plugin's DB tables — the panel
			// aggregates logs across sites, so a single basis is required.
			'timestamp' => current_time( 'mysql', true ),
			'level'     => $level,
			'message'   => $message,
		);

		if ( ! empty( $data ) ) {
			$entry['data'] = $data;
		}

		// PHP 7.1 has no JSON_INVALID_UTF8_SUBSTITUTE. There an invalid byte fails the
		// first encode, and wp_json_encode() repeats it over its own UTF-8 sanity check,
		// which converts the bytes instead (`_wp_json_sanity_check()`), so the line is
		// still written.
		return wp_json_encode(
			$entry,
			JSON_UNESCAPED_UNICODE |
			JSON_UNESCAPED_SLASHES |
			( defined( 'JSON_INVALID_UTF8_SUBSTITUTE' ) ? JSON_INVALID_UTF8_SUBSTITUTE : 0 ) // phpcs:ignore PHPCompatibility.Constants.NewConstants.json_invalid_utf8_substituteFound -- read only where defined().
		);
	}

	/**
	 * Encode and append one log entry to the channel's day file. Falls back
	 * to native error_log() when JSON encoding fails so the message is never
	 * silently lost.
	 *
	 * @param string              $channel One of the CHANNEL_* constants.
	 * @param string              $message Human-readable message.
	 * @param array<string,mixed> $data    Optional structured context.
	 */
	private static function write( string $channel, string $message, array $data ): void {
		[ $message, $data ] = LogSanitizer::sanitize( $message, $data );
		$json               = self::prepare_json( $channel, $message, $data );
		// Not even the path once uninstall removed the tree in this request: resolving it
		// mints and stores a new directory name, and the write would recreate the tree.
		$path = PrivateStorage::purged() ? false : self::log_path( $channel );

		if ( false === $json || false === $path ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Durabl [' . $channel . ']: ' . $message );
			return;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( $json . "\n", 3, $path );
	}

	/**
	 * Collision-resistant random token that makes a rotated outbox filename
	 * unique (see {@see self::rotate_into()}), so a same-day re-rotation never
	 * overwrites a batch still queued for delivery. Falls back to uniqid() in
	 * the unlikely event the CSPRNG is unavailable.
	 */
	private static function random_token(): string {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $e ) {
			return str_replace( '.', '', uniqid( '', true ) );
		}
	}

	/**
	 * Whether verbose (info/debug) logging is persisted. Follows WP_DEBUG: off in
	 * production, on in development. Protected so tests can force it via a
	 * subclass.
	 */
	protected static function verbose_enabled(): bool {
		return defined( 'WP_DEBUG' ) && WP_DEBUG;
	}

	/**
	 * Append an informational entry to the `info` channel. No-op unless verbose
	 * logging is enabled — info is dev-only and never persisted in production.
	 *
	 * @param string              $message Human-readable message.
	 * @param array<string,mixed> $data    Optional structured context.
	 */
	public static function log_info( string $message, array $data = array() ): void {
		if ( ! static::verbose_enabled() ) {
			return;
		}
		self::write( static::CHANNEL_INFO, $message, $data );
	}

	/**
	 * Append an error entry to the `error` channel. Use for unexpected
	 * failures the operator should review.
	 *
	 * @param string              $message Human-readable message.
	 * @param array<string,mixed> $data    Optional structured context.
	 */
	public static function log_error( string $message, array $data = array() ): void {
		self::write( static::CHANNEL_ERROR, $message, $data );
	}

	/**
	 * Append a debug entry to the `debug` channel. Intended for development
	 * and incident investigation; verbose payloads are acceptable here. No-op
	 * unless verbose logging is enabled — debug is dev-only and never persisted
	 * in production.
	 *
	 * @param string              $message Human-readable message.
	 * @param array<string,mixed> $data    Optional structured context.
	 */
	public static function log_debug( string $message, array $data = array() ): void {
		if ( ! static::verbose_enabled() ) {
			return;
		}
		self::write( static::CHANNEL_DEBUG, $message, $data );
	}

	/**
	 * Append a warning entry to the `warning` channel. Use for recoverable
	 * conditions worth attention but not full errors.
	 *
	 * @param string              $message Human-readable message.
	 * @param array<string,mixed> $data    Optional structured context.
	 */
	public static function log_warning( string $message, array $data = array() ): void {
		self::write( static::CHANNEL_WARNING, $message, $data );
	}

	/**
	 * Append a fatal entry to the `fatal` channel. Normally invoked by the
	 * shutdown handler, but exposed for callers that want to record a fatal
	 * condition explicitly.
	 *
	 * @param string              $message Human-readable message.
	 * @param array<string,mixed> $data    Optional structured context.
	 */
	public static function log_fatal( string $message, array $data = array() ): void {
		self::write( static::CHANNEL_FATAL, $message, $data );
	}

	/**
	 * Register the shutdown handler that captures uncaught fatal errors
	 * (E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR,
	 * E_RECOVERABLE_ERROR) and routes the plugin's own to the `fatal` channel,
	 * stack-trace arguments removed ({@see Redactor::strip_trace_args()}).
	 *
	 * Safe to call multiple times — PHP keeps each registered callback in
	 * its own shutdown slot, so the worst case is duplicate log lines.
	 * Call once during plugin bootstrap.
	 */
	public static function register_shutdown_handler(): void {
		register_shutdown_function( array( static::class, 'handle_shutdown' ) );
	}

	/**
	 * Shutdown callback. Public only so PHP's shutdown machinery can invoke
	 * it via the callable registered in register_shutdown_handler();
	 * application code should call log_fatal() directly instead.
	 *
	 * @internal
	 */
	public static function handle_shutdown(): void {
		$error = error_get_last();
		if ( null === $error ) {
			return;
		}
		if ( 0 === ( $error['type'] & self::FATAL_TYPES ) ) {
			return;
		}
		// The fatal channel ships to the panel, and another plugin's or the theme's
		// failure is neither ours to report nor ours to send: PHP's own log has it.
		if ( ! self::is_own_error( $error['file'], $error['message'] ) ) {
			return;
		}

		$context = self::request_context();

		// current_time() and wp_mkdir_p() may not be defined if the fatal fired
		// before WordPress finished loading. Fall back to native error_log() so
		// the original error is never silently lost.
		if ( ! function_exists( 'current_time' ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log(
				'Durabl fatal: ' . Redactor::redact_text( $error['message'] )
				. ' in ' . $error['file'] . ':' . $error['line']
				. ' [' . ( $context['method'] ?? '' ) . ' ' . ( $context['url'] ?? '' ) . ']'
			);
			return;
		}

		static::log_fatal(
			$error['message'],
			array_merge(
				array(
					'type' => self::severity_name( $error['type'] ),
					'file' => $error['file'],
					'line' => $error['line'],
				),
				$context
			)
		);
	}

	/**
	 * Whether a fatal is the plugin's own: raised in its files, with one of its files on
	 * the stack trace PHP wrote into an uncaught exception's message, or raised while
	 * the request was the plugin's own work. A timeout or an exhausted memory limit
	 * carries no trace and is raised in whatever file was running — core's, as often as
	 * not — so for those the request is the only attribution there is.
	 */
	private static function is_own_error( string $file, string $message ): bool {
		$root = str_replace( '\\', '/', dirname( __DIR__, 2 ) ) . '/';

		return 0 === strpos( str_replace( '\\', '/', $file ), $root )
			|| false !== strpos( str_replace( '\\', '/', $message ), $root )
			|| self::is_own_request();
	}

	/**
	 * Whether the request was the plugin's own work: a `durabl_` hook running (a cron
	 * event among them), a REST route under `durabl/v1`, or a `durabl_` admin-ajax action. Read straight from the
	 * request and WordPress's own state, for the reason {@see self::request_context()}
	 * gives.
	 */
	private static function is_own_request(): bool {
		$prefix = DURABL_PREFIX;

		// The hooks still running when the fatal stopped the request — a cron event is
		// one. Read from the global rather than through doing_action(), which a fatal
		// before plugin.php loaded would leave undefined.
		global $wp_current_filter;
		foreach ( (array) $wp_current_filter as $hook ) {
			if ( is_string( $hook ) && 0 === strpos( $hook, $prefix ) ) {
				return true;
			}
		}

		// Each value is read with its control characters removed, through PHP's filter rather
		// than WordPress's sanitizers, for the reason request_context() gives.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? (string) filter_var( wp_unslash( $_REQUEST['action'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW ) : '';
		$script = isset( $_SERVER['SCRIPT_NAME'] ) && is_string( $_SERVER['SCRIPT_NAME'] ) ? (string) filter_var( wp_unslash( $_SERVER['SCRIPT_NAME'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW ) : '';
		$route  = isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ? (string) filter_var( wp_unslash( $_GET['rest_route'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? (string) filter_var( wp_unslash( $_SERVER['REQUEST_URI'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing

		if ( 0 === strpos( $action, $prefix ) && 'admin-ajax.php' === basename( $script ) ) {
			return true;
		}
		if ( 0 === strpos( ltrim( $route, '/' ), 'durabl/v1' ) ) {
			return true;
		}

		return false !== strpos( (string) substr( $uri, 0, strcspn( $uri, '?#' ) ), '/durabl/v1/' );
	}

	/**
	 * Which request the fatal happened on. Without it the entry says what broke but not
	 * what was being served: the same `TypeError` reads identically for a page render and
	 * for a proxied static asset, and nothing joins this file to the DB request log.
	 *
	 * Read straight from `$_SERVER` — this runs during shutdown, possibly before WordPress
	 * finished loading. The query string is dropped here rather than in
	 * {@see LogSanitizer::remove_query()}, because the caller's fallback branch writes
	 * `url` to PHP's error log without passing the sanitizer.
	 *
	 * @return array{url?:string,method?:string,status?:int}
	 */
	private static function request_context(): array {
		$context = array();

		// Cleaned without WordPress's sanitizers: they run filters, i.e. third-party code,
		// inside the fatal handler, where a second failure loses the entry. PHP's filter
		// removes the control characters below 0x20; DEL is removed after it. wp_unslash()
		// runs no filter.
		if ( isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ) {
			$url            = str_replace( "\x7F", '', (string) filter_var( wp_unslash( $_SERVER['REQUEST_URI'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW ) );
			$context['url'] = (string) substr( $url, 0, strcspn( $url, '?#' ) );
		}

		if ( isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ) {
			$method            = (string) filter_var( wp_unslash( $_SERVER['REQUEST_METHOD'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW );
			$context['method'] = strtoupper( (string) substr( (string) preg_replace( '/[^A-Za-z]/', '', $method ), 0, 10 ) );
		}

		// What the client actually got: usually the 500 core's handler set, but a response
		// already sent — a static asset streamed to completion before shutdown — still
		// reads 200, which says whether the visitor saw the failure at all.
		$status = function_exists( 'http_response_code' ) ? http_response_code() : false;
		if ( is_int( $status ) && $status > 0 ) {
			$context['status'] = $status;
		}

		return $context;
	}

	/** Absolute path to the logs tree root: {wp-content}/durabl/logs-<hex> ({@see LogsDirectory}). */
	public static function logs_root(): string {
		return LogsDirectory::root();
	}

	/**
	 * Atomically move every shippable `.log` file into $dest_dir and return the
	 * new paths. Each destination name is `{date}-{token}.log` so it never
	 * collides — including a same-day re-run where today's file has been
	 * recreated by ongoing writes. The rename leaves writers (which open by path
	 * with FILE_APPEND) to create a fresh day file on their next entry, so no
	 * line is lost in the seam.
	 *
	 * @return string[] Destination paths of the files that moved.
	 */
	public static function rotate_into( string $dest_dir ): array {
		if ( ! is_dir( $dest_dir ) ) {
			wp_mkdir_p( $dest_dir );
		}

		$moved = array();
		foreach ( self::shippable_files() as $src ) {
			$dest = rtrim( $dest_dir, '/' ) . '/' . basename( $src, '.log' ) . '-' . self::random_token() . '.log';
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
			if ( @rename( $src, $dest ) ) {
				$moved[] = $dest;
			}
		}
		return $moved;
	}

	/**
	 * Absolute paths of every merged shippable `.log` file (warning/error/fatal
	 * share {@see self::SHIPPABLE_DIR}), across all of its month buckets.
	 *
	 * @return string[]
	 */
	private static function shippable_files(): array {
		$dir = self::logs_root() . '/' . self::SHIPPABLE_DIR;
		if ( ! is_dir( $dir ) ) {
			return array();
		}

		$files = array();
		foreach ( new FilesystemIterator( $dir, FilesystemIterator::SKIP_DOTS ) as $month_entry ) {
			if ( ! $month_entry instanceof SplFileInfo || ! $month_entry->isDir() ) {
				continue;
			}
			foreach ( new FilesystemIterator( $month_entry->getPathname(), FilesystemIterator::SKIP_DOTS ) as $file_entry ) {
				if ( $file_entry instanceof SplFileInfo && $file_entry->isFile() && 'log' === $file_entry->getExtension() ) {
					$files[] = $file_entry->getPathname();
				}
			}
		}
		return $files;
	}

	/**
	 * Translate a PHP error severity integer into its symbolic name so the
	 * log entry is grep-able without consulting a constants table.
	 */
	private static function severity_name( int $type ): string {
		$names = array(
			E_ERROR             => 'E_ERROR',
			E_PARSE             => 'E_PARSE',
			E_CORE_ERROR        => 'E_CORE_ERROR',
			E_CORE_WARNING      => 'E_CORE_WARNING',
			E_COMPILE_ERROR     => 'E_COMPILE_ERROR',
			E_COMPILE_WARNING   => 'E_COMPILE_WARNING',
			E_USER_ERROR        => 'E_USER_ERROR',
			E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
		);

		return $names[ $type ] ?? 'E_UNKNOWN_' . $type;
	}
}
