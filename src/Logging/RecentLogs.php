<?php

namespace Durabl\Plugin\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * What the plugin logged recently, summarised for the diagnostics report: how many
 * warnings, errors and fatals, and which messages repeat most. Also the log files on disk,
 * which Tools → Site Information lists and serves cleaned.
 *
 * Read-only and bounded: it never creates the log tree and stops after
 * {@see self::MAX_BYTES}. Lines already shipped to the platform are gone from disk, so
 * with log sharing on the summary covers only what is still waiting to be sent.
 */
class RecentLogs {

	/** The most it reads in one summary. */
	public const MAX_BYTES = 2097152;

	/** How many of the most frequent messages it lists. */
	public const TOP = 10;

	/** Messages are cut to this many characters. */
	private const MESSAGE_CHARS = 160;

	/** The most files {@see self::stored_files()} lists. */
	public const MAX_FILES = 500;

	/** Where each kind of log file lies under the root, with its channel and state. */
	private const LAYOUT = array(
		Logger::SHIPPABLE_DIR . '/*/*.log'     => array( 'errors', 'current' ),
		LogShipper::OUTBOX_SUB_DIR . '/*'      => array( 'errors', 'unsent' ),
		LogShipper::DEAD_LETTER_SUB_DIR . '/*' => array( 'errors', 'failed' ),
		'info/*/*.log'                         => array( 'info', 'current' ),
		'debug/*/*.log'                        => array( 'debug', 'current' ),
	);

	/**
	 * A message with nothing that locates the server or names a person: PHP's own fatal
	 * text carries absolute paths ("called in /var/www/…"), so the wp-content and
	 * WordPress roots become placeholders, and email addresses are masked.
	 */
	public static function scrub( string $message ): string {
		$roots = array( '[wordpress]' => ABSPATH );
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			// Before ABSPATH, which usually contains it.
			$roots = array( '[wp-content]' => WP_CONTENT_DIR ) + $roots;
		}

		foreach ( $roots as $placeholder => $root ) {
			$root = rtrim( $root, '/\\' );
			if ( '' !== $root ) {
				// A Windows path inside a JSON line has its backslashes doubled.
				$message = str_replace( array( str_replace( '\\', '\\\\', $root ), $root, str_replace( '\\', '/', $root ) ), $placeholder, $message );
			}
		}

