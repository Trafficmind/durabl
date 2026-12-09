<?php

namespace Durabl\Plugin\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * An output buffer the plugin opens for the whole response, and closes explicitly.
 *
 * Three classes use one: {@see \Durabl\Plugin\RequestLog\ResponseSizeCounter} counts the
 * response body, {@see \Durabl\Plugin\Tools\UrlRewriting\StaticProxyUrlRewriter} rewrites
 * the finished page, {@see \Durabl\Plugin\LoginSecurity\CustomLogin\CustomLoginRouter}
 * rewrites the sign-up page it serves at the custom registration path. The first two
 * cannot close their buffer in the function that opens it, because the response is
 * written after that function returns; the router closes its buffer where it opens it
 * unless core's page ends the request first (`die()`). Each owner books its own closing
 * method on `shutdown` right after {@see self::open()}, before core's
 * `wp_ob_end_flush_all()` (priority 1), which would otherwise close it.
 *
 * **The model.** {@see self::close()} flushes and closes this buffer only while it is the
 * innermost one: the same level it was opened at, under the same handler. Output buffers
 * are a stack, so a buffer another plugin opened above it cannot be stepped over, and
 * closing that one is its owner's business. In that case, and when something already
 * closed this buffer, `close()` does nothing and core's `wp_ob_end_flush_all()` flushes
 * every buffer still open at priority 1, as it does for any plugin.
 *
 * **The order.** The plugin's buffers nest: the counter opens first (`plugins_loaded`)
 * and is the outer one, the rewriter opens later (`template_redirect`, `admin_init`) and is
 * an inner one. The inner one must close first, so it closes at {@see self::CLOSE_INNER}
 * and the outer one at {@see self::CLOSE_OUTER}, both before core's priority 1. The
 * rewriter's output then passes through the counter, as it did when core closed both. The
 * sign-up page's buffer is also an inner one (`wp_loaded`, a request that never reaches
 * `template_redirect`), so it never shares a request with the rewriter's.
 */
final class ResponseBuffer {

	/** `shutdown` priority of a buffer opened inside another of the plugin's. */
	public const CLOSE_INNER = -1;

	/** `shutdown` priority of the plugin's outermost buffer. */
	public const CLOSE_OUTER = 0;

	/**
	 * Zero-based level, matching `ob_get_status( true )`; null until opened.
	 *
	 * @var int|null
	 */
	private $level;

	/**
	 * The handler name PHP reports for this buffer.
	 *
	 * @var string
	 */
	private $name = '';

	/**
	 * Open the buffer, once per instance. The owner books its own method that calls
	 * {@see self::close()} on `shutdown`, at {@see self::CLOSE_INNER} or
	 * {@see self::CLOSE_OUTER}, in the same function.
	 *
	 * @param callable(string, int): string $handler    The `ob_start()` output callback.
	 * @param int                           $chunk_size The `ob_start()` chunk size.
	 * @return bool Whether the buffer was opened by this call.
	 */
	public function open( callable $handler, int $chunk_size ): bool {
		if ( null !== $this->level || ! ob_start( $handler, $chunk_size ) ) {
			return false;
		}

		$this->level = ob_get_level() - 1;
		$status      = ob_get_status();
		$this->name  = (string) ( $status['name'] ?? '' );

		return true;
	}

	/** Zero-based level the buffer was opened at; null until opened. */
	public function level(): ?int {
		return $this->level;
	}

	/** Whether this buffer is still open, at its level and under its handler. */
	public function is_open(): bool {
		if ( null === $this->level || '' === $this->name ) {
			return false;
		}

		foreach ( ob_get_status( true ) as $layer ) {
			if ( (int) ( $layer['level'] ?? -1 ) === $this->level ) {
				return (string) ( $layer['name'] ?? '' ) === $this->name;
			}
		}

		return false;
	}

	/**
	 * Flush and close the buffer while it is the innermost one; otherwise do nothing
	 * (see the class docblock). Safe to call more than once.
	 *
	 * @return bool Whether this call closed the buffer.
	 */
	public function close(): bool {
		if ( null === $this->level || ob_get_level() !== $this->level + 1 || ! $this->is_open() ) {
			return false;
		}

		return ob_end_flush();
	}
}
