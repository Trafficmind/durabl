<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Tools\Css\CssReferenceMapper;

defined( 'ABSPATH' ) || exit;

// The uploader reads the local stylesheet directly; WP_Filesystem is not bootstrapped
// in cron, so the raw filesystem functions below are required.
// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * Rewrites the references **inside** a stylesheet as the CDN push uploads it, so every
 * subresource it names points at the origin.
 *
 * Uploaded byte-for-byte, those references would resolve against the *CDN* URL instead,
 * which breaks three ways: a relative `url(../fonts/x.woff2)` loads only while that font
 * is `synced` too (so turning the `fonts` type off silently kills every webfont), a
 * root-relative `url(/wp-content/…)` names the unversioned path, which the storage does
 * not hold ({@see \Durabl\Plugin\Tools\Cdn\CdnObjectKey}), and nothing orders a
 * stylesheet's upload after its dependencies. Pointing at the origin
 * removes all three: the origin always has the file, whatever the scope and sync state —
 * hence no repository read, no scope check and no ordering guarantee here.
 *
 * Cost: subresources named only from inside CSS (webfonts, CSS background images) come
 * from the origin. Assets referenced from the HTML are unaffected and still offloaded.
 *
 * The uploaded bytes are a pure function of the local bytes plus the owner's URL
 * ({@see CdnCssOrigins}): a subsite's uploads resolve against that blog's host, everything
 * else against the network's, whichever blog runs the push. A change of that URL stales
 * them, and {@see CdnCssOrigins::reconcile()} is what sends them back up.
 */
class CdnCssRewriter {

	/** @var CdnCssOrigins */
	private $origins;

	public function __construct( CdnCssOrigins $origins ) {
		$this->origins = $origins;
	}

	/**
	 * The bytes to upload for `$abs`, `null` to upload the file as it is, or `false` when
	 * it must not go to the CDN at all.
	 *
	 * `null` is everything this has no business touching: a non-stylesheet, an unreadable
	 * file (the uploader reports the real failure) and a stylesheet with nothing same-site
	 * in it — an unchanged return keeps the push streaming from disk instead of buffering.
	 *
	 * `false` is a stylesheet whose references should have been rewritten and could not be
	 * (past {@see CssReferenceMapper::MAX_BYTES} it is not parsed; a reference carrying a
	 * CSS escape is left alone). Uploading it verbatim would leave relative `url()`
	 * references resolving against sibling object keys no object occupies — every key
	 * carries a content fingerprint ({@see \Durabl\Plugin\Tools\Cdn\CdnObjectKey}).
	 * The push keeps a refused stylesheet on the origin (`origin`), so the rewriter goes on
	 * serving it from there, where its references do resolve.
	 *
	 * The size cap is checked twice, on the stat and again on the bytes: a failed
	 * `filesize()` reads as 0, and the mapper's own cap would then hand back the source
	 * unchanged — indistinguishable from "nothing to rewrite".
	 *
	 * @param string $abs      Absolute path of the local file about to be uploaded.
	 * @param string $rel_path Its object key on the storage — what the browser resolves
	 *                         the references against.
	 * @return string|false|null
	 */
	public function rewrite_for_upload( string $abs, string $rel_path ) {
		if ( 'css' !== strtolower( (string) pathinfo( $rel_path, PATHINFO_EXTENSION ) ) ) {
			return null;
		}

		if ( (int) @filesize( $abs ) > CssReferenceMapper::MAX_BYTES ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a stat that fails reads as 0 and takes the normal path.
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file that cannot be read is left to the uploader, which reports the real failure.
		$css = @file_get_contents( $abs );
		if ( ! is_string( $css ) || '' === $css ) {
			return null;
		}

		if ( strlen( $css ) > CssReferenceMapper::MAX_BYTES ) {
			return false;
		}

		$owner     = $this->origins->owner_of( $abs );
		$origin    = $this->origins->origin( $owner );
		$base_path = $this->origins->base_path();
		$this->origins->record( $owner );

		$rewritten = CssReferenceMapper::map(
			$css,
			// Relative references resolve against the stylesheet's position **on the
			// storage**: it mirrors the ABSPATH-relative tree and carries no site base
			// path — that is the browser's base, not the origin's.
			CssReferenceMapper::directory_of( '/' . ltrim( $rel_path, '/' ) ),
			$origin,
			static function ( string $path, string $kind ) use ( $origin, $base_path ): ?string {
				// A full URL on this origin already resolves from anywhere.
				if ( CssReferenceMapper::KIND_ABSOLUTE === $kind ) {
					return null;
				}

				// Root-relative was authored in origin space, base path included, so it
				// only needs a host. A resolved relative reference is in storage space,
				// so it needs the base path a subdirectory install serves under.
				return CssReferenceMapper::KIND_ROOT === $kind
					? $origin . $path
					: $origin . $base_path . $path;
			},
			$unhandled
		);

		if ( $unhandled > 0 ) {
			return false;
		}

		return $rewritten === $css ? null : $rewritten;
	}
}

// phpcs:enable WordPress.WP.AlternativeFunctions
