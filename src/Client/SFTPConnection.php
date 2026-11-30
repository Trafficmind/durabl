<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Service\CdnSettingsService;
use Durabl\Plugin\Vendor\phpseclib3\Net\SFTP;

defined( 'ABSPATH' ) || exit;

// Exception messages here are developer-facing (caught + logged by the sync
// service, never echoed to the browser), so they need no output escaping.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Thin SFTP transport for the CDN file sync, backed by phpseclib3 (pure PHP — no
 * ext-ssh2, so it works on any host).
 *
 * Credentials are read lazily from the CDN storage descriptor
 * ({@see CdnSettingsService::get_storage()}) — the `host`/`port`/`username`/
 * `password` the platform returned when delivery was enabled (never hard-coded,
 * never logged). One {@see SFTP} session is opened on first use and reused for
 * every upload/delete in the run — connect once, transfer many. Unlike the HTTP
 * clients in this directory it does NOT extend {@see AbstractConnection} (that
 * is WP-HTTP over the platform; this is a different protocol).
 *
 * Failures raise {@see SftpException}: a connect/auth failure
 * ({@see SftpConnectException}, {@see SftpAuthException}) aborts the whole run, also
 * when a session is opened again mid-run; a per-file upload/delete failure is caught
 * by the caller so the rest of the batch still proceeds. A session the server or the network dropped is opened
 * again once for the transfer that found it gone ({@see self::with_session()}), so
 * one lost connection does not fail every file left in the step.
 */
class SFTPConnection {

	private const DEFAULT_PORT = 22;
	private const TIMEOUT      = 20;

	/** @var CdnSettingsService */
	private $settings;

	/** @var SFTP|null */
	private $sftp;

	/**
	 * Remote directories already ensured this session, so recursive mkdir runs
	 * once per directory rather than once per file.
	 *
	 * @var array<string,true>
	 */
	private $ensured_dirs = array();

