<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Repository\CdnFilesRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Which origin a stylesheet's references are rewritten against on the way to the CDN
 * ({@see CdnCssRewriter}), and the record that tells when the copies already uploaded
 * name an origin the site no longer answers on.
 *
 * **The owner decides, never the blog running the push.** One push fills the storage for
 * the whole installation from whichever blog's cron won the run, so the current blog's
 * `home_url()` handed a subsite's stylesheet the main site's host — or the main site's
 * stylesheets a subsite's. A file under `uploads/sites/<id>/` belongs to that blog and
 * resolves against its `home`; everything else (themes, plugins, core, the main site's
 * media, the shared tree) belongs to the network and resolves against
 * `network_home_url()`. On single-site both answers are `home_url()`.
 *
 * **The base path is the network's for every owner**: files sit under ABSPATH whatever
 * blog owns them, so a subdirectory network's `/blog/` is the browser's base, not the
 * server's.
 *
 * **Uploaded bytes depend on the origin, not only on the file**, and the scan sees only
 * the file. So the origin each owner was last rewritten against is kept in
 * {@see self::OPTION} and compared with the current one: on a change of `home` (the
 * option hooks), on a rename (`wp_update_site`), and before every full push, which is
 * what catches the changes no hook reports — a network domain edited in `wp_site`, a
 * database search-and-replace after a migration. A stale owner's stylesheets go back to
 * `modified` ({@see CdnFilesRepository::mark_stylesheets_for_reupload()}), so the URL
 * rewriter serves them from the origin until the re-upload is confirmed. The re-upload
 * goes to a new key ({@see self::key_version()}), never over the object it replaces.
 */
class CdnCssOrigins {

	/**
	 * `array<int,string>` — owner (blog id, {@see self::NETWORK} for the network) to the
	 * origin and base path its stylesheets were last uploaded with. Absent until the first
	 * full push after this record existed, which re-uploads every stylesheet once, since
	 * nothing says what the earlier copies were rewritten against. Born network-scoped,
	 * so outside `NetworkOptionsMigrator::keys()`.
	 */
	public const OPTION = DURABL_PREFIX . 'cdn_css_origins';

	/** The owner of everything outside a subsite's own uploads. */
	public const NETWORK = 0;

	/** @var CdnAssetPolicyService */
	private $policy;

	/** @var CdnFileInventoryService */
	private $inventory;

	/** @var CdnFilesRepository */
	private $files;

	/**
	 * Origins resolved in this request, by owner — one blog switch per subsite per push.
	 *
	 * @var array<int,string>
	 */
	private $origins = array();

	public function __construct( CdnAssetPolicyService $policy, CdnFileInventoryService $inventory, CdnFilesRepository $files ) {
		$this->policy    = $policy;
		$this->inventory = $inventory;
		$this->files     = $files;
	}

	/** The blog whose uploads hold `$abs`, or {@see self::NETWORK}. */
	public function owner_of( string $abs ): int {
		$sites = $this->sites_root();
		if ( '' === $sites ) {
			return self::NETWORK;
		}

		$pattern = '#^' . preg_quote( $sites, '#' ) . '(\d+)/#';

		return 1 === preg_match( $pattern, wp_normalize_path( $abs ), $match ) ? (int) $match[1] : self::NETWORK;
	}

	/**
	 * `scheme://host[:port]` of `$owner`, base path left off. A blog whose `home` cannot
	 * be read (deleted, or never provisioned) falls back to the network's.
	 */
	public function origin( int $owner ): string {
		if ( ! isset( $this->origins[ $owner ] ) ) {
			$origin = self::NETWORK === $owner ? '' : self::origin_of( get_home_url( $owner, '/' ) );

			$this->origins[ $owner ] = '' !== $origin ? $origin : self::origin_of( network_home_url( '/' ) );
		}

		return $this->origins[ $owner ];
	}

	/**
	 * The network's base path without its trailing slash (`/blog`, or '' on an ordinary
	 * install) — the piece that sits between the origin and an ABSPATH-relative path.
	 */
	public function base_path(): string {
		return rtrim( (string) wp_parse_url( network_home_url( '/' ), PHP_URL_PATH ), '/' );
	}

	/**
	 * Note that `$owner`'s stylesheets are being uploaded against its current origin.
	 *
	 * An origin that moved without {@see self::reconcile()} seeing it first (a re-transfer
	 * runs none) sends the owner's stylesheets back before the record moves on: their
	 * `synced` rows name keys versioned by the old origin ({@see self::key_version()}), and
	 * a record pointing at the new one would have the URL rewriter link keys nobody uploaded.
	 */
	public function record( int $owner ): void {
		$stored = $this->stored();
		$value  = $this->fingerprint( $owner );

		if ( null === $stored || ( $stored[ $owner ] ?? null ) === $value ) {
			return;
		}

		if ( isset( $stored[ $owner ] ) ) {
			$this->invalidate( array( $owner ) );
			$stored = (array) $this->stored();
		}

		$stored[ $owner ] = $value;
		NetworkOptions::update( self::OPTION, $stored, false );
	}

