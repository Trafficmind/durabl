<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Tools\SiteInformation\Report\SiteReportService;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the site information PDF report for Tools → Site Information: a native POST to
 * admin-ajax.php carries the action and the nonce in its body.
 *
 * The shared {@see FilePostRequest} gate (a session, POST, the body nonce and
 * {@see Scope::NETWORK}), as for phpinfo() and the backup download. The PDF is built for
 * this request and streamed as an attachment; it is never stored and no link to it exists.
 */
final class SiteReportDownloadHandler {

	public const ACTION = DURABL_PREFIX . 'site_report';

	/** @var SiteReportService */
	private $reports;

	public function __construct( SiteReportService $reports ) {
		$this->reports = $reports;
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

		try {
			$pdf = $this->reports->pdf();
		} catch ( \Throwable $throwable ) {
			$this->reports->record( SiteReportService::ACTION_DOWNLOAD, false, 'unavailable' );
			wp_die( esc_html__( 'The site information report could not be generated. Try again later.', 'durabl' ), '', array( 'response' => 500 ) );
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		// The PDF is compressed already, and the length below must be what is sent.
		if ( function_exists( 'ini_set' ) ) {
			@ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- may be disabled on the host.
		}

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $this->reports->file_name() . '"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );

		$this->reports->record( SiteReportService::ACTION_DOWNLOAD, true );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a PDF attachment.
		exit;
	}
}
