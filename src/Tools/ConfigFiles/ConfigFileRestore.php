<?php
namespace Durabl\Plugin\Tools\ConfigFiles;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Tools\Filesystem\AtomicFile;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces the site's `.htaccess` or active `wp-config.php` with an uploaded file, verified.
 *
 * Two steps, neither of which stores the uploaded bytes anywhere:
 *
 * 1. {@see self::check()} validates the candidate and writes nothing. It answers a stateless
 *    token that binds the user, the kind, the candidate and the current file.
 * 2. {@see self::restore()} receives the same bytes and the token, re-validates everything,
 *    measures the site, writes the file atomically, measures the site again and puts the
 *    previous bytes back when the site no longer answers as before.
 *
 * Token format: `<expires>.<sha256 of the current file>.<hmac>`. The HMAC (SHA-256, keyed with
 * the `nonce` salt) covers `v1|user id|kind|sha256 of the candidate|sha256 of the current file|expires`.
 * The current file's hash travels in the clear so that a changed target (`config_file_stale`) can be
 * told from a forged or expired token; it is covered by the HMAC, so it cannot be altered.
 *
 * A missing `.htaccess` in its resolved home folder is restored too: the file is created, and a
 * rollback deletes it. Its "hash" is {@see self::ABSENT}, so a file that appears after the check,
 * even an empty one, is stale. A missing `wp-config.php` is never created: WordPress would not run.
 *
 * Every error is a fixed message: no path, file content or value.
 */
class ConfigFileRestore {

	/** Seconds a check stays valid: 15 minutes. */
	public const TOKEN_LIFETIME = 900;

	/** Seconds the restore waits for the lock. */
	private const LOCK_WAIT = 5;

	/** Time limit, in seconds, raised for the write, check and rollback window. */
	private const TIME_LIMIT = 120;

	/** What the token carries for a file that does not exist: no SHA-256 of any bytes. */
	private const ABSENT = '0000000000000000000000000000000000000000000000000000000000000000';

	/** @var ConfigFiles */
	private $files;

	/** @var ConfigFileSiteCheck */
	private $check;

	public function __construct( ConfigFiles $files, ConfigFileSiteCheck $check ) {
		$this->files = $files;
		$this->check = $check;
	}

	/**
	 * Validate a candidate without writing anything.
	 *
	 * @param string $kind    A {@see ConfigFileKind} identifier.
	 * @param string $bytes   The uploaded candidate.
	 * @param int    $user_id The current user.
	 * @return array{token: string, size: int, exists: bool}|\WP_Error `exists` is false when the file will be created.
	 */
	public function check( string $kind, string $bytes, int $user_id ) {
		if ( ! $this->serves_kind( $kind ) ) {
			return self::not_read();
		}

		$current = $this->files->snapshot( $kind, false, true );
		if ( $current instanceof \WP_Error ) {
			return self::server_file_error( $current );
		}

		$refusal = $this->refusal( $kind, $bytes, $current );
		if ( null !== $refusal ) {
			return $refusal;
		}

		return array(
			'token'  => $this->token( $user_id, $kind, $bytes, self::state_hash( $current ), $this->now() + self::TOKEN_LIFETIME ),
			'size'   => strlen( $bytes ),
			'exists' => $current['exists'],
		);
	}

	/**
	 * Replace the file, verify the site and roll back when it stops answering as before.
	 *
	 * @param string $kind    A {@see ConfigFileKind} identifier.
	 * @param string $bytes   The same candidate that was checked.
	 * @param string $token   The token {@see self::check()} issued.
	 * @param int    $user_id The current user.
	 * @return string|\WP_Error `restored` on success.
	 */
	public function restore( string $kind, string $bytes, string $token, int $user_id ) {
		if ( $this->is_root() ) {
			return self::unavailable();
		}
		if ( ! $this->serves_kind( $kind ) ) {
			return self::not_read();
		}

		$result = $this->locked(
			function () use ( $kind, $bytes, $token, $user_id ) {
				return $this->restore_locked( $kind, $bytes, $token, $user_id );
			}
		);

		return $result;
	}