	/**
	 * The version an object key carries ({@see \Durabl\Plugin\Tools\Cdn\CdnObjectKey}) for
	 * `$rel_path` at `$content_hash` — the push and the URL rewriter both build the key
	 * from this, so they cannot disagree.
	 *
	 * **A stylesheet's version also folds in the origin its owner was recorded with.** The
	 * uploaded bytes name that origin ({@see CdnCssRewriter}), so the same file under a new
	 * origin is different bytes and has to be a different URL: under the old one browsers
	 * and data centers keep serving the copy that names the previous host, and a copy of
	 * the site on another address, sharing the storage, would overwrite the very object
	 * the original links. Any other file, and a stylesheet whose owner has no recorded
	 * origin, keeps the plain content hash — the key every earlier upload used. An owner
	 * loses its entry only together with its stylesheets' `synced` status
	 * ({@see self::invalidate()}), so the rewriter never meets a `synced` stylesheet whose
	 * key was built under another record.
	 */
	public function key_version( string $rel_path, string $content_hash ): string {
		if ( '' === $content_hash || ! self::is_stylesheet( $rel_path ) ) {
			return $content_hash;
		}

		$stored = $this->stored();
		$owner  = $this->owner_of( ABSPATH . ltrim( $rel_path, '/' ) );

		return null !== $stored && isset( $stored[ $owner ] )
			? md5( $content_hash . "\n" . $stored[ $owner ] )
			: $content_hash;
	}

	/**
	 * {@see self::key_version()} for an upload: a stylesheet's owner is recorded first, so
	 * the key carries the origin the bytes are about to be rewritten against.
	 */
	public function upload_version( string $rel_path, string $content_hash ): string {
		if ( self::is_stylesheet( $rel_path ) ) {
			$this->record( $this->owner_of( ABSPATH . ltrim( $rel_path, '/' ) ) );
		}

		return $this->key_version( $rel_path, $content_hash );
	}

	/**
	 * Send back to `modified` the stylesheets of every owner whose origin changed since
	 * they were uploaded.
	 *
	 * `$owners` narrows the check to the owners an event can have moved; null checks every
	 * recorded owner and is the one form that starts the record, so only the push calls
	 * it that way — an option hook on an installation that never pushed does nothing.
	 *
	 * @param int[]|null $owners
	 * @return int Stylesheets sent back.
	 */
	public function reconcile( ?array $owners = null ): int {
		// A request that changed `home` may already have resolved the old one.
		$this->origins = array();
		$stored        = $this->stored();

		if ( null === $stored ) {
			if ( null !== $owners ) {
				return 0;
			}

			$marked = $this->files->mark_stylesheets_for_reupload( array(), array() );
			NetworkOptions::update( self::OPTION, array(), false );

			return $marked;
		}

		$stale = array();
		foreach ( $stored as $owner => $value ) {
			if ( ( null === $owners || in_array( (int) $owner, $owners, true ) ) && $value !== $this->fingerprint( (int) $owner ) ) {
				$stale[] = (int) $owner;
			}
		}

		return $this->invalidate( $stale );
	}

	/**
	 * Send back to `modified` the stylesheets of `$owner` without comparing anything — for
	 * a rename, where `home` still answers with the old host while the hook runs.
	 *
	 * @return int Stylesheets sent back.
	 */
	public function forget( int $owner ): int {
		$stored = $this->stored();

		return null !== $stored && isset( $stored[ $owner ] ) ? $this->invalidate( array( $owner ) ) : 0;
	}

	/**
	 * Mark the owners' stylesheets and drop their entries; the next upload records each
	 * owner again.
	 *
	 * @param int[] $owners
	 */
	private function invalidate( array $owners ): int {
		if ( empty( $owners ) ) {
			return 0;
		}

		$sites  = $this->sites_root();
		$stored = (array) $this->stored();
		$marked = 0;

		foreach ( $owners as $owner ) {
			if ( self::NETWORK === $owner ) {
				$marked += $this->files->mark_stylesheets_for_reupload( array(), '' !== $sites ? array( $this->inventory->to_rel( $sites ) ) : array() );
			} elseif ( '' !== $sites ) {
				$marked += $this->files->mark_stylesheets_for_reupload( array( $this->inventory->to_rel( $sites . $owner ) ), array() );
			}

			unset( $stored[ $owner ] );
		}

		NetworkOptions::update( self::OPTION, $stored, false );

		return $marked;
	}

	/** What {@see self::OPTION} stores for `$owner`: its origin and the base path. */
	private function fingerprint( int $owner ): string {
		return $this->origin( $owner ) . $this->base_path();
	}

	/**
	 * The stored record, or null before the first full push started it.
	 *
	 * @return array<int,string>|null
	 */
	private function stored(): ?array {
		$stored = NetworkOptions::get( self::OPTION, null );

		return is_array( $stored ) ? $stored : null;
	}

	/** `<uploads root>/sites/`, or '' when uploads are unavailable. */
	private function sites_root(): string {
		$root = $this->policy->uploads_root();

		return '' === $root ? '' : $root . '/sites/';
	}

	/** Whether `$rel_path` is a stylesheet — the one type {@see CdnCssRewriter} rewrites. */
	private static function is_stylesheet( string $rel_path ): bool {
		return 'css' === strtolower( (string) pathinfo( $rel_path, PATHINFO_EXTENSION ) );
	}

	/** `scheme://host[:port]` of `$url`, or '' when it has no host. */
	private static function origin_of( string $url ): string {
		$parts  = (array) wp_parse_url( $url );
		$scheme = (string) ( $parts['scheme'] ?? 'https' );
		$host   = (string) ( $parts['host'] ?? '' );
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';

		return '' === $host ? '' : $scheme . '://' . $host . $port;
	}
}
