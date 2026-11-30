<?php

namespace Durabl\Plugin\Hardening;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Tools\LoopbackRequest;

defined( 'ABSPATH' ) || exit;

/**
 * Checks over loopback that the web server applies the rules {@see FolderProtection}
 * has just written, and that they do not break the folders they protect.
 *
 * Apache accepts `Require` in an `.htaccess` only under `AllowOverride AuthConfig`;
 * elsewhere it answers every request in that folder with a 500 — images, scripts and
 * styles included — and under `AllowOverride None` it ignores the file altogether. So
 * each protected folder gets two canary files for the duration of the check: a text
 * file that must still be served, and a `.php` file that must be refused with a 403.
 *
 * Both canaries have fixed names and fixed plain-text contents (no PHP code), so a
 * server that does run the `.php` one only prints that text, and nothing in their
 * paths comes from a request. They are deleted before the check returns, and any a
 * cut-short check left behind are deleted from every folder before it starts
 * ({@see self::discard_canaries()}, which {@see FolderProtection::remove()} calls too).
 *
 * A 403 proves the rules only when the origin sent it. An edge or a reverse proxy with
 * a rule of its own against `.php` requests answers the same way while the origin
 * behind it ignores the file, and a request sent straight to the origin would still run
 * PHP. So the refusals count only while the host is not proxied by the edge and a
 * control request for a `.php` path no rule denies is not refused as well; otherwise
 * the check is unknown. A 500 or a served `.php` canary is the origin's answer whoever
 * is in front, so a failure needs no such proof.
 */
class FolderProtectionProbe {

	/** The rules hold: the static canary served, the `.php` canary refused. */
	public const VERIFIED = 'verified';

	/** The rules break the folder (500) or the server ignores them (`.php` served). */
	public const FAILED = 'failed';

	/** No clear answer: loopback blocked, a front end in the way, a canary not written. */
	public const UNKNOWN = 'unknown';

	private const STATIC_CANARY = 'durabl-folder-check.txt';

	private const SCRIPT_CANARY = 'durabl-folder-check.php';

	private const CANARY_CONTENT = "Durabl folder protection check.\n";

	/** A `.php` path in the WordPress root, outside every protected folder; never created. */
	private const CONTROL_PATH = 'durabl-folder-check-control.php';

	/** Short: the check holds the save request, and a dropped loopback waits this long once. */
	private const TIMEOUT_SECONDS = 5;

	/**
	 * Check every protected folder; the first failure decides, and a folder with no
	 * clear answer makes the whole check unknown unless another one failed.
	 */
	public function verify(): string {
		$verdict = self::VERIFIED;
		$folders = FolderProtection::folders();

		// The check below stops at the first failure, so a folder it never reaches would
		// keep what a cut-short check left there.
		foreach ( array_keys( $folders ) as $dir ) {
			self::discard_canaries( $dir );
		}

		foreach ( $folders as $dir => $fallback_url ) {
			$result = $this->check( $dir, LoopbackRequest::dir_url( $dir, ABSPATH, $fallback_url ) );

			if ( self::FAILED === $result ) {
				return self::FAILED;
			}

			if ( null === $result ) {
				// The loopback itself does not work: every other folder would wait out the
				// same timeout for the same non-answer.
				return self::UNKNOWN;
			}

			if ( self::UNKNOWN === $result ) {
				$verdict = self::UNKNOWN;
			}
		}

		return self::VERIFIED === $verdict && ! $this->refusals_from_origin() ? self::UNKNOWN : $verdict;
	}

	/**
	 * Whether the 403s the `.php` canaries got can be attributed to the origin: no edge
	 * in front of this host, and a `.php` request outside the protected folders not
	 * refused too.
	 */
	private function refusals_from_origin(): bool {
		if ( $this->edge_in_front() ) {
			return false;
		}

		$control = LoopbackRequest::status(
			LoopbackRequest::dir_url( ABSPATH, ABSPATH, site_url( '/' ) ) . self::CONTROL_PATH,
			self::TIMEOUT_SECONDS
		);

		return 0 !== $control && 403 !== $control;
	}

	/** Whether this host's traffic goes through the edge. Protected for the tests. */
	protected function edge_in_front(): bool {
		return AccessGate::domain_proxied();
	}

	/**
	 * One folder's verdict; null when the loopback request got no answer at all.
	 */
	private function check( string $dir, string $url ): ?string {
		$static = $dir . '/' . self::STATIC_CANARY;
		$script = $dir . '/' . self::SCRIPT_CANARY;

		try {
			if ( ! self::place( $static ) || ! self::place( $script ) ) {
				return self::UNKNOWN;
			}

			$served = LoopbackRequest::fetch( $url . self::STATIC_CANARY, self::TIMEOUT_SECONDS );
			if ( 0 === $served['status'] ) {
				return null;
			}
			// What Apache answers for a directive the folder may not use. A 502, 503 or 504
			// comes from a gateway or a maintenance mode rather than from the rules.
			if ( 500 === $served['status'] ) {
				return self::FAILED;
			}
			// Without the static file served, a refusal of the `.php` one proves nothing.
			if ( 200 !== $served['status'] || self::CANARY_CONTENT !== $served['body'] ) {
				return self::UNKNOWN;
			}

			$refused = LoopbackRequest::fetch( $url . self::SCRIPT_CANARY, self::TIMEOUT_SECONDS );
			if ( 0 === $refused['status'] ) {
				return null;
			}
			if ( 200 === $refused['status'] && self::CANARY_CONTENT === $refused['body'] ) {
				return self::FAILED;
			}

			return 403 === $refused['status'] ? self::VERIFIED : self::UNKNOWN;
		} finally {
			self::discard( $static );
			self::discard( $script );
		}
	}

	/**
	 * Create $file afresh. A symbolic link under the canary's name is refused, so the
	 * write cannot reach the file it points to; the folder then reads as unknown.
	 */
	private static function place( string $file ): bool {
		if ( ! is_dir( dirname( $file ) ) || is_link( $file ) ) {
			return false;
		}

		// Left behind by a check that was cut short.
		self::discard( $file );

		// `x` creates the file or fails, also on a link planted since the check above.
		// phpcs:disable WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors.Discouraged
		$handle = @fopen( $file, 'xb' );
		if ( false === $handle ) {
			return false;
		}

		$written = strlen( self::CANARY_CONTENT ) === @fwrite( $handle, self::CANARY_CONTENT );
		$written = @fclose( $handle ) && $written;
		// phpcs:enable

		return $written;
	}

	/**
	 * Delete both canaries from $dir, where a check that was cut short (a fatal error,
	 * a time limit, a killed worker) may have left them: a `.php` one left in
	 * `wp-includes` reads as an unknown core file to the file-hash scan. A failed
	 * delete is ignored.
	 */
	public static function discard_canaries( string $dir ): void {
		self::discard( $dir . '/' . self::STATIC_CANARY );
		self::discard( $dir . '/' . self::SCRIPT_CANARY );
	}

	/**
	 * Delete $file when it is a regular file or a symbolic link; a link is removed
	 * itself, never the file it points to. Anything else under that name is left.
	 */
	private static function discard( string $file ): void {
		if ( is_link( $file ) || is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}
}
