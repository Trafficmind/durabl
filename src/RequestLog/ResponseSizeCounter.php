<?php

namespace Durabl\Plugin\RequestLog;

defined( 'ABSPATH' ) || exit;

/**
 * Pass-through output buffer that counts the PHP response body in bytes.
 *
 * The one-byte flush threshold keeps streaming responses transparent. Only the
 * byte count is retained; response content is never copied into object state.
 */
final class ResponseSizeCounter {

	private const CHUNK_BYTES = 1;

	/** @var int */
	private $body_bytes = 0;

	/** Zero-based output-buffer level, matching ob_get_status(true).
	 *
	 * @var int|null */
	private $level;

	/** Handler name reported by PHP for the buffer opened by this instance.
	 *
	 * @var string */
	private $handler_name = '';

	/**
	 * Open the counter buffer once.
	 */
	public function start(): void {
		if ( null !== $this->level ) {
			return;
		}

		if ( ! ob_start( array( $this, 'handle' ), self::CHUNK_BYTES ) ) {
			return;
		}

		$this->level = ob_get_level() - 1;
		$layers      = ob_get_status( true );

		foreach ( $layers as $layer ) {
			if ( (int) ( $layer['level'] ?? -1 ) === $this->level ) {
				$this->handler_name = (string) ( $layer['name'] ?? '' );
				break;
			}
		}
	}

	/**
	 * Count a flushed chunk without changing the response body.
	 *
	 * Must return the chunk, never `false`. PHP does pass the original buffer
	 * through on `false`, but it also disables the handler right after — measured:
	 * one call, then silence, and the byte count stops at the first chunk.
	 */
	public function handle( string $chunk, int $flags ): string {
		if ( 0 === ( $flags & PHP_OUTPUT_HANDLER_CLEAN ) ) {
			$this->body_bytes += strlen( $chunk );
		}

		return $chunk;
	}

	/**
	 * Return flushed bytes plus the best-effort pending pass-through tail.
	 */
	public function body_bytes(): int {
		return $this->body_bytes + $this->pending_bytes();
	}

	/**
	 * Sum only buffers at or above this counter while its own layer is active.
	 *
	 * Buffers below the counter already received the chunks counted by handle()
	 * and would double-count the body. If this layer has been closed, a foreign
	 * buffer may reuse the same numeric level and must not be included.
	 */
	private function pending_bytes(): int {
		if ( null === $this->level || '' === $this->handler_name ) {
			return 0;
		}

		$layers     = ob_get_status( true );
		$own_active = false;

		foreach ( $layers as $layer ) {
			if (
				(int) ( $layer['level'] ?? -1 ) === $this->level
				&& (string) ( $layer['name'] ?? '' ) === $this->handler_name
			) {
				$own_active = true;
				break;
			}
		}

		if ( ! $own_active ) {
			return 0;
		}

		$pending = 0;
		foreach ( $layers as $layer ) {
			if ( (int) ( $layer['level'] ?? -1 ) >= $this->level ) {
				$pending += max( 0, (int) ( $layer['buffer_used'] ?? 0 ) );
			}
		}

		return $pending;
	}
}