	public function __construct( CdnSettingsService $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Whether the storage descriptor carries the SFTP credentials a session needs
	 * — host, username, and password. The sync refuses to start otherwise.
	 *
	 * A bare `count()` is not enough: a descriptor read without a plaintext password
	 * stores the `storage_id` and the delivery host before any usable SFTP
	 * credentials exist. Gate on the
	 * exact fields {@see self::connect()} reads, so an unconfigured sync fails with
	 * a clean "not configured" error rather than a downstream connect/auth failure.
	 */
	public function is_configured(): bool {
		$storage = $this->settings->get_storage();

		return '' !== (string) ( $storage['host'] ?? '' )
			&& '' !== (string) ( $storage['username'] ?? '' )
			&& '' !== $this->settings->sftp_password();
	}

	/**
	 * Upload a local file to `$rel_path` under the configured base path, creating
	 * intermediate remote directories as needed.
	 *
	 * @throws SftpException on a missing local file or a transfer failure.
	 */
	public function upload( string $local_abs, string $rel_path ): void {
		if ( ! is_file( $local_abs ) ) {
			throw new SftpException( 'Local file missing: ' . $rel_path );
		}

		$this->put( $rel_path, $local_abs, true );
	}

	/**
	 * Upload `$body` to `$rel_path` — the same transfer as {@see self::upload()} for a file
	 * whose remote copy is not its local bytes. Exists for the stylesheets
	 * {@see \Durabl\Plugin\Service\CdnCssRewriter} transforms on the way up. Only for
	 * content already in memory and known to be small; anything on disk stays with
	 * `upload()`, which streams it.
	 *
	 * @throws SftpException on a transfer failure.
	 */
	public function upload_contents( string $rel_path, string $body ): void {
		$this->put( $rel_path, $body, false );
	}

	/**
	 * The transfer both upload paths share: resolve the remote path, make its directory,
	 * then write.
	 *
	 * The write is tried first. Some SFTP servers reject re-opening an existing file with
	 * the truncate flag (returning SSH_FX_BAD_MESSAGE), so a refused write over a file
	 * that exists is retried once after deleting it, which works on any server. Asking
	 * first would cost a round trip per file for nothing: object keys carry a content
	 * fingerprint, so the target almost never exists.
	 *
	 * @param string $source     A local absolute path, or the bytes themselves.
	 * @param bool   $local_file Whether `$source` is a path (streamed) or content.
	 * @throws SftpException on a transfer failure.
	 *
	 * TODO: Upload in batches once the storage server can unpack them. The push is bound by
	 * the server's fixed cost per file, not by bytes or by this client: it fsyncs every file
	 * before acknowledging it and serves the open and close requests of one SFTP session one
	 * at a time, so a file costs 5-13 ms whatever is sent (75 files/s measured). Neither
	 * pipelining requests on one session nor two parallel sessions changes that. A prototype
	 * that sends up to 8 MB of files as one tar, which the server unpacks, validates entry by
	 * entry, syncs to disk once and reports per entry, pushed 2,500 files in 3.7 s instead
	 * of 33 s with the same durability. It needs the server change first and a capability
	 * flag on the storage descriptor, with the per-file path kept for servers without it.
	 */
	private function put( string $rel_path, string $source, bool $local_file ): void {
		$this->with_session(
			function () use ( $rel_path, $source, $local_file ): void {
				$this->put_once( $rel_path, $source, $local_file );
			}
		);
	}

	/** One attempt of {@see self::put()} on the current session. */
	private function put_once( string $rel_path, string $source, bool $local_file ): void {
		$sftp   = $this->connect();
		$remote = $this->remote_path( $rel_path );

		$this->ensure_dir( \dirname( $remote ) );

		// The write's own status is read at once: the `stat` and the delete below are
		// requests too and replace it, so a refusal such as a full storage would surface
		// as their answer instead.
		$written = $this->write( $sftp, $remote, $source, $local_file );
		$error   = $written ? '' : $this->server_error( $sftp );

		if ( ! $written && $sftp->file_exists( $remote ) ) {
			$sftp->delete( $remote, false );
			$written = $this->write( $sftp, $remote, $source, $local_file );
			$error   = $written ? '' : $this->server_error( $sftp );
		}

		if ( ! $written ) {
			throw self::refused( 'Upload failed: ' . $rel_path, $error );
		}
	}

	/** One write of `$source` to `$remote`, streamed from disk when it is a local file. */
	private function write( SFTP $sftp, string $remote, string $source, bool $local_file ): bool {
		return $local_file
			? $sftp->put( $remote, $source, SFTP::SOURCE_LOCAL_FILE )
			: $sftp->put( $remote, $source );
	}

	/**
	 * Delete `$rel_path` from the remote. A file that is already absent counts as
	 * success (the desired end state is "not there").
	 *
	 * @throws SftpException on a transfer failure of an existing file.
	 */
	public function delete( string $rel_path ): void {
		$this->with_session(
			function () use ( $rel_path ): void {
				$sftp   = $this->connect();
				$remote = $this->remote_path( $rel_path );

				if ( ! $sftp->file_exists( $remote ) ) {
					return;
				}

				if ( ! $sftp->delete( $remote, false ) ) {
					throw self::refused( 'Delete failed: ' . $rel_path, $this->server_error( $sftp ) );
				}
			}
		);
	}

	/**
	 * Run one transfer, opening the session again once when it was lost under it.
	 *
	 * A dropped session either throws from phpseclib (a closed connection) or makes
	 * every later request fail with a bad message, and the session stayed cached, so
	 * every file left in the step failed and spent one of its attempts. Now the session
	 * is discarded and the transfer tried once more on a new one. Anything phpseclib
	 * throws comes out as {@see SftpException}, which the push handles per file.
	 *
	 * A new session that cannot be opened surfaces as {@see SftpConnectException} or
	 * {@see SftpAuthException}, not as the file's failure.
	 *
	 * @param callable():void $work
	 * @throws SftpException when the transfer fails on a live or a new session.
	 */
	private function with_session( callable $work ): void {
		for ( $attempt = 1; ; ++$attempt ) {
			try {
				$work();
				return;
			} catch ( SftpException $e ) {
				if ( $attempt > 1 || ! $this->session_lost() ) {
					throw $e;
				}
			} catch ( \Throwable $e ) {
				if ( $attempt > 1 ) {
					$this->forget_session();
					throw new SftpException( 'SFTP transfer failed: ' . $e->getMessage(), 0, $e );
				}
			}
			$this->forget_session();
		}
	}

	/** Whether a session was open and is no longer connected. */
	private function session_lost(): bool {
		return null !== $this->sftp && ! $this->sftp->isConnected();
	}

	/** Drop the cached session without talking to a server that may be gone. */
	private function forget_session(): void {
		if ( null !== $this->sftp ) {
			try {
				$this->sftp->disconnect();
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the session is gone either way.
			}
		}
		$this->sftp         = null;
		$this->ensured_dirs = array();
	}

	/**
	 * Eagerly open (and authenticate) the session so a connect/auth failure
	 * surfaces up front rather than on the first upload/delete. Idempotent —
	 * the session is reused if already open.
	 *
	 * @throws SftpAuthException when the server refuses the credentials.
	 * @throws SftpConnectException when unconfigured, or on connect failure.
	 */
	public function open(): void {
		$this->connect();
	}

	/**
	 * Close the session. Safe to call when never connected.
	 */
	public function disconnect(): void {
		if ( null !== $this->sftp ) {
			$this->sftp->disconnect();
			$this->sftp         = null;
			$this->ensured_dirs = array();
		}
	}

	/**
	 * Open (once) and return the authenticated SFTP session.
	 *
	 * @throws SftpAuthException when the server refuses the credentials.
	 * @throws SftpConnectException when unconfigured, or on connect failure.
	 */
	protected function connect(): SFTP {
		if ( null !== $this->sftp ) {
			return $this->sftp;
		}

		if ( ! $this->is_configured() ) {
			throw new SftpConnectException( 'SFTP is not configured.' );
		}

		$storage = $this->settings->get_storage();
		$host    = (string) ( $storage['host'] ?? '' );
		$port    = (int) ( $storage['port'] ?? self::DEFAULT_PORT );
		$user    = (string) ( $storage['username'] ?? '' );
		$pass    = $this->settings->sftp_password();

		try {
			$sftp = new SFTP( $host, $port > 0 ? $port : self::DEFAULT_PORT );
			$sftp->setTimeout( self::TIMEOUT );

			// Verify the server host key BEFORE login: the SSH transport handshake
			// (key exchange, host-key signature) completes before password auth, so
			// checking here means the SFTP password is never sent to an unverified
			// (possibly MITM) host.
			$this->verify_host_key( $sftp, $host );

			if ( ! $sftp->login( $user, $pass ) ) {
				throw new SftpAuthException( 'SFTP authentication failed.' );
			}
		} catch ( SftpException $e ) {
			throw $e;
		} catch ( \Throwable $e ) {
			throw new SftpConnectException( 'SFTP connection failed: ' . $e->getMessage(), 0, $e );
		}

		$this->sftp = $sftp;
		return $sftp;
	}

	/**
	 * Verify the server's SSH host key against the pinned fingerprint, trusting it
	 * on first use.
	 *
	 * Phpseclib does not authenticate the transport for us, so without this the
	 * plugin would ship the site's files — and the SFTP credentials — to whatever
	 * answers on host:port. {@see SFTP::getServerPublicHostKey()} returns the key
	 * the server presented during the handshake (`"ssh-rsa <base64>"`), or `false`
	 * when the server could not prove ownership of it (bad signature) — treated as
	 * a hard failure.
	 *
	 * Trust model (the storage server does not publish its key, and each data
	 * centre has a distinct one, so a fingerprint cannot be provisioned up front):
	 *   - a pin recorded for **this same host** must match ({@see hash_equals()}),
	 *     else the connection is refused — a key change or redirect is caught;
	 *   - no pin yet (first connect), or the host changed since the last pin, is
	 *     trust-on-first-use: the observed fingerprint is recorded and the connect
	 *     proceeds. Keying the pin to the host lets a legitimate host change
	 *     (failover / re-provision) re-pin instead of failing forever.
	 *
	 * When the platform later hands out an expected fingerprint alongside the
	 * credentials, {@see CdnSettingsService::host_key()} returns it from the first
	 * connect and this same match path pins strictly with no TOFU window.
	 *
	 * @throws SftpConnectException when the key is unverifiable or does not match the pin.
	 */
	private function verify_host_key( SFTP $sftp, string $host ): void {
		$key = $sftp->getServerPublicHostKey();
		if ( false === $key ) {
			throw new SftpConnectException( 'SFTP host key could not be verified.' );
		}

		$observed = self::fingerprint( $key );
		if ( '' === $observed ) {
			throw new SftpConnectException( 'SFTP host key could not be parsed.' );
		}

		$expected = $this->settings->host_key();
		if ( '' !== $expected && $this->settings->host_key_host() === $host ) {
			if ( ! hash_equals( $expected, $observed ) ) {
				throw new SftpConnectException( 'SFTP host key mismatch — refusing to connect.' );
			}
			return;
		}

		// First connect to this host (or the host changed) — trust on first use.
		$this->settings->save_host_key( $host, $observed );
	}

	/**
	 * The canonical OpenSSH SHA-256 fingerprint of a host key string
	 * (`"ssh-rsa <base64-blob>"`) — `SHA256:` + base64(sha256(blob)) with the
	 * padding stripped, matching `ssh-keygen -lf`. Returns '' when the key is
	 * malformed (no base64 blob) so the caller can reject it. Pure + static, so it
	 * is unit-testable without a live server.
	 */
	private static function fingerprint( string $host_key ): string {
		$parts = explode( ' ', trim( $host_key ) );
		if ( count( $parts ) < 2 ) {
			return '';
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a wire host-key blob, not obfuscation.
		$blob = base64_decode( $parts[1], true );
		if ( false === $blob || '' === $blob ) {
			return '';
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- building the canonical SHA-256 fingerprint.
		return 'SHA256:' . rtrim( base64_encode( hash( 'sha256', $blob, true ) ), '=' );
	}

	/**
	 * Ensure a remote directory exists (recursive), memoised per session.
	 */
	private function ensure_dir( string $dir ): void {
		$dir = rtrim( $dir, '/' );
		if ( '' === $dir || '.' === $dir || isset( $this->ensured_dirs[ $dir ] ) ) {
			return;
		}

		$sftp = $this->connect();
		if ( ! $sftp->is_dir( $dir ) && ! $sftp->mkdir( $dir, -1, true ) ) {
			throw self::refused( 'Cannot create remote directory: ' . $dir, $this->server_error( $sftp ) );
		}

		$this->ensured_dirs[ $dir ] = true;
	}

	/** The server's last SFTP status (`<status>: <message>`), or '' when it reported none. */
	private function server_error( SFTP $sftp ): string {
		return (string) $sftp->getLastSFTPError();
	}

	/**
	 * A refused request: the server's status goes after the message as a " — <status>"
	 * suffix, turning an opaque boolean failure into a diagnosable one (e.g. "Bad
	 * message"), and into {@see SftpException::server_error()}, the part a caller may match.
	 */
	private static function refused( string $message, string $server_error ): SftpException {
		return new SftpException( $message . ( '' !== $server_error ? ' — ' . $server_error : '' ), 0, null, $server_error );
	}

	/**
	 * Map an ABSPATH-relative path to the full remote path under the base path.
	 */
	private function remote_path( string $rel_path ): string {
		return ltrim( $rel_path, '/' );
	}
}
