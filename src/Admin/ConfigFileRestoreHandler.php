<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Ajax\AjaxDispatcher;
use Durabl\Plugin\QuickActions\ActionJournal;
use Durabl\Plugin\Tools\ConfigFiles\ConfigFileExportPolicy;
use Durabl\Plugin\Tools\ConfigFiles\ConfigFileKind;
use Durabl\Plugin\Tools\ConfigFiles\ConfigFileRestore;
use Durabl\Plugin\Tools\ConfigFiles\ConfigFileRestorePolicy;
use Durabl\Plugin\Tools\ConfigFiles\ConfigFiles;

defined( 'ABSPATH' ) || exit;

/**
 * Checks and restores the site's `.htaccess` or `wp-config.php` from an uploaded file
 * (Tools → Import/Export): two admin-ajax actions that take a multipart POST and answer JSON.
 *
 * - `config_file_check` validates the upload and answers `{token, size, exists}` (`exists` false: the
 *   file is not on the server and the restore creates it). It writes nothing.
 * - `config_file_restore` takes the same upload and the token and answers `{result: "restored"}`.
 *
 * Gates, in this order, each a JSON refusal and all before any file is touched: a session,
 * {@see Scope::NETWORK}, POST, the `post_max_size` overflow, the body nonce,
 * {@see ConfigFileRestorePolicy} (file authority, single network, HTTPS, same origin, file
 * changes allowed, not root), then the exact request shape and the upload. The overflow check is
 * before the nonce check because PHP drops the whole body in that case and a missing nonce would
 * read as an invalid one. Errors use the dispatcher's shape `{code, message, data: {status}}`.
 *
 * The answer is never HTML and never the file's bytes. The client's file name is ignored: it is
 * not read, logged or echoed. The upload is read once into memory and never copied to disk.
 */
class ConfigFileRestoreHandler {

	public const CHECK_ACTION   = DURABL_PREFIX . 'config_file_check';
	public const RESTORE_ACTION = DURABL_PREFIX . 'config_file_restore';

	/** The longest token the restore reads; a real one is about 110 characters. */
	private const TOKEN_MAX = 200;

	/** Statuses a restore error may carry; any other becomes 500. */
	private const STATUSES = array( 400, 404, 409, 413, 422, 500 );

	/** @var ConfigFileRestore */
	private $restore;

	/** @var ActionJournal */
	private $journal;

	public function __construct( ConfigFileRestore $restore, ActionJournal $journal ) {
		$this->restore = $restore;
		$this->journal = $journal;
	}

	/**
	 * Hooks the two callbacks to this handler's admin-ajax actions. A guest gets a JSON 401.
	 *
	 * @param callable(): void $check
	 * @param callable(): void $restore
	 */
	public static function register_hooks( callable $check, callable $restore ): void {
		add_action( 'wp_ajax_' . self::CHECK_ACTION, $check );
		add_action( 'wp_ajax_nopriv_' . self::CHECK_ACTION, array( __CLASS__, 'refuse_guest' ) );
		add_action( 'wp_ajax_' . self::RESTORE_ACTION, $restore );
		add_action( 'wp_ajax_nopriv_' . self::RESTORE_ACTION, array( __CLASS__, 'refuse_guest' ) );
	}

	/** The signed-out half of both actions. */
	public static function refuse_guest(): void {
		nocache_headers();
		wp_send_json( self::error_body( 401, 'session_expired' ), 401 );
	}

	/** The `config_file_check` action. */
	public function handle_check(): void {
		$this->handle( false );
	}

	/** The `config_file_restore` action. */
	public function handle_restore(): void {
		$this->handle( true );
	}

