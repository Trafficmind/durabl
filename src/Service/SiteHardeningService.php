<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Hardening\FolderProtection;
use Durabl\Plugin\Hardening\FolderProtectionProbe;
use Durabl\Plugin\Hardening\HardeningSettings;
use Durabl\Plugin\Hardening\ReadmeFile;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;
use Durabl\Plugin\Tools\LockAttempt;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Site hardening: the stored switches, and the file changes the two
 * file-based switches make when they are turned on or off.
 *
 * A switch is stored only once its file change succeeded, so the stored state never
 * claims a protection the filesystem does not have. Folder protection is refused, with
 * nothing written, where {@see FolderProtection::refusal()} objects.
 */
class SiteHardeningService {

	/** Serialises saves: every save rewrites the whole option and may edit files. */
	private const LOCK_NAME = 'site_hardening';

	/** Covers a save in flight, folder check included. */
	private const LOCK_TIMEOUT_SECONDS = 30;

	/** In the private storage root; serialises the saves of one server, taken before the network lock. */
	private const LOCK_FILE = 'site-hardening.lock';

	/** The lock file's outcome when it could not be opened or created. */
	private const LOCK_FILE_UNOPENED = 'unopened';

	/** Pause between two attempts at the lock file. */
	private const LOCK_FILE_RETRY_MICROSECONDS = 100000;

	/** The switches whose save changes files: they must never be saved unserialised. */
	private const FILE_SWITCHES = array(
		HardeningSettings::PROTECT_SYSTEM_FOLDERS,
		HardeningSettings::REMOVE_README,
	);

	/** @var FolderProtectionProbe */
	private $probe;

	public function __construct( FolderProtectionProbe $probe ) {
		$this->probe = $probe;
	}

	/**
	 * Every switch with its stored state.
	 *
	 * @return array<string, bool>
	 */
	public function get(): array {
		return HardeningSettings::all();
	}

	/**
	 * Apply and store the given switches in order, stopping at the first that fails;
	 * the ones before it stay saved. Every save takes the lock file first and the network
	 * lock second, so two saves are serialised by whichever of the two they can both take.
	 * A save refused by a lock another save holds changes nothing. A save that neither lock
	 * can serialise is stored only when it names no file-based switch.
	 *
	 * @param array<string, bool> $changes Switch name => wanted state.
	 * @return array<string, bool>|\WP_Error Every switch after the write.
	 */
	public function update( array $changes ) {
		$handle = $this->open_lock_file();
		$file   = null === $handle ? self::LOCK_FILE_UNOPENED : $this->lock_file( $handle );

		try {
			if ( LockAttempt::BUSY === $file ) {
				return self::busy();
			}

			try {
				return $this->update_under_network_lock( $changes, $file );
			} finally {
				if ( null !== $handle && LockAttempt::ACQUIRED === $file ) {
					flock( $handle, LOCK_UN );
				}
			}
		} finally {
			if ( null !== $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a lock handle, not a file read.
			}
		}
	}

	/**
	 * {@see self::update()} once the lock file was taken or found unavailable. With the
	 * lock file held, the network lock contends only with saves on other servers; its wait
	 * comes on top of the lock file's, so one save can wait up to twice the timeout.
	 *
	 * @param array<string, bool> $changes
	 * @param string              $file    The lock file's outcome: acquired, unsupported or unopened.
	 * @return array<string, bool>|\WP_Error
	 */
	private function update_under_network_lock( array $changes, string $file ) {
		$attempt = NamedLock::attempt_network(
			self::LOCK_NAME,
			self::LOCK_TIMEOUT_SECONDS,
			function () use ( $changes ) {
				return $this->store( $changes );
			}
		);
		$result  = $attempt->result();
		if ( $attempt->acquired() && null !== $result ) {
			return $result;
		}
		if ( $attempt->busy() ) {
			return self::busy();
		}

		// The database cannot take the lock: no advisory locks, or the query failed.
		if ( LockAttempt::ACQUIRED === $file ) {
			return $this->store( $changes );
		}

		return $this->update_unserialised( $changes, $file );
	}

