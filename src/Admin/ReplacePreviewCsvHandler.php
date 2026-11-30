<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\DatabaseReplaceService;
use Durabl\Plugin\Tools\Database\ReplaceCsv;
use Durabl\Plugin\Tools\Database\ReplaceStore;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the last Find and replace preview as CSV (Tools → Database, TM-3009):
 * A native POST to admin-ajax.php carries the action and nonce in its body.
 *
 * Gated like the backup download ({@see BackupDownloadHandler}): a session, POST, the
 * body nonce and {@see Scope::NETWORK} — matches are fragments of installation tables.
 * Streamed line by line from the stored match list, so a preview of any size costs no
 * more memory than one line ({@see ReplaceCsv}).
 */
final class ReplacePreviewCsvHandler {

	public const ACTION = DURABL_PREFIX . 'replace_preview_csv';

	/** @var DatabaseReplaceService */
	private $replace;

	/** @var ReplaceStore */
	private $replaces;

	public function __construct( DatabaseReplaceService $replace, ReplaceStore $replaces ) {
		$this->replace  = $replace;
		$this->replaces = $replaces;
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

		$file = $this->replace->csv();
		if ( is_wp_error( $file ) ) {
			wp_die( esc_html( $file->get_error_message() ), '', array( 'response' => 404 ) );
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $file['filename'] . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV attachment, quoted by ReplaceCsv
		echo ReplaceCsv::BOM . ReplaceCsv::line( ReplaceCsv::HEADER );
		foreach ( $this->replaces->each_match( $file['preview'] ) as $match ) {
			echo ReplaceCsv::line( ReplaceCsv::fields( $match ) );
		}
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}
}
