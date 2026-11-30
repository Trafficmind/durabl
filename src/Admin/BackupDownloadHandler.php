<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\DatabaseBackupService;
use Durabl\Plugin\Tools\Filesystem\Stream;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.PHP.NoSilencedErrors.Discouraged

/**
 * Serves a database backup to the browser (Tools → Database, TM-3009):
 * A native POST to admin-ajax.php carries the action, backup id and nonce in its body.
 *
 * Not a REST route, which cannot stream a file. The shared {@see FilePostRequest} gate
 * requires a session, POST, the body nonce and {@see Scope::NETWORK} — a backup is the
 * whole installation's database. The request names a backup **id**, looked up among the
 * manifests, never a path, so nothing outside the backup folder can be asked for; the name
 * the browser saves under is built from the manifest. Every output buffer is dropped first
 * so a stray byte from another plugin cannot corrupt the archive.
 */
final class BackupDownloadHandler {

	public const ACTION = DURABL_PREFIX . 'backup_download';

	/** Bytes sent per read. */
	private const CHUNK = 1048576;

	/** @var DatabaseBackupService */
	private $backups;

	public function __construct( DatabaseBackupService $backups ) {
		$this->backups = $backups;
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

		$id   = FilePostRequest::text( 'id' );
		$file = $this->backups->download( $id );
		if ( is_wp_error( $file ) ) {
			wp_die( esc_html( $file->get_error_message() ), '', array( 'response' => 404 ) );
		}

		$handle = @fopen( $file['path'], 'rb' );
		if ( false === $handle ) {
			wp_die( esc_html__( 'The backup file could not be read', 'durabl' ), '', array( 'response' => 500 ) );
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( function_exists( 'ini_set' ) ) {
			@ini_set( 'zlib.output_compression', 'Off' ); // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged
		}
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a long download; a host that forbids it leaves the default limit, and the request runs either way.
			@set_time_limit( 0 );
		}

		nocache_headers();
		header( 'Content-Type: ' . $file['type'] );
		header( 'Content-Disposition: attachment; filename="' . $file['filename'] . '"' );
		header( 'Content-Length: ' . $file['bytes'] );
		header( 'X-Content-Type-Options: nosniff' );

		while ( ! feof( $handle ) ) {
			$chunk = Stream::read( $handle, self::CHUNK );
			if ( false === $chunk ) {
				break;
			}
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the file's bytes, served as an attachment
			flush();
		}
		fclose( $handle );
		exit;
	}
}