	/**
	 * {@see self::update()} with no lock at all. A file change racing another save could
	 * leave a switch stored as on while its rules are gone, so a file-based switch is
	 * refused and nothing is changed.
	 *
	 * @param array<string, bool> $changes
	 * @param string              $file    Why the lock file is unavailable: unsupported or unopened.
	 * @return array<string, bool>|\WP_Error
	 */
	private function update_unserialised( array $changes, string $file ) {
		if ( array() === array_intersect_key( $changes, array_flip( self::FILE_SWITCHES ) ) ) {
			return $this->store( $changes );
		}

		$unopened = self::LOCK_FILE_UNOPENED === $file;
		Logger::log_warning(
			'A Site hardening switch that changes files was not saved: neither the database lock nor the lock file was available.',
			array(
				'path'   => self::lock_file_path(),
				'reason' => $unopened ? 'the lock file could not be opened' : 'the file system refused the lock',
			)
		);

		return ApiError::precondition(
			'site_hardening_lock_unavailable',
			$unopened
				? __( 'The Site hardening lock file could not be created, so nothing was changed. Check that the web server can write to the plugin data folder in the content directory.', 'durabl' )
				: __( 'The file system does not support file locks, and the database does not support named locks. No changes were made. Ask your hosting provider to enable file locking for the content directory or MySQL named locks.', 'durabl' )
		);
	}

	/** Where the lock file lives. */
	private static function lock_file_path(): string {
		return PrivateStorage::root() . '/' . self::LOCK_FILE;
	}