	/**
	 * Everything that runs under the lock.
	 *
	 * @return string|\WP_Error
	 */
	private function restore_locked( string $kind, string $bytes, string $token, int $user_id ) {
		$current = $this->files->snapshot( $kind, false, true );
		if ( $current instanceof \WP_Error ) {
			return self::server_file_error( $current );
		}

		$invalid = $this->token_error( $token, $user_id, $kind, $bytes, self::state_hash( $current ) );
		if ( null !== $invalid ) {
			return $invalid;
		}
		$refusal = $this->refusal( $kind, $bytes, $current );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$baseline = $this->check->probe();
		if ( ! ConfigFileSiteCheck::healthy( $baseline ) ) {
			return self::unverifiable();
		}

		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( self::TIME_LIMIT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- Best effort: a host may disable it, and the restore must not stop between the write and the rollback.
		}

		// Asked on the live file first: a cache that cannot be refreshed (`opcache.restrict_api`)
		// would let the checks below measure the old file, so nothing is written then.
		if ( ! $this->refresh_opcache( $kind, $current['path'] ) ) {
			return self::unverifiable();
		}

		// The baseline probe can take a minute: read the file again right before the write, so the
		// bytes that are replaced, and put back on a rollback, are the ones the token was issued for.
		$fresh = $this->files->snapshot( $kind, false, true );
		if ( $fresh instanceof \WP_Error ) {
			return self::server_file_error( $fresh );
		}
		if ( ! hash_equals( $this->current_hash( $token ), self::state_hash( $fresh ) ) ) {
			return self::stale();
		}
		$path     = $fresh['path'];
		$original = $fresh['exists'] ? $fresh['bytes'] : null;

		if ( ! $this->write( $path, $bytes, null !== $original ) ) {
			return $this->after_failed_write( $kind, $path, $bytes, $original, $baseline );
		}

		if ( ! $this->refresh_opcache( $kind, $path ) ) {
			return $this->roll_back( $kind, $path, $original, $baseline, self::unverifiable() );
		}

		if ( ConfigFileSiteCheck::matches( $baseline, $this->check->probe(), ConfigFileSiteCheck::may_start_working( $kind ) ) ) {
			$now = $this->files->snapshot( $kind );
			// A concurrent writer replaced the file after ours: leave their write alone.
			return ( ! $now instanceof \WP_Error && $now['bytes'] === $bytes ) ? 'restored' : self::uncertain();
		}

		// A file that cannot be read back may be someone else's now: do not write over it.
		$now = $this->files->snapshot( $kind );
		if ( $now instanceof \WP_Error || $now['bytes'] !== $bytes ) {
			return self::uncertain();
		}

		return $this->roll_back(
			$kind,
			$path,
			$original,
			$baseline,
			ApiError::unprocessable( 'config_file_rejected', Sentences::join( __( 'The site stopped working with the selected file', 'durabl' ), self::put_back( $original ) ) )
		);
	}

	/**
	 * Answer a write that failed. The swap by rename leaves the file as it was, but the in-place
	 * write ({@see AtomicFile::replace()}) empties the file first, so a short write (a full disk,
	 * the owner's quota) can leave it cut off. A creation only renames and leaves no remnant, so a
	 * file found after a failed creation is someone else's. The file is read again: still the previous bytes
	 * means nothing changed; the start of the candidate (empty included) is this write's remnant
	 * and is put back; anything else, or a read that fails, may be someone else's and is left alone.
	 *
	 * @param string|null                                  $original The previous bytes, null when there was no file.
	 * @param array<string, array{status: int, page: bool}> $baseline The probe taken before the write.
	 * @return \WP_Error
	 */
	private function after_failed_write( string $kind, string $path, string $bytes, ?string $original, array $baseline ) {
		$now = $this->files->snapshot( $kind, true, true );
		if ( $now instanceof \WP_Error ) {
			return self::uncertain();
		}
		// A creation only ever renames, so it leaves no remnant: a file there now is someone else's.
		if ( null === $original ) {
			return $now['exists'] ? self::uncertain() : self::not_written_unchanged();
		}
		if ( ! $now['exists'] ) {
			return self::uncertain();
		}
		if ( $now['bytes'] === $original ) {
			return self::not_written_unchanged();
		}
		if ( (string) substr( $bytes, 0, strlen( $now['bytes'] ) ) !== $now['bytes'] ) {
			return self::uncertain();
		}

		return $this->roll_back(
			$kind,
			$path,
			$original,
			$baseline,
			ApiError::internal( 'config_file_not_written', Sentences::join( __( 'The file could not be written', 'durabl' ), self::put_back( $original ) ) )
		);
	}

