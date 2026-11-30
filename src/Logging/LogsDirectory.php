<?php

namespace Durabl\Plugin\Logging;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Where the log tree lives: `{wp-content}/durabl/logs-<16 hex characters>`.
 *
 * The name is random because the only other guard on the private tree is the
 * `.htaccess` {@see PrivateStorage} writes, and nginx never reads it. At the old
 * fixed `logs/` path every day file sat at a URL anyone could compute — panel errors,
 * endpoint URLs, domains, admin-UI errors with page URLs and stack traces. A 64-bit
 * name cannot be guessed, so the tree stays unreadable on a server that serves the
 * directory; the Site Health test ({@see \Durabl\Plugin\Admin\PrivateStorageHealthCheck})
 * asks for the whole tree to be denied on any server that serves it anyway.
 *
 * The name is minted once and stored in a **network** option: the tree is one
 * directory under `wp-content`, shared by every blog, so per blog each one would
 * mint its own and the shipper and the purger would only ever see the tree of the
 * blog whose cron happened to run. It is in
 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}: on single-site the
 * network option is the site's own `wp_options` row, so a site converted into a network
 * after it logged has a name to copy up, and without it the network would mint a second
 * one and never visit the first tree again. It is not in `prime_keys()`: only a request
 * that logs reads it, never every request.
 * On an installation running several networks each network keeps its own tree,
 * which its own shipper sends under its own token.
 */
final class LogsDirectory {

	/** Name of the log tree's directory under {@see PrivateStorage::root()}. */
	public const OPTION = DURABL_PREFIX . 'logs_dir';

	/** Directory the builds before the randomized name wrote to. */
	private const LEGACY_DIR = 'logs';

	/** The only shape a stored name may take — it becomes a path segment. */
	private const NAME_PATTERN = '/^logs-[0-9a-f]{16}$/';

	/** Per-request memo; see {@see self::reset_cache()}.
	 *
	 * @var string|null */
	private static $name;

	/** Whether {@see self::$name} is the one stored in the option; memoised with it.
	 *
	 * @var bool */
	private static $persisted = false;

	/** Absolute path to the log tree: {wp-content}/durabl/logs-<hex>. */
	public static function root(): string {
		return PrivateStorage::root() . '/' . self::name();
	}

	/**
	 * The tree's directory name, minted on first use.
	 *
	 * Never fails: a stored value that is not a valid name (hand-edited, truncated) is
	 * replaced, and when the database refuses to keep the new one the name is still
	 * random — never a fallback to a fixed path, which would hand the files back to
	 * anyone who can type it. Whether it was kept is {@see self::persisted()}.
	 */
	public static function name(): string {
		if ( null === self::$name ) {
			[ self::$name, self::$persisted ] = self::resolve();
		}

		return self::$name;
	}

	/**
	 * Whether this request's name is the stored one. False only when the option write
	 * failed, and then nothing may be written under {@see self::root()}: the shipper
	 * and the purger visit only the stored tree, so the files would never be shipped
	 * or reclaimed, and every such request would leave another orphan directory.
	 * {@see Logger} falls back to PHP's error log instead.
	 */
	public static function persisted(): bool {
		self::name();

		return self::$persisted;
	}

	/**
	 * Test seam: replaces the per-request memo. `null` drops it so the next call
	 * resolves the option again; a valid name pins it, which is how the test bootstrap
	 * keeps every suite on one tree without stubbing the option read. Production never
	 * needs it — the name does not change while the plugin is installed.
	 */
	public static function reset_cache( ?string $name = null ): void {
		self::$name      = null !== $name && self::valid( $name ) ? $name : null;
		self::$persisted = null !== self::$name;
	}