		return (string) preg_replace( '/[^\s@<>"\']+@[^\s@<>"\']+\.[A-Za-z]{2,}/', '[email]', $message );
	}

	/**
	 * A log line as it may leave the site: server paths and email addresses as in
	 * {@see self::scrub()}, and every IP address replaced with `$mask`. It works on the
	 * JSON text itself: nothing it puts in holds a quote or a backslash, so the line stays
	 * valid JSON.
	 */
	public static function clean_line( string $line, string $mask ): string {
		$masked = preg_replace( array( '/\b\d{1,3}(?:\.\d{1,3}){3}\b/', LogSanitizer::IPV6_FULL_RE, LogSanitizer::IPV6_COMPRESSED_RE ), $mask, self::scrub( $line ) );

		// A line the patterns fail on is not let out half cleaned.
		return null !== $masked ? $masked : '';
	}

	/**
	 * The log files on disk, newest first: the name under the logs folder, the channel
	 * (`errors`, `info` or `debug`), the state (`current`, `unsent` while it waits to be
	 * shipped, `failed` once shipping gave up on it), the size and the last change.
	 *
	 * @return array{files: array<int, array{name: string, channel: string, state: string, bytes: int, modified_at: string}>, truncated: bool}
	 */
	public function stored_files(): array {
		$listing = $this->listing();
		$files   = array();
		foreach ( array_slice( $listing, 0, self::MAX_FILES ) as $file ) {
			unset( $file['mtime'] );
			$files[] = $file;
		}

		return array(
			'files'     => $files,
			'truncated' => count( $listing ) > self::MAX_FILES,
		);
	}

	/**
	 * The path of the log file listed under `$name`, or null when none is. The name is
	 * looked up in the listing, never turned into a path itself.
	 */
	public function path_of( string $name ): ?string {
		$root = LogsDirectory::stored_root();
		foreach ( $this->listing() as $file ) {
			if ( null !== $root && $file['name'] === $name ) {
				return $root . '/' . $name;
			}
		}

		return null;
	}

	/**
	 * The summary of the last `$hours` hours.
	 *
	 * @return array{hours: int, counts: array<string, int>, top: array<int, array<string, mixed>>, partial: bool}
	 */
	public function summary( int $hours = 24 ): array {
		$counts = array_fill_keys( Logger::SHIPPABLE_CHANNELS, 0 );
		$result = array(
			'hours'   => $hours,
			'counts'  => $counts,
			'top'     => array(),
			'partial' => false,
		);

		$root = LogsDirectory::stored_root();
		if ( null === $root || ! is_dir( $root ) ) {
			return $result;
		}

		$from     = time() - $hours * HOUR_IN_SECONDS;
		$since    = gmdate( 'Y-m-d H:i:s', $from );
		$budget   = self::MAX_BYTES;
		$messages = array();

		foreach ( $this->files( $root ) as $file ) {
			if ( (int) @filemtime( $file ) < $from ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				continue;
			}
			$handle = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false === $handle ) {
				continue;
			}

			while ( true ) {
				$line = fgets( $handle );
				if ( false === $line ) {
					break;
				}
				$budget -= strlen( $line );
				if ( $budget < 0 ) {
					$result['partial'] = true;
					break;
				}

				$entry = json_decode( $line, true );
				if ( ! is_array( $entry ) || ! isset( $counts[ $entry['level'] ?? '' ] ) || (string) ( $entry['timestamp'] ?? '' ) < $since ) {
					continue;
				}

				++$counts[ $entry['level'] ];
				$message = mb_substr( self::scrub( (string) ( $entry['message'] ?? '' ) ), 0, self::MESSAGE_CHARS );
				$key     = $entry['level'] . '|' . $message;
				if ( ! isset( $messages[ $key ] ) ) {
					$messages[ $key ] = array(
						'level'   => $entry['level'],
						'message' => $message,
						'count'   => 0,
						'last_at' => '',
					);
				}
				++$messages[ $key ]['count'];
				$messages[ $key ]['last_at'] = max( $messages[ $key ]['last_at'], (string) $entry['timestamp'] );
			}
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			if ( $result['partial'] ) {
				break;
			}
		}

		usort(
			$messages,
			static function ( array $a, array $b ): int {
				$by_count = $b['count'] <=> $a['count'];

				return 0 !== $by_count ? $by_count : strcmp( $b['last_at'], $a['last_at'] );
			}
		);

		$result['counts'] = $counts;
		$result['top']    = array_slice( $messages, 0, self::TOP );

		return $result;
	}

	/**
	 * Every log file under the stored root, newest first.
	 *
	 * @return array<int, array{name: string, channel: string, state: string, bytes: int, modified_at: string, mtime: int}>
	 */
	private function listing(): array {
		$root = LogsDirectory::stored_root();
		if ( null === $root || ! is_dir( $root ) ) {
			return array();
		}

		$files = array();
		foreach ( self::LAYOUT as $pattern => $kind ) {
			foreach ( (array) glob( $root . '/' . $pattern ) as $path ) {
				$path = (string) $path;
				$name = substr( $path, strlen( $root ) + 1 );
				if ( false === $name || ! is_file( $path ) || '.tmp' === substr( $path, -4 ) ) {
					continue;
				}
				$mtime   = (int) @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$files[] = array(
					'name'        => $name,
					'channel'     => $kind[0],
					'state'       => $kind[1],
					'bytes'       => (int) @filesize( $path ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					'modified_at' => gmdate( 'c', $mtime ),
					'mtime'       => $mtime,
				);
			}
		}

		usort(
			$files,
			static function ( array $a, array $b ): int {
				$by_time = $b['mtime'] <=> $a['mtime'];

				return 0 !== $by_time ? $by_time : strcmp( $b['name'], $a['name'] );
			}
		);

		return $files;
	}

	/**
	 * Every file that can hold warning/error/fatal lines: the day files, and the
	 * batches waiting to be shipped or given up on.
	 *
	 * @return string[]
	 */
	private function files( string $root ): array {
		$files = array();
		foreach ( array( Logger::SHIPPABLE_DIR . '/*/*.log', LogShipper::OUTBOX_SUB_DIR . '/*', LogShipper::DEAD_LETTER_SUB_DIR . '/*' ) as $pattern ) {
			$found = glob( $root . '/' . $pattern );
			if ( is_array( $found ) ) {
				$files = array_merge( $files, $found );
			}
		}

		return array_values(
			array_filter(
				$files,
				static function ( string $file ): bool {
					return is_file( $file ) && '.tmp' !== substr( $file, -4 );
				}
			)
		);
	}
}