	/**
	 * Put the previous bytes back, or delete the file this restore created, and measure the site again.
	 *
	 * @param string|null                                  $original The previous bytes, null when there was no file.
	 * @param array<string, array{status: int, page: bool}> $baseline The probe taken before the write.
	 * @param \WP_Error                                    $put_back The answer when the previous state is back and the site passes again.
	 * @return \WP_Error
	 */
	private function roll_back( string $kind, string $path, ?string $original, array $baseline, \WP_Error $put_back ) {
		$reverted = null === $original ? $this->remove( $path ) : $this->write( $path, $original, true );
		$restored = $reverted && $this->refresh_opcache( $kind, $path );
		if ( ! $restored || ! ConfigFileSiteCheck::matches( $baseline, $this->check->probe() ) ) {
			return self::uncertain();
		}

		return $put_back;
	}

	/**
	 * Run the callback under the network-wide restore lock.
	 *
	 * A database that cannot take advisory locks runs it unlocked, as the other settings saves
	 * do: the lock is cooperative and cannot serialise core or the host in any case.
	 *
	 * @param callable(): (string|\WP_Error) $callback
	 * @return string|\WP_Error
	 */
	protected function locked( callable $callback ) {
		$attempt = NamedLock::attempt_network( 'config_file_restore', self::LOCK_WAIT, $callback );
		if ( $attempt->busy() ) {
			return ApiError::precondition( 'config_file_busy', Sentences::join( __( 'Another restore of a configuration file is running', 'durabl' ), __( 'Try again in a minute', 'durabl' ) ) );
		}

		return $attempt->unsupported() ? $callback() : ( $attempt->result() ?? self::uncertain() );
	}

	/** Write the file atomically; $exists is false when it is created. */
	protected function write( string $path, string $bytes, bool $exists ): bool {
		return AtomicFile::replace( $path, $bytes, $exists );
	}

	/** Delete the file a restore created. True when it is gone. */
	protected function remove( string $path ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- A failure is answered by the check below; no warning may reach the response. `wp_delete_file()` reports nothing before WordPress 6.0.
		@unlink( $path );
		clearstatcache( true, $path );

		return ! file_exists( $path ) && ! is_link( $path );
	}

