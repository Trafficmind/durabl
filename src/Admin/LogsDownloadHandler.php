<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Logging\RecentLogs;
use Durabl\Plugin\Tools\SiteInformation\SiteInformation;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.PHP.NoSilencedErrors.Discouraged

/**
 * Serves one of the plugin's log files for Tools → Site Information: a native POST to
 * admin-ajax.php carries the action, the file's name and the nonce in its body.
 *
 * The shared {@see FilePostRequest} gate (a session, POST, the body nonce and
 * {@see Scope::NETWORK}), as for the backup download. The name is looked up among the
 * listed log files, never turned into a path, so nothing else can be asked for. Each line
 * is cleaned on the way out ({@see RecentLogs::clean_line()}): the file is meant to be sent
 * to support.
 */
final class LogsDownloadHandler {

	public const ACTION = DURABL_PREFIX . 'logs_download';

	/** @var RecentLogs */
	private $logs;

	public function __construct( RecentLogs $logs ) {
		$this->logs = $logs;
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

		$name = FilePostRequest::text( 'file' );
		$path = $this->logs->path_of( $name );
		if ( null === $path ) {
			wp_die( esc_html__( 'The log file was not found.', 'durabl' ), '', array( 'response' => 404 ) );
		}

		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			wp_die( esc_html__( 'The log file could not be read.', 'durabl' ), '', array( 'response' => 500 ) );
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a long download; a host that forbids it leaves the default limit, and the request runs either way.
			@set_time_limit( 0 );
		}

		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="durabl-' . str_replace( '/', '-', ltrim( $name, '.' ) ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		while ( true ) {
			$line = fgets( $handle );
			if ( false === $line ) {
				break;
			}
			echo RecentLogs::clean_line( $line, SiteInformation::MASK ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a plain-text attachment.
		}
		fclose( $handle );
		exit;
	}
}
