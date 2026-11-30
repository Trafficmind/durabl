<?php
namespace Durabl\Plugin\Tools\Filesystem;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces a file atomically, with the rules every caller of such a write shares: the
 * old file's mode, owner and group are kept, nothing is written through a link, and a
 * swap that would change who can read the file is replaced by a write in place.
 */
final class AtomicFile {

	/**
	 * Write $content to a new file in $file's folder and rename it over $file, so a
	 * reader never sees a cut file and a failed write leaves $file as it was. The new
	 * file takes $file's mode, owner and group, or, when there is no $file, the folder's
	 * owner and group. Where the new file could not take the old file's mode, or the old
	 * file is readable only through its owner or group and the new file could not take
	 * them, $file is written in place instead, so the web server can still read it. The new
	 * file gets that mode while it is still empty, before any content is written to it.
	 *
	 * The new file is named `.ht.durabl-<hex>.tmp`, whatever $file is called: a name that
	 * starts with `.ht` is never served by Apache, so the content of a configuration file
	 * such as `wp-config.php` is not readable from the web while it waits for the rename.
	 *
	 * @param string $file    Absolute path of the file to replace or create.
	 * @param string $content The complete new content.
	 * @param bool   $exists  Whether $file exists now.
	 * @return bool Whether $file holds $content afterwards.
	 */
	public static function replace( string $file, string $content, bool $exists ): bool {
		try {
			$temp = dirname( $file ) . '/.ht.durabl-' . bin2hex( random_bytes( 8 ) ) . '.tmp';
		} catch ( \Exception $e ) {
			return false;
		}

		$perms = $exists ? @fileperms( $file ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$mode  = false !== $perms ? $perms & 0777 : ( defined( 'FS_CHMOD_FILE' ) ? (int) constant( 'FS_CHMOD_FILE' ) : 0644 );

		// `x` creates the file or fails, also on a link planted under that name.
		$handle = @fopen( $temp, 'xb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $handle ) {
			return false;
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors.Discouraged
		// Best effort, and before any content is written: the umask may leave the empty file
		// readable by others, and the content of `wp-config.php` must never be.
		if ( function_exists( 'chmod' ) ) {
			@chmod( $temp, $mode );
		}
		$written = strlen( $content ) === @fwrite( $handle, $content );
		$written = @fclose( $handle ) && $written;

		// Best effort: a host may disable these functions, and only root may chown.
		// A new file takes the folder's owner and group. As root, the caller has
		// already created it as the folder's owner; this covers a process in another group.
		// The `l` variants never follow a link planted under the temporary file's name.
		$source = $exists ? $file : dirname( $file );
		$group  = @filegroup( $source );
		if ( $written && false !== $group && function_exists( 'lchgrp' ) ) {
			@lchgrp( $temp, $group );
		}
		$owner = @fileowner( $source );
		if ( $written && false !== $owner && function_exists( 'lchown' ) ) {
			@lchown( $temp, $owner );
		}

		if ( $written && $exists && ! self::same_readers( $temp, $file ) ) {
			wp_delete_file( $temp );

			return false !== @file_put_contents( $file, $content, LOCK_EX );
		}

		$written = $written && @rename( $temp, $file );
		// phpcs:enable

		if ( ! $written ) {
			wp_delete_file( $temp );
		}

		return $written;
	}

	/**
	 * Whether $temp can be read by everyone who can read $file: the same mode, and,
	 * unless that mode lets anyone read, the same owner and group.
	 */
	private static function same_readers( string $temp, string $file ): bool {
		clearstatcache( true, $temp );

		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged
		$old  = @fileperms( $file );
		$new  = @fileperms( $temp );
		$same = false !== $old && false !== $new && ( $old & 0777 ) === ( $new & 0777 )
			&& ( 0 !== ( $old & 0004 )
				|| ( @fileowner( $temp ) === @fileowner( $file ) && @filegroup( $temp ) === @filegroup( $file ) ) );
		// phpcs:enable

		return $same;
	}
}