	/**
	 * Make PHP read `wp-config.php` again. True when nothing needs refreshing or the refresh worked.
	 */
	protected function refresh_opcache( string $kind, string $path ): bool {
		if ( ConfigFileKind::WP_CONFIG !== $kind || ! function_exists( 'opcache_invalidate' ) ) {
			return true;
		}
		$enabled = 'cli' === PHP_SAPI ? ini_get( 'opcache.enable_cli' ) : ini_get( 'opcache.enable' );
		if ( ! filter_var( $enabled, FILTER_VALIDATE_BOOLEAN ) ) {
			return true;
		}

		return @opcache_invalidate( $path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A restricted API warns; the answer is what counts, and no warning may reach the response.
	}

	/** Whether a restore of this kind can take effect: `.htaccess` only on a server that reads it. */
	private function serves_kind( string $kind ): bool {
		return ConfigFileKind::HTACCESS !== $kind || $this->reads_htaccess();
	}

	/** Whether the web server reads `.htaccess` files. */
	protected function reads_htaccess(): bool {
		return ConfigFileRestorePolicy::server_reads_htaccess();
	}

	/** The current time as a Unix timestamp. */
	protected function now(): int {
		return time();
	}

	/** Whether PHP runs as root, which would write through links the checks cannot see. */
	protected function is_root(): bool {
		return function_exists( 'posix_geteuid' ) && 0 === posix_geteuid();
	}

	/**
	 * The shared refusals of both steps.
	 *
	 * @param array{filename: string, bytes: string, path: string, exists: bool} $current
	 */
	private function refusal( string $kind, string $bytes, array $current ): ?\WP_Error {
		// "Identical to the current one" would describe a file that does not exist.
		if ( ! $current['exists'] && '' === $bytes ) {
			return ApiError::unprocessable( 'config_file_empty', __( 'The selected file is empty', 'durabl' ) );
		}

		$refusal = ConfigFileCandidate::refusal( $kind, $bytes, $current['bytes'], ConfigFileCandidate::running(), $current['exists'] );
		if ( null !== $refusal ) {
			return $refusal;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The question is whether this process can replace the file, not whether WordPress' filesystem API can.
		if ( ( $current['exists'] && ! is_writable( $current['path'] ) ) || ! is_writable( dirname( $current['path'] ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
			return ApiError::precondition( 'config_file_not_writable', Sentences::join( __( 'Durabl cannot write this file on this server', 'durabl' ), __( 'Restore it through your hosting provider', 'durabl' ) ) );
		}

		return null;
	}

	private function token( int $user_id, string $kind, string $bytes, string $current_hash, int $expires ): string {
		return $expires . '.' . $current_hash . '.' . $this->mac( $user_id, $kind, $bytes, $current_hash, $expires );
	}

	private function mac( int $user_id, string $kind, string $bytes, string $current_hash, int $expires ): string {
		$payload = implode( '|', array( 'v1', $user_id, $kind, hash( 'sha256', $bytes ), $current_hash, $expires ) );

		return hash_hmac( 'sha256', $payload, wp_salt( 'nonce' ) );
	}

	/**
	 * What the token carries for the live file: its SHA-256, or {@see self::ABSENT} when there is none.
	 *
	 * @param array{bytes: string, exists: bool} $file
	 */
	private static function state_hash( array $file ): string {
		return $file['exists'] ? hash( 'sha256', $file['bytes'] ) : self::ABSENT;
	}

	/** Why the token cannot be used for these bytes and this live file, or null when it can. */
	private function token_error( string $token, int $user_id, string $kind, string $bytes, string $current_hash ): ?\WP_Error {
		$expired = ApiError::precondition( 'config_file_check_expired', Sentences::join( __( 'The check of this file expired', 'durabl' ), __( 'Choose the file again', 'durabl' ) ) );

		if ( 1 !== preg_match( '/\A(\d{1,12})\.([0-9a-f]{64})\.([0-9a-f]{64})\z/', $token, $m ) ) {
			return $expired;
		}
		$expires = (int) $m[1];
		if ( ! hash_equals( $this->mac( $user_id, $kind, $bytes, $m[2], $expires ), $m[3] ) || $expires < $this->now() ) {
			return $expired;
		}
		if ( ! hash_equals( $current_hash, $m[2] ) ) {
			return self::stale();
		}

		return null;
	}

	/** The hash of the current file that a token which passed {@see self::token_error()} carries. */
	private function current_hash( string $token ): string {
		return explode( '.', $token )[1];
	}

	/** The sentence that says the previous state is back: the previous file, or no file. */
	private static function put_back( ?string $original ): string {
		return null === $original ? __( 'The new file was removed again', 'durabl' ) : __( 'The previous file was put back', 'durabl' );
	}

	private static function not_written_unchanged(): \WP_Error {
		return ApiError::internal( 'config_file_not_written', Sentences::join( __( 'The file could not be written', 'durabl' ), __( 'The current file was not changed', 'durabl' ) ) );
	}

	private static function stale(): \WP_Error {
		return ApiError::precondition( 'config_file_stale', Sentences::join( __( 'The current file changed after the check', 'durabl' ), __( 'Choose the file again', 'durabl' ) ) );
	}

	private static function not_read(): \WP_Error {
		return ApiError::precondition( 'config_file_not_read', Sentences::join( __( 'This web server does not read .htaccess files', 'durabl' ), __( 'Restoring this file would have no effect', 'durabl' ) ) );
	}

	private static function unavailable(): \WP_Error {
		return ApiError::precondition( 'config_file_unavailable', __( 'Durabl does not replace files while PHP runs as the system administrator account', 'durabl' ) );
	}

	/**
	 * Rewrite a snapshot error so that it names the server's file, not the uploaded one.
	 *
	 * The snapshot messages are written for the export, where "the selected file" is the site's file.
	 * The code and the status are kept.
	 */
	private static function server_file_error( \WP_Error $error ): \WP_Error {
		switch ( $error->get_error_code() ) {
			case 'config_file_missing':
				return ApiError::not_found( 'config_file_missing', __( 'The current file was not found on the server', 'durabl' ) );
			case 'config_file_unavailable':
				return ApiError::precondition( 'config_file_unavailable', __( 'The current file on the server is not available in this environment', 'durabl' ) );
			case 'config_file_conflict':
				return ApiError::precondition( 'config_file_conflict', Sentences::join( __( 'The current file on the server changed while it was read', 'durabl' ), __( 'Try again', 'durabl' ) ) );
			case 'config_file_too_large':
				return ApiError::too_large( 'config_file_too_large', __( 'The current file on the server exceeds the 1 MiB limit', 'durabl' ) );
			default:
				return $error;
		}
	}

	private static function unverifiable(): \WP_Error {
		return ApiError::precondition( 'config_file_unverifiable', Sentences::join( __( 'Durabl cannot confirm that the site works right now, so nothing was changed', 'durabl' ), __( 'Restore the file through your hosting provider', 'durabl' ) ) );
	}

	private static function uncertain(): \WP_Error {
		return ApiError::internal( 'config_file_uncertain', Sentences::join( __( 'The site may not work correctly', 'durabl' ), __( 'Restore the copy you exported earlier through your hosting provider', 'durabl' ) ) );
	}
}