	private function handle( bool $restoring ): void {
		nocache_headers();
		if ( ! is_user_logged_in() ) {
			$this->refuse( 401, 'session_expired' );
		}
		if ( ! Scope::permitted( Scope::NETWORK ) ) {
			$this->refuse( 403, ConfigFileExportPolicy::FORBIDDEN );
		}
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			if ( ! headers_sent() ) {
				header( 'Allow: POST' );
			}
			$this->refuse( 405, 'invalid_method' );
		}
		if ( $this->body_dropped() ) {
			$this->refuse( 413, 'config_file_too_large' );
		}
		if ( ! $this->nonce_valid() ) {
			$this->refuse( 403, 'invalid_nonce' );
		}

		$denial = ConfigFileRestorePolicy::denial( true );
		if ( null !== $denial ) {
			$this->refuse( 403, $denial );
		}

		$fields = $this->fields( $restoring );
		$upload = $this->upload();
		$bytes  = $this->uploaded_bytes( $upload );
		$kind   = $fields['kind'];
		if ( null === $bytes ) {
			$this->fail( $kind, 500, 'config_file_failed' );
		}

		// Hold whatever is printed while the file is checked or restored (a notice, a
		// filesystem warning): Live Traffic's size counter passes each byte straight to the
		// client. The buffer is dropped unsent here, with any buffer opened inside it,
		// whatever the service does, and only then is the answer sent.
		$level = ob_get_level();
		ob_start();
		try {
			$answer = $restoring
				? $this->restore_answer( $kind, $bytes, $fields['token'] )
				: $this->check_answer( $kind, $bytes );
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}