	/**
	 * Move the tree the earlier builds wrote at `logs/` into the randomized one, so no
	 * file is left at the guessable path. Run from the network half of
	 * {@see \Durabl\Plugin\Lifecycle\Upgrader} and idempotent: without a legacy
	 * tree it is one `is_dir()`.
	 *
	 * The whole directory is renamed when the new tree does not exist yet. Otherwise
	 * an entry already landed there between the file swap and this upgrade (anything
	 * logged before `init`, where the upgrade runs), so the files are moved one
	 * by one and a file present in both trees — the same day's log — is appended:
	 * entries are self-describing JSON lines, so their order across the seam does not
	 * matter. Whatever cannot be moved is deleted with the legacy tree, because the
	 * point is that nothing stays readable there.
	 *
	 * Never throws. It runs on `init` of a visitor's request, unserialised on a host
	 * without usable advisory locks, so two first requests after an update can race —
	 * one renames the tree away between the other's checks — and a directory iterator
	 * throws on a path that vanished or cannot be read. A failed adoption leaves the
	 * legacy tree for the next release's upgrade; a fatal would cost that visitor the
	 * page. The failure goes to PHP's error log, not {@see Logger}, which would resolve
	 * this class's name again from inside it.
	 */
	public static function adopt_legacy(): void {
		try {
			$legacy = PrivateStorage::root() . '/' . self::LEGACY_DIR;
			// An unsaved name would move the files where nothing ships or reclaims them.
			if ( is_link( $legacy ) || ! is_dir( $legacy ) || ! self::persisted() ) {
				return;
			}

			$root = self::root();
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
			if ( ! file_exists( $root ) && @rename( $legacy, $root ) ) {
				return;
			}

			self::merge( $legacy, $root );
			PrivateStorage::delete_tree( $legacy );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Durabl: could not move the legacy log tree: ' . $e->getMessage() );
		}
	}

	/**
	 * The name to use, and whether it is the stored one.
	 *
	 * @return array{0: string, 1: bool}
	 */
	private static function resolve(): array {
		$stored = NetworkOptions::get( self::OPTION, '' );
		if ( self::valid( $stored ) ) {
			return array( $stored, true );
		}

		// Not autoloaded on single-site: like a multisite miss past the prime, it costs
		// one SELECT, and only on a request that writes a log entry.
		$minted = self::mint();
		$claim  = NetworkOptions::claim( self::OPTION, $minted, false );
		if ( self::valid( $claim['value'] ) ) {
			// A refused claim answers with what is stored — another request's name — or,
			// when nothing could be stored at all, with our own mint read back as the
			// default. Only the second is a name nobody else will ever find.
			return array( $claim['value'], $claim['claimed'] || $minted !== $claim['value'] );
		}

		// A stored value that is not a name: replace it rather than build a path from it.
		return array( $minted, NetworkOptions::update( self::OPTION, $minted, false ) );
	}

	/**
	 * The tree's root when a name is already stored, `null` otherwise. Unlike
	 * {@see self::root()} it never mints or stores one — for readers such as the
	 * diagnostics report, which must not create a log tree by looking for it.
	 */
	public static function stored_root(): ?string {
		$stored = NetworkOptions::get( self::OPTION, '' );

		return self::valid( $stored ) ? PrivateStorage::root() . '/' . $stored : null;
	}

	/**
	 * Whether $name is safe to use as the tree's path segment.
	 *
	 * @param mixed $name
	 */
	private static function valid( $name ): bool {
		return is_string( $name ) && 1 === preg_match( self::NAME_PATTERN, $name );
	}

	private static function mint(): string {
		try {
			$suffix = bin2hex( random_bytes( 8 ) );
		} catch ( \Throwable $e ) {
			$suffix = substr( md5( wp_generate_password( 32, true, true ) ), 0, 16 );
		}

		return self::LEGACY_DIR . '-' . $suffix;
	}

	/** Move every file under $from to the same relative path under $into. */
	private static function merge( string $from, string $into ): void {
		// Another request may have renamed it away since adopt_legacy() looked.
		if ( ! is_dir( $from ) ) {
			return;
		}

		// Listed before anything moves, so the walk never reads a directory it is emptying.
		$sources = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $from, FilesystemIterator::SKIP_DOTS ) ) as $entry ) {
			if ( ! $entry->isLink() && $entry->isFile() ) {
				$sources[] = $entry->getPathname();
			}
		}

		foreach ( $sources as $source ) {
			$target = $into . substr( $source, strlen( $from ) );
			$dir    = dirname( $target );
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				continue;
			}

			if ( ! file_exists( $target ) ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
				@rename( $source, $target );
				continue;
			}

			self::append( $source, $target );
		}
	}

	private static function append( string $source, string $target ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.PHP.NoSilencedErrors.Discouraged
		$in  = @fopen( $source, 'rb' );
		$out = @fopen( $target, 'ab' );
		if ( false !== $in && false !== $out ) {
			stream_copy_to_stream( $in, $out );
		}
		if ( false !== $in ) {
			fclose( $in );
		}
		if ( false !== $out ) {
			fclose( $out );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.PHP.NoSilencedErrors.Discouraged
	}
}
