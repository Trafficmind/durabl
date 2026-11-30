<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Raised by {@see SFTPConnection} for connect/auth/transfer failures. Callers
 * distinguish a connection-level failure (abort the whole run) from a per-file
 * failure (skip the file, keep going) by where the exception is caught.
 */
class SftpException extends \RuntimeException {

	/** @var string */
	private $server_error;

	public function __construct( string $message = '', int $code = 0, ?\Throwable $previous = null, string $server_error = '' ) {
		parent::__construct( $message, $code, $previous );
		$this->server_error = $server_error;
	}

	/**
	 * The status the SFTP server answered the refused request with (phpseclib's
	 * `<status>: <message>`), or '' when the failure was not a server answer. Apart from
	 * the message, which also names the path: a path is the site's own text, so matching
	 * the server's wording against the whole message took a file whose path contains it
	 * for that refusal.
	 */
	public function server_error(): string {
		return $this->server_error;
	}
}