		$this->respond( $answer['body'], $answer['status'] );
	}

	/**
	 * Restore the file and journal the outcome. Sends nothing.
	 *
	 * @return array{body: array<string, mixed>, status: int} The answer to send.
	 */
	private function restore_answer( string $kind, string $bytes, string $token ): array {
		$result = $this->restore->restore( $kind, $bytes, $token, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $this->service_error_answer( $kind, $result );
		}
		$this->journal->config_file_restore( $kind, 'restored' );
		$this->journal->settle();

		return array(
			'body'   => array( 'result' => 'restored' ),
			'status' => 200,
		);
	}

	/**
	 * Check the upload. A successful check is not recorded: nothing was changed. Sends nothing.
	 *
	 * @return array{body: array<string, mixed>, status: int} The answer to send.
	 */
	private function check_answer( string $kind, string $bytes ): array {
		$result = $this->restore->check( $kind, $bytes, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $this->service_error_answer( $kind, $result );
		}

		return array(
			'body'   => array(
				'token'  => $result['token'],
				'size'   => $result['size'],
				'exists' => $result['exists'],
			),
			'status' => 200,
		);
	}

	/**
	 * Journal a service error and build its answer: its own status (one of
	 * {@see self::STATUSES}, else 500) and its own message for its own codes. A foreign
	 * code becomes a fixed generic one. Sends nothing.
	 *
	 * @return array{body: array<string, mixed>, status: int} The answer to send.
	 */
	private function service_error_answer( string $kind, \WP_Error $error ): array {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && in_array( $data['status'] ?? null, self::STATUSES, true ) ? $data['status'] : 500;
		$code   = $error->get_error_code();
		$own    = is_string( $code ) && 0 === strpos( $code, 'config_file_' );
		$code   = $own ? $code : 'config_file_failed';
		$this->record_failure( $kind, $status, $code );

		return array(
			'body'   => self::error_body( $status, $code, $own ? $error->get_error_message() : null ),
			'status' => $status,
		);
	}

	/**
	 * Whether PHP dropped the whole body for exceeding `post_max_size`: no fields, no files,
	 * and a declared length above the limit.
	 */
	private function body_dropped(): bool {
		if ( array() !== $_POST || array() !== $_FILES ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only emptiness is read.
			return false;
		}
		$length = isset( $_SERVER['CONTENT_LENGTH'] ) ? absint( $_SERVER['CONTENT_LENGTH'] ) : 0;
		$limit  = (int) wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );

		return $limit > 0 && $length > $limit;
	}

	private function nonce_valid(): bool {
		// Only a string can be a nonce. An array is refused before it is sanitized: before
		// WordPress 5.2, sanitize_text_field() casts it to the string "Array" with a notice.
		if ( ! isset( $_POST['nonce'] ) || ! is_string( $_POST['nonce'] ) ) {
			return false;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['nonce'] ) );

		return '' !== $nonce && false !== wp_verify_nonce( $nonce, AjaxDispatcher::NONCE );
	}

	/**
	 * The validated body fields. A request that is not exactly the documented shape ends
	 * here with a 400: query keys exactly `action`, body keys exactly `kind`, `nonce` (and
	 * `token` for the restore), every value a string, `kind` as sent.
	 *
	 * @return array{kind: string, token: string}
	 */
	private function fields( bool $restoring ): array {
		// phpcs:disable WordPress.Security.NonceVerification -- The nonce was verified above.
		$get  = array_keys( $_GET );
		$post = array_keys( $_POST );
		sort( $post );
		$expected = $restoring ? array( 'kind', 'nonce', 'token' ) : array( 'kind', 'nonce' );
		if ( array( 'action' ) !== $get || $expected !== $post ) {
			$this->invalid_request();
		}
		foreach ( $expected as $name ) {
			if ( ! isset( $_POST[ $name ] ) || ! is_string( $_POST[ $name ] ) ) {
				$this->invalid_request();
			}
		}
		// The kind is validated against the identifiers as sent, not normalised into
		// validity: what is kept is the matching identifier, never the request's string.
		$index = isset( $_POST['kind'] ) ? array_search( wp_unslash( $_POST['kind'] ), ConfigFileKind::ALL, true ) : false;
		$token = $restoring && isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		// phpcs:enable

		if ( false === $index || strlen( $token ) > self::TOKEN_MAX ) {
			$this->invalid_request();
		}

		return array(
			'kind'  => ConfigFileKind::ALL[ $index ],
			'token' => $token,
		);
	}

	/**
	 * The one uploaded file's `tmp_name` and size after every upload check; ends the request
	 * with 400 or 413 otherwise. The client's file name is never read.
	 *
	 * @return array{tmp_name: string, size: int}
	 */
	private function upload(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The nonce was verified above.
		if ( array( 'file' ) !== array_keys( $_FILES ) || ! isset( $_FILES['file'] ) || ! is_array( $_FILES['file'] ) ) {
			$this->invalid_request();
		}
		foreach ( array( 'name', 'tmp_name', 'error', 'size' ) as $field ) {
			if ( ! isset( $_FILES['file'][ $field ] ) || ! is_scalar( $_FILES['file'][ $field ] ) ) {
				$this->invalid_request();
			}
		}

		$error = isset( $_FILES['file']['error'] ) ? absint( $_FILES['file']['error'] ) : UPLOAD_ERR_NO_FILE;
		$size  = isset( $_FILES['file']['size'] ) ? absint( $_FILES['file']['size'] ) : 0;
		// PHP's own temporary file, never the client's name: kept as it is when it holds no
		// control character, else read as absent. is_uploaded_file() then proves PHP received it.
		$tmp_name = isset( $_FILES['file']['tmp_name'] ) && is_string( $_FILES['file']['tmp_name'] )
			? (string) filter_var( $_FILES['file']['tmp_name'], FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[^\x00-\x1F\x7F]+\z/' ) ) )
			: '';
		// phpcs:enable

		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			$this->refuse( 413, 'config_file_too_large' );
		}
		if ( UPLOAD_ERR_OK !== $error || '' === $tmp_name || ! $this->is_upload( $tmp_name ) ) {
			$this->invalid_request();
		}
		if ( $size > ConfigFiles::MAX_BYTES ) {
			$this->refuse( 413, 'config_file_too_large' );
		}

		return array(
			'tmp_name' => $tmp_name,
			'size'     => $size,
		);
	}

	/** Whether PHP itself received this file in the current request. A seam for tests only. */
	protected function is_upload( string $tmp_name ): bool {
		return is_uploaded_file( $tmp_name );
	}

	/**
	 * Read the upload into memory, bounded to one byte past the limit. A seam for tests.
	 *
	 * @param array{tmp_name: string, size: int} $upload
	 * @return string|null The bytes, or null when they cannot be read.
	 */
	protected function uploaded_bytes( array $upload ): ?string {
		$bytes = @file_get_contents( $upload['tmp_name'], false, null, 0, ConfigFiles::MAX_BYTES + 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- A bounded read of PHP's own upload file.
		if ( ! is_string( $bytes ) ) {
			return null;
		}
		if ( strlen( $bytes ) > ConfigFiles::MAX_BYTES ) {
			$this->refuse( 413, 'config_file_too_large' );
		}

		return $bytes;
	}

	/**
	 * A shape failure: authorized but malformed, so it is not journaled (as for the export).
	 *
	 * @return never
	 */
	private function invalid_request(): void {
		$this->refuse( 400, 'config_file_invalid_request' );
	}

	/**
	 * A refusal of an authorized attempt, check or restore: journaled by its code, then answered.
	 *
	 * @return never
	 */
	private function fail( string $kind, int $status, string $code, ?string $message = null ): void {
		$this->record_failure( $kind, $status, $code );
		$this->refuse( $status, $code, $message );
	}

	/** Journal a refusal of an authorized attempt by its code. */
	private function record_failure( string $kind, int $status, string $code ): void {
		$this->journal->config_file_restore( $kind, $code );
		// The record takes the response status as it stands when it is written: set it first.
		status_header( $status );
		$this->journal->settle();
	}

	/**
	 * End the request with a JSON error: the service's own message for its codes, else the handler's.
	 *
	 * @return never
	 */
	private function refuse( int $status, string $code, ?string $message = null ): void {
		$this->respond( self::error_body( $status, $code, $message ), $status );
	}

	/**
	 * The dispatcher's error shape.
	 *
	 * @return array{code: string, message: string, data: array{status: int}}
	 */
	private static function error_body( int $status, string $code, ?string $message = null ): array {
		return array(
			'code'    => $code,
			'message' => $message ?? self::message( $code ),
			'data'    => array( 'status' => $status ),
		);
	}

	private static function message( string $code ): string {
		switch ( $code ) {
			case 'session_expired':
				return __( 'Your session has expired. Please sign in again.', 'durabl' );
			case 'invalid_nonce':
				return __( 'The security token has expired. Reload the page and try again', 'durabl' );
			case 'invalid_method':
				return __( 'This HTTP request method is not supported by Durabl', 'durabl' );
			case ConfigFileExportPolicy::FORBIDDEN:
				return __( 'You are not allowed to replace this file', 'durabl' );
			case ConfigFileExportPolicy::HTTPS_REQUIRED:
				return __( 'Replacing this file requires a secure (HTTPS) connection', 'durabl' );
			case 'config_file_invalid_request':
				return __( 'Choose a valid file', 'durabl' );
			case 'config_file_too_large':
				return __( 'The selected file exceeds the 1 MiB limit', 'durabl' );
			default:
				return __( 'The operation could not be completed', 'durabl' );
		}
	}

	/**
	 * Drop every output buffer still open unsent — one opened before this handler ran holds
	 * bytes that would precede the JSON — then send the answer and end the request.
	 *
	 * @param array<string, mixed> $body
	 * @return never
	 */
	private function respond( array $body, int $status ): void {
		$this->release_output();
		$this->send_json( $body, $status );
	}

	/** Drop every output buffer unsent. A seam for tests only. */
	protected function release_output(): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
	}

	/**
	 * Send the JSON answer and end the request. A seam for tests only.
	 *
	 * @param array<string, mixed> $body
	 * @return never
	 */
	protected function send_json( array $body, int $status ): void {
		wp_send_json( $body, $status );
		// @phpstan-ignore deadCode.unreachable (wp_send_json() ends the request; the older stubs do not declare it, so the exit keeps the contract.)
		exit;
	}
}