	/**
	 * The lock file in the private storage tree, opened for locking; null when it cannot be.
	 *
	 * @return resource|null
	 */
	private function open_lock_file() {
		PrivateStorage::ensure_dir( '' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- a lock handle; 'c' creates the file without truncating it.
		$handle = @fopen( self::lock_file_path(), 'c' );

		return false === $handle ? null : $handle;
	}

	/**
	 * Takes an exclusive lock on `$handle`, retrying until the timeout.
	 *
	 * @param resource $handle
	 * @return string {@see LockAttempt::ACQUIRED}, {@see LockAttempt::BUSY}, or
	 *                {@see LockAttempt::UNSUPPORTED} when the file system refuses locks.
	 */
	private function lock_file( $handle ): string {
		$deadline = microtime( true ) + $this->lock_file_timeout();

		do {
			$would_block = 0;
			if ( $this->try_lock_file( $handle, $would_block ) ) {
				return LockAttempt::ACQUIRED;
			}
			// Without `$would_block` a failure is the file system refusing locks, unless
			// PHP never reports it; there it can only be read as another holder.
			if ( 0 === $would_block && $this->reports_would_block() ) {
				return LockAttempt::UNSUPPORTED;
			}
			usleep( self::LOCK_FILE_RETRY_MICROSECONDS );
		} while ( microtime( true ) < $deadline );

		return LockAttempt::BUSY;
	}

	/**
	 * One non-blocking attempt at an exclusive lock on `$handle`.
	 *
	 * @param resource $handle
	 * @param int      $would_block Set when another handle holds the lock.
	 */
	protected function try_lock_file( $handle, &$would_block ): bool {
		return flock( $handle, LOCK_EX | LOCK_NB, $would_block );
	}

	/** Whether PHP reports a contended `flock()` through its third argument: not on Windows. */
	protected function reports_would_block(): bool {
		return '\\' !== DIRECTORY_SEPARATOR;
	}

	/** How long a save waits for the lock file, in seconds. */
	protected function lock_file_timeout(): float {
		return (float) self::LOCK_TIMEOUT_SECONDS;
	}

	private static function busy(): \WP_Error {
		return ApiError::precondition(
			'site_hardening_busy',
			__( 'Another Site hardening change is still being saved. Try again in a moment.', 'durabl' )
		);
	}

	/**
	 * Apply and store the switches over the option as stored now.
	 *
	 * @param array<string, mixed> $changes Switch name => value, read as a bool.
	 * @return array<string, bool>|\WP_Error
	 */
	private function store( array $changes ) {
		// This request may have read the option before it waited; decide from what the
		// previous save stored.
		NetworkOptions::flush_cache( HardeningSettings::OPTION );

		foreach ( HardeningSettings::SWITCHES as $name ) {
			if ( ! array_key_exists( $name, $changes ) ) {
				continue;
			}

			$enabled = (bool) $changes[ $name ];
			$error   = $this->apply( $name, $enabled );

			if ( null !== $error ) {
				return $error;
			}

			if ( ! HardeningSettings::set( $name, $enabled ) ) {
				return ApiError::internal( 'site_hardening_not_saved' );
			}
		}

		return $this->get();
	}

	private function apply( string $name, bool $enabled ): ?\WP_Error {
		if ( HardeningSettings::PROTECT_SYSTEM_FOLDERS === $name ) {
			return $enabled ? $this->protect_folders() : $this->unprotect_folders();
		}

		if ( HardeningSettings::REMOVE_README === $name && $enabled && ! ReadmeFile::remove() ) {
			Logger::log_warning( 'readme.html could not be deleted.', array( 'path' => ReadmeFile::path() ) );

			return ApiError::precondition(
				'readme_not_removed',
				__( 'The readme.html file could not be deleted. Check that the web server can write to the WordPress root folder.', 'durabl' )
			);
		}

		return null;
	}

	private function protect_folders(): ?\WP_Error {
		if ( ! FolderProtection::supported() ) {
			return ApiError::precondition(
				'folder_protection_unsupported',
				__( 'This web server does not read .htaccess files, so the folders cannot be protected from WordPress. Add a rule that denies PHP files in wp-includes and in the uploads folder to the server configuration.', 'durabl' )
			);
		}

		$refusal = FolderProtection::refusal();
		if ( null !== $refusal ) {
			Logger::log_warning( 'The folder protection rules were not written: the targets are unsafe or unknown.', array( 'reason' => $refusal ) );

			return self::refused( $refusal );
		}

		$was_on = HardeningSettings::enabled( HardeningSettings::PROTECT_SYSTEM_FOLDERS );

		if ( ! FolderProtection::apply() ) {
			// A first, half-written set would protect one folder under a switch reported
			// off. Rules already in force under a switch that is on are kept.
			if ( ! $was_on ) {
				FolderProtection::remove();
			}
			Logger::log_warning( 'The folder protection rules could not be written.' );

			return ApiError::precondition(
				'folder_protection_not_written',
				__( 'The protection rules could not be written. Check that the web server can write to the wp-includes and uploads folders.', 'durabl' )
			);
		}

		$verdict = $this->probe->verify();

		if ( FolderProtectionProbe::UNKNOWN === $verdict ) {
			Logger::log_warning( 'The folder protection rules were written but could not be checked over loopback.' );

			return null;
		}

		if ( FolderProtectionProbe::VERIFIED === $verdict ) {
			return null;
		}

		// Rules that break or do not protect the folders must not stay in force.
		if ( ! FolderProtection::remove() ) {
			Logger::log_error( 'The folder protection rules fail on this web server and could not be removed.' );
		} else {
			Logger::log_warning( 'The folder protection rules fail on this web server and were removed.' );
		}

		if ( $was_on ) {
			HardeningSettings::set( HardeningSettings::PROTECT_SYSTEM_FOLDERS, false );
		}

		return ApiError::precondition(
			'folder_protection_not_applied',
			__( 'The web server does not apply the protection rules correctly, so they were removed and the switch was left off. Ask your hosting provider to allow access rules in .htaccess files (AllowOverride AuthConfig), or add a rule that denies PHP files in wp-includes and in the uploads folder to the server configuration.', 'durabl' )
		);
	}

	/**
	 * The answer for a {@see FolderProtection::refusal()}: nothing was written and the
	 * switch keeps its stored state.
	 */
	private static function refused( string $refusal ): \WP_Error {
		if ( FolderProtection::UPLOADS_UNRESOLVED === $refusal ) {
			return ApiError::precondition(
				'folder_protection_uploads_unknown',
				__( 'WordPress did not report the uploads folder, so it cannot be protected and nothing was written. Check the uploads folder settings and try again.', 'durabl' )
			);
		}

		if ( FolderProtection::LINKED_FILE === $refusal ) {
			return ApiError::precondition(
				'folder_protection_unsafe_target',
				__( 'An .htaccess file in a folder to protect is a symbolic link, and writing through it would change the file it points to, so nothing was written. Replace the link with a regular file and try again.', 'durabl' )
			);
		}

		return ApiError::precondition(
			'folder_protection_unsafe_target',
			__( 'A folder to protect is, or contains, the WordPress folder, wp-admin, wp-content, the plugins folder or the themes folder. Denying PHP files there would break the site, so nothing was written. Give the uploads folder a folder of its own and try again.', 'durabl' )
		);
	}

	private function unprotect_folders(): ?\WP_Error {
		if ( FolderProtection::remove() ) {
			return null;
		}

		if ( FolderProtection::has_linked_file() ) {
			Logger::log_warning( 'The folder protection rules were not removed: an .htaccess file is a symbolic link.', array( 'reason' => FolderProtection::LINKED_FILE ) );

			return ApiError::precondition(
				'folder_protection_not_removed',
				__( 'An .htaccess file in a protected folder is a symbolic link, and removing the rules through it would change the file it points to, so the rules were not removed. Replace the link with a regular file and try again.', 'durabl' )
			);
		}

		Logger::log_warning( 'The folder protection rules could not be removed.' );

		return ApiError::precondition(
			'folder_protection_not_removed',
			__( 'The protection rules could not be removed. Check that the web server can write to the .htaccess files in the wp-includes and uploads folders.', 'durabl' )
		);
	}
}
