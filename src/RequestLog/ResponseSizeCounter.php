<?php

namespace Durabl\Plugin\RequestLog;

use Durabl\Plugin\Tools\ResponseBuffer;

defined( 'ABSPATH' ) || exit;

/**
 * Pass-through output buffer that counts the PHP response body in bytes.
 *
 * The one-byte flush threshold keeps streaming responses transparent. Only the
 * byte count is retained; response content is never copied into object state.
 *
 * The buffer is the plugin's outermost one; {@see self::close()} closes it on `shutdown`
 * ({@see ResponseBuffer::CLOSE_OUTER}), before the request log row reads the count.
 */
final class ResponseSizeCounter {

	private const CHUNK_BYTES = 1;

	/** @var int */
	private $body_bytes = 0;

	/** @var ResponseBuffer */
	private $buffer;

	public function __construct() {
		$this->buffer = new ResponseBuffer();
	}

	/**
	 * Open the counter buffer once.
	 */
	public function start(): void {
		if ( $this->buffer->open( array( $this, 'handle' ), self::CHUNK_BYTES ) ) {
			add_action( 'shutdown', array( $this, 'close' ), ResponseBuffer::CLOSE_OUTER );
		}
	}

	/**
	 * Flush and close the counter buffer, counting what it still held. The `shutdown`
	 * callback {@see self::start()} books; see {@see ResponseBuffer::close()}.
	 */
	public function close(): void {
		$this->buffer->close();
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
		$level = $this->buffer->level();
		if ( null === $level || ! $this->buffer->is_open() ) {
			return 0;
		}

		$pending = 0;
		foreach ( ob_get_status( true ) as $layer ) {
			if ( (int) ( $layer['level'] ?? -1 ) >= $level ) {
				$pending += max( 0, (int) ( $layer['buffer_used'] ?? 0 ) );
			}
		}

		return $pending;
	}
}
