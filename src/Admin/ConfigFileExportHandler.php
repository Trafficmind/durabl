<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\QuickActions\ActionJournal;
use Durabl\Plugin\Tools\ConfigFiles\ConfigFileExportPolicy;
use Durabl\Plugin\Tools\ConfigFiles\ConfigFileKind;
use Durabl\Plugin\Tools\ConfigFiles\ConfigFiles;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the site's `.htaccess` or `wp-config.php` as a download (Tools → Import/Export):
 * a native POST to admin-ajax.php carries the action, the file kind and the nonce in its body.
 *
 * Gates, in this order and all before the file is resolved or probed: the shared
 * {@see FilePostRequest} gate (a session, {@see Scope::NETWORK}, POST, the body nonce), then
 * {@see ConfigFileExportPolicy} (file authority, single network, HTTPS and same origin), then
 * the exact request shape. Only then {@see ConfigFiles::snapshot()} runs. A failure is a fixed
 * message with its status and no attachment header; the bytes are never logged or cached.
 * The file name is fixed by the kind, never taken from the request.
 */
class ConfigFileExportHandler {

	public const ACTION = DURABL_PREFIX . 'config_file_export';

	/** Statuses a file error may carry; any other becomes 500. */
	private const STATUSES = array( 400, 404, 409, 413, 500 );

	/** @var ConfigFiles */
	private $files;

	/** @var ActionJournal */
	private $journal;

	public function __construct( ConfigFiles $files, ActionJournal $journal ) {
		$this->files   = $files;
		$this->journal = $journal;
	}

	/**
	 * Hooks `$handler` to this handler's admin-ajax action.
	 *
	 * @param callable(): void $handler
	 */
	public static function register_hooks( callable $handler ): void {
		add_action( 'wp_ajax_' . self::ACTION, $handler );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( FilePostRequest::class, 'require_network' ) );
	}

	public function handle(): void {
		FilePostRequest::require_network();

		$denial = ConfigFileExportPolicy::denial( true );
		if ( null !== $denial ) {
			$this->refuse( 403, $denial );
		}

		$kind = $this->requested_kind();
		if ( null === $kind ) {
			$this->refuse( 400, 'config_file_invalid_request' );
		}

		// Output that no buffer holds (a byte-order mark in wp-config.php, a plugin printing
		// while it loads) makes every header() a no-op: the file would arrive inline, as HTML,
		// without the attachment and no-store headers. Refuse before the file is read.
		if ( $this->output_started() ) {
			$this->journal->config_file_export( $kind, 'config_file_failed' );
			$this->refuse( 500, 'config_file_failed' );
		}

		// Hold whatever is printed while the file is read (a notice from a `switch_blog`
		// callback, a filesystem warning): Live Traffic's size counter passes each byte
		// straight to the client, and one byte would commit the headers. The buffer is
		// dropped unsent here, with any buffer opened inside it, whatever the read does.
		$level = ob_get_level();
		ob_start();
		try {
			$file = $this->files->snapshot( $kind );
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}

		if ( is_wp_error( $file ) ) {
			$data   = $file->get_error_data();
			$status = is_array( $data ) && in_array( $data['status'] ?? null, self::STATUSES, true ) ? $data['status'] : 500;
			$code   = $file->get_error_code();
			$own    = is_string( $code ) && 0 === strpos( $code, 'config_file_' );
			$code   = $own ? $code : 'config_file_failed';
			$this->journal->config_file_export( $kind, $code );
			// The service's own message for its own codes: one string per meaning.
			$this->refuse( $status, $code, $own ? $file->get_error_message() : null );
		}

		// The last moment output can be found: past it, the headers below are the response's.
		if ( ! $this->release_output() ) {
			$this->journal->config_file_export( $kind, 'config_file_failed' );
			$this->refuse( 500, 'config_file_failed' );
		}

		// Written before the first byte: a failure of the log cannot reach the attachment.
		$this->journal->config_file_export( $kind, 'exported' );
		$this->journal->settle();
		$this->send( ConfigFileKind::filename( $kind ), $file['bytes'] );
	}

	/**
	 * The requested kind, or null when the request is not exactly the documented shape:
	 * no query arguments, the body keys `action`, `_wpnonce` and `kind` and nothing else,
	 * and `kind` one of the two identifiers as sent (not normalised into validity).
	 */
	private function requested_kind(): ?string {
		// phpcs:disable WordPress.Security.NonceVerification -- The nonce was verified by FilePostRequest.
		$keys = array_keys( $_POST );
		sort( $keys );
		if ( array() !== $_GET || array( '_wpnonce', 'action', 'kind' ) !== $keys || ! isset( $_POST['kind'] ) || ! is_string( $_POST['kind'] ) ) {
			return null;
		}
		// Validated against the identifiers as sent, not normalised into validity: the
		// answer is the matching identifier, never the request's own string.
		$index = array_search( wp_unslash( $_POST['kind'] ), ConfigFileKind::ALL, true );
		// phpcs:enable

		return false === $index ? null : ConfigFileKind::ALL[ $index ];
	}

	/**
	 * End the request with a fixed message: the file service's own for its codes, else the
	 * handler's. The status is sent here as well: inside
	 * admin-ajax, WordPress before 5.1 dies with the message and ignores `response`.
	 *
	 * @return never
	 */
	private function refuse( int $status, string $code, ?string $message = null ): void {
		status_header( $status );
		wp_die( esc_html( $message ?? self::message( $code ) ), '', array( 'response' => intval( $status ) ) );
	}

	private static function message( string $code ): string {
		switch ( $code ) {
			case ConfigFileExportPolicy::FORBIDDEN:
				return __( 'You are not allowed to export this file', 'durabl' );
			case ConfigFileExportPolicy::HTTPS_REQUIRED:
				return __( 'Exporting this file requires a secure (HTTPS) connection', 'durabl' );
			case 'config_file_invalid_request':
				return __( 'Choose a valid file', 'durabl' );
			default:
				return __( 'The export could not be completed', 'durabl' );
		}
	}

	/** Whether output already left PHP, so headers can no longer be set. A seam for tests only. */
	protected function output_started(): bool {
		return headers_sent();
	}

	/**
	 * Drop every output buffer still open unsent — one opened before this handler ran
	 * holds bytes that would precede the file — then report whether the headers can
	 * still be set. A seam for tests only.
	 */
	protected function release_output(): bool {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		return ! $this->output_started();
	}

	/**
	 * Send the headers and exactly the file's bytes, and end the request. Every output
	 * buffer is gone by now ({@see self::release_output()}). A seam for tests only.
	 *
	 * @return never
	 */
	protected function send( string $filename, string $bytes ): void {
		if ( function_exists( 'ini_set' ) ) {
			@ini_set( 'zlib.output_compression', 'Off' ); // phpcs:ignore WordPress.PHP.IniSet.Risky, WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
		}

		// A CORS policy must never make the file readable from another origin.
		foreach ( headers_list() as $line ) {
			if ( 0 === stripos( $line, 'Access-Control-' ) ) {
				header_remove( trim( (string) strstr( $line, ':', true ) ) );
			}
		}

		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, no-store, max-age=0' );

		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the file's exact bytes, served as an attachment.
		exit;
	}
}
