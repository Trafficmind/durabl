<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Model\ScanLog;
use Durabl\Plugin\Repository\ScanLogsRepository;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Logging\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Run-scoped structured activity logger.
 *
 * Every entry is bound to a single scan_run_id and (optionally) a check_id.
 * Events are machine-readable slugs; messages are human-readable, translated
 * strings. Logging must never break scan execution; every write is wrapped in
 * a Throwable guard and degrades to the file Logger on failure.
 */
class ScanLogger {

	private const MAX_MESSAGE_LENGTH = 1000;

	private const MAX_EVENT_LENGTH = 80;

	/** Guards against pathological / recursive context structures. */
	private const MAX_CONTEXT_DEPTH = 6;

	/**
	 * Context keys whose values are stripped before persistence. Matching is
	 * case-insensitive and substring-based, so e.g. `auth_token` or
	 * `set-cookie` are also redacted.
	 */
	private const SENSITIVE_KEYS = array(
		'token',
		'nonce',
		'cookie',
		'cookies',
		'authorization',
		'auth',
		'password',
		'secret',
		'api_key',
		'apikey',
		'headers',
		'body',
	);

	/** @var ScanLogsRepository */
	private $logs;
	/** @var int */
	private $scan_run_id;
	/** @var string|null */
	private $check_id;

	public function __construct(
		ScanLogsRepository $logs,
		int $scan_run_id,
		?string $check_id = null
	) {
		$this->logs        = $logs;
		$this->scan_run_id = $scan_run_id;
		$this->check_id    = $check_id;
	}

	/**
	 * Returns a logger bound to the given check id, sharing the same repository
	 * and run. Pass null to detach from any check (run-level entries).
	 */
	public function for_check( ?string $check_id ): self {
		return new self( $this->logs, $this->scan_run_id, $check_id );
	}

	/**
	 * Records an informational event.
	 *
	 * @param array<string,mixed> $context
	 */
	public function info( string $event, string $message, array $context = array() ): void {
		$this->write( ScanLog::LEVEL_INFO, $event, $message, $context );
	}

	/**
	 * Records an error event.
	 *
	 * @param array<string,mixed> $context
	 */
	public function error( string $event, string $message, array $context = array() ): void {
		$this->write( ScanLog::LEVEL_ERROR, $event, $message, $context );
	}

	/**
	 * Records a headline summary event (always retained, never trimmed).
	 *
	 * @param array<string,mixed> $context
	 */
	public function summary( string $event, string $message, array $context = array() ): void {
		$this->write( ScanLog::LEVEL_SUMMARY, $event, $message, $context );
	}

	/**
	 * Persists one entry, guarding against any failure so logging never breaks a scan.
	 *
	 * @param array<string,mixed> $context
	 */
	private function write( string $level, string $event, string $message, array $context ): void {
		try {
			$this->logs->insert(
				$this->scan_run_id,
				$this->check_id,
				$level,
				$this->normalize_event( $event ),
				$this->truncate( Redactor::redact_text( $message, true, Redactor::CREDENTIALS ) ),
				$this->sanitize_context( $context )
			);
		} catch ( \Throwable $e ) {
			// A logging failure must never abort the scan. Record it to the
			// file logger and carry on.
			Logger::log_error(
				'ScanLogger failed to persist a scan log entry.',
				array(
					'run_id'  => $this->scan_run_id,
					'event'   => $event,
					'message' => $e->getMessage(),
				)
			);
		}
	}

	private function truncate( string $message ): string {
		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $message, 'UTF-8' ) <= self::MAX_MESSAGE_LENGTH ) {
				return $message;
			}
			return mb_substr( $message, 0, self::MAX_MESSAGE_LENGTH - 3, 'UTF-8' ) . '...';
		}

		if ( strlen( $message ) <= self::MAX_MESSAGE_LENGTH ) {
			return $message;
		}
		return substr( $message, 0, self::MAX_MESSAGE_LENGTH - 3 ) . '...';
	}

	/**
	 * Keeps events terminal-grep-friendly: lowercase machine slug, length-capped.
	 */
	private function normalize_event( string $event ): string {
		$event = strtolower( trim( $event ) );
		$event = (string) preg_replace( '/[^a-z0-9_.-]+/', '_', $event );
		return (string) substr( $event, 0, self::MAX_EVENT_LENGTH );
	}

	/**
	 * Recursively strips sensitive keys and non-JSON-safe values from the context, and
	 * redacts the secrets a string value carries ({@see Redactor}). Only scalars (and
	 * nested arrays of scalars) survive.
	 *
	 * @param array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	private function sanitize_context( array $context, int $depth = 0 ): array {
		if ( $depth >= self::MAX_CONTEXT_DEPTH ) {
			return array();
		}

		$out = array();
		foreach ( $context as $key => $value ) {
			if ( $this->is_sensitive_key( (string) $key ) ) {
				continue;
			}

			if ( is_array( $value ) ) {
				$out[ $key ] = $this->sanitize_context( $value, $depth + 1 );
				continue;
			}

			// Keep only JSON-safe scalar values; drop objects, resources, closures.
			if ( is_string( $value ) ) {
				$out[ $key ] = Redactor::redact_text( $value, true, Redactor::CREDENTIALS );
			} elseif ( is_scalar( $value ) || null === $value ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	private function is_sensitive_key( string $key ): bool {
		if ( Redactor::is_sensitive_param( $key ) ) {
			return true;
		}
		$key = strtolower( $key );
		foreach ( self::SENSITIVE_KEYS as $needle ) {
			if ( Str::contains( $key, $needle ) ) {
				return true;
			}
		}
		return false;
	}
}
