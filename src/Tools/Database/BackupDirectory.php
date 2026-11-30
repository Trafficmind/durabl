<?php

namespace Durabl\Plugin\Tools\Database;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Where the database backups live (Tools → Database, TM-3009):
 * `{wp-content}/durabl/backups-<16 hex characters>`, or the directory the site names in
 * the `DURABL_BACKUP_DIR` constant — the way to keep them outside the document root.
 *
 * A backup is the whole database — password hashes, session tokens, every secret any
 * plugin keeps in its options — so the directory is guarded in layers, because no single
 * one holds on every server: the `.htaccess` deny and `index.html` of
 * {@see PrivateStorage} (Apache and LiteSpeed; nginx never reads them), a name nobody can
 * guess for the directory **and** for every file in it (a 64-bit random part each), and
 * the Site Health test that reports a private tree a server hands out anyway
 * ({@see \Durabl\Plugin\Admin\PrivateStorageHealthCheck}).
 *
 * The name is minted once and stored in a **network** option, the way
 * {@see \Durabl\Plugin\Logging\LogsDirectory} stores the log tree's: one directory per
 * installation, shared by every blog. The option survives a restore: the restore writes
 * it back over whatever the backup held ({@see PreservedOptions}).
 */
final class BackupDirectory {

	/** Name of the backup directory under {@see PrivateStorage::root()}. */
	public const OPTION = DURABL_PREFIX . 'backups_dir';

	/** The only shape a stored name may take — it becomes a path segment. */
	private const NAME_PATTERN = '/^backups-[0-9a-f]{16}$/';

	/** Absolute path of the backup directory, without a trailing slash. */
	public static function root(): string {
		$custom = self::custom_root();
		if ( null !== $custom ) {
			return $custom;
		}

		return PrivateStorage::root() . '/' . self::name();
	}

	/**
	 * The directory, created and guarded on first use.
	 *
	 * @return string|null The path, or null when it cannot be created or written to.
	 */
	public static function ensure(): ?string {
		$custom = self::custom_root();
		if ( null === $custom ) {
			$path = PrivateStorage::ensure_dir( self::name() );
		} else {
			$path = $custom;
			if ( ! is_dir( $path ) ) {
				wp_mkdir_p( $path );
			}
		}

		if ( ! is_dir( $path ) || ! wp_is_writable( $path ) ) {
			return null;
		}

		self::guard( $path );

		return $path;
	}

	/**
	 * On uninstall: delete the files this plugin wrote into a directory configured with
	 * `DURABL_BACKUP_DIR` — backups, manifests, logs, state, Find and replace's history,
	 * journals and previews, and unfinished files, matched by
	 * the names it gives them. The directory is the site's and stays. The default
	 * directory goes with the private tree.
	 */
	public static function purge_custom(): void {
		$dir = self::custom_root();
		if ( null === $dir || ! is_dir( $dir ) ) {
			return;
		}

		$own = '/^(?:\d{8}-\d{6}-[0-9a-f]{16}(?:\.sql(?:\.gz)?|\.json|\.log\.jsonl)'
			. '|replace-\d{8}-\d{6}-[0-9a-f]{16}(?:\.json|\.journal|\.log\.jsonl)'
			. '|preview-[0-9a-f]{16}\.(?:jsonl|idx)'
			. '|(?:operation|last-operation|replace-preview)\.php'
			. '|.+\.(?:part|unpacked|upload|repack|tmp))$/';
		foreach ( (array) scandir( $dir ) as $name ) {
			$path = $dir . '/' . $name;
			if ( is_string( $name ) && 1 === preg_match( $own, $name ) && is_file( $path ) && ! is_link( $path ) ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}

	/**
	 * The directory the site configured in `DURABL_BACKUP_DIR`, when it is an absolute path;
	 * null otherwise. A relative value is ignored rather than resolved against whatever the
	 * working directory of the request happens to be.
	 */
	private static function custom_root(): ?string {
		if ( ! defined( 'DURABL_BACKUP_DIR' ) ) {
			return null;
		}

		$dir = untrailingslashit( wp_normalize_path( (string) constant( 'DURABL_BACKUP_DIR' ) ) );
		if ( '' === $dir || ! path_is_absolute( $dir ) ) {
			return null;
		}

		return $dir;
	}

	/** The directory's name under the private tree, minted on first use. */
	private static function name(): string {
		$stored = NetworkOptions::get( self::OPTION, '' );
		if ( self::valid( $stored ) ) {
			return $stored;
		}

		$minted = 'backups-' . bin2hex( random_bytes( 8 ) );
		$claim  = NetworkOptions::claim( self::OPTION, $minted, false );
		if ( self::valid( $claim['value'] ) ) {
			return $claim['value'];
		}

		// A stored value that is not a name: replace it rather than build a path from it.
		NetworkOptions::update( self::OPTION, $minted, false );

		return $minted;
	}

	/**
	 * Whether a stored name is safe to use as a path segment.
	 *
	 * @param mixed $name
	 */
	private static function valid( $name ): bool {
		return is_string( $name ) && 1 === preg_match( self::NAME_PATTERN, $name );
	}

	/**
	 * The directory's own `index.html` and `.htaccess`: the private tree's root carries
	 * them already, but a directory configured outside it has nothing else.
	 */
	private static function guard( string $path ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! file_exists( $path . '/index.html' ) ) {
			@file_put_contents( $path . '/index.html', '' );
		}
		if ( ! file_exists( $path . '/.htaccess' ) ) {
			@file_put_contents(
				$path . '/.htaccess',
				"# durabl: database backups — not for direct web access.\n"
				. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n"
			);
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged
	}
}
