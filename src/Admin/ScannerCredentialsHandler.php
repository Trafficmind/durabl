<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Scanner\Notifications\ScanReportLink;
use Durabl\Plugin\Service\ScanFileBackupService;
use Durabl\Plugin\Service\ScanIssueFileService;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a proper WP admin page that collects filesystem credentials
 * (FTP/SSH) and then executes the requested file operation (delete or repair).
 *
 * Flow:
 *   1. REST endpoint returns {needs_credentials, redirect} when WP_Filesystem
 *      cannot be initialised silently.
 *   2. React frontend does window.location.href = redirect.
 *   3. This page loads, calls request_filesystem_credentials() which either
 *      renders the WP credential form (returns false) or returns credentials
 *      when the form has been submitted.
 *   4. With credentials available, WP_Filesystem() is initialised and the
 *      service method is retried. The service's WpFilesystem::init() finds the
 *      global $wp_filesystem already set and uses it immediately.
 *   5. Result (success / error) is shown with a link back to the scan page.
 *
 * Network-scoped, like the operation it performs: this is the second door to
 * `ScanIssueFileService::delete()`/`repair()`, acting on a file the whole installation
 * shares. Under the site capability a subsite administrator could delete or overwrite a
 * network file with a nonce their own admin hands them, past the REST route's refusal.
 */
class ScannerCredentialsHandler {

	/**
	 * The wp-admin menu slug of the credentials prompt.
	 *
	 * Named here rather than at each call site because the redirect that leads to
	 * the page is built in {@see \Durabl\Plugin\Api\ScannerController}: a
	 * renamed slug would otherwise leave that URL pointing at a page WordPress
	 * resolves as a plugin file path and `wp_die()`s on.
	 */
	public const PAGE = 'durabl-fs-credentials';

	/**
	 * The nonce action of one file operation. Not the shared admin-ajax nonce: this
	 * page's address carries it, and the page deletes or rewrites a file on that very
	 * GET, so a copy of the address (history, a log, a bookmark) must open this one
	 * operation on this one file and nothing else of the API.
	 */
	public static function nonce_action( string $file_action, int $issue_id ): string {
		return self::PAGE . '-' . $file_action . '-' . $issue_id;
	}

	/** The `admin_enqueue_scripts` hook suffix {@see self::PAGE} is served under. */
	public const HOOK = 'admin_page_' . self::PAGE;

	/** @var ScanIssueFileService */
	private $files;

	/** @var ScanFileBackupService */
	private $backups;

	public function __construct( ScanIssueFileService $files, ScanFileBackupService $backups ) {
		$this->files   = $files;
		$this->backups = $backups;
	}

	public function register(): void {
		// Both hooks, one of which fires — Scope::served_here() then keeps the page
		// in the admin Scan itself is served from, or the prompt 404s there.
		add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
		add_action( 'network_admin_menu', array( $this, 'register_admin_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function enqueue_assets( string $hook ): void {
		if ( self::HOOK !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'durabl-fs-credentials',
			DURABL_PLUGIN_URL . 'assets/fs-credentials.css',
			array(),
			DURABL_PLUGIN_VERSION
		);
	}

	public function register_admin_page(): void {
		if ( ! Scope::served_here( Scope::NETWORK ) ) {
			return;
		}

		add_submenu_page(
			'',
			__( 'Filesystem Credentials', 'durabl' ),
			__( 'Filesystem Credentials', 'durabl' ),
			Scope::menu_capability( Scope::NETWORK ),
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	public function render_page(): void {
		// Asserted here as well as at registration: what follows deletes and
		// rewrites files, so it must not rest on a side effect of menu setup.
		if ( ! Scope::permitted( Scope::NETWORK ) ) {
			wp_die(
				esc_html__( 'You do not have permission to access this page', 'durabl' ),
				'',
				array( 'response' => 403 )
			);
		}

		$file_action = isset( $_GET['file_action'] ) ? sanitize_text_field( wp_unslash( $_GET['file_action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below, against the nonce of this very operation.
		if ( ! in_array( $file_action, array( 'delete', 'repair', 'restore' ), true ) ) {
			wp_die( esc_html__( 'Select a supported file action: delete, repair or restore', 'durabl' ) );
		}

		$issue_id = isset( $_GET['issue_id'] ) ? (int) $_GET['issue_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		// Negative: a background finding ({@see ScanIncrementalFinding::file_action_id()}).
		if ( 0 === $issue_id ) {
			wp_die( esc_html__( 'The security scan finding ID is invalid', 'durabl' ) );
		}

		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! (bool) wp_verify_nonce( $nonce, self::nonce_action( $file_action, $issue_id ) ) ) {
			wp_die( esc_html__( 'Security check could not be completed. Return to the scan page and try again.', 'durabl' ) );
		}

		// Both URLs name the admin this page is served from; posting to the other
		// one would land the request in a different blog context.
		$form_url = Scope::admin_url(
			Scope::NETWORK,
			'admin.php?' . http_build_query(
				array(
					'page'        => self::PAGE,
					'file_action' => $file_action,
					'issue_id'    => $issue_id,
					'_wpnonce'    => wp_create_nonce( self::nonce_action( $file_action, $issue_id ) ),
				)
			)
		);

		$scan_url = ScanReportLink::url();

		$headings = array(
			'delete'  => __( 'Delete File — Filesystem Credentials Required', 'durabl' ),
			'repair'  => __( 'Repair File — Filesystem Credentials Required', 'durabl' ),
			'restore' => __( 'Restore File — Filesystem Credentials Required', 'durabl' ),
		);
		$heading  = $headings[ $file_action ];

		?>
		<div class="wrap tm-fs-credentials-wrap">
			<div class="tm-fs-card">
				<div class="tm-fs-card-header">
					<h1><?php echo esc_html( $heading ); ?></h1>
				</div>
			<?php

			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}

			$home_path = function_exists( 'get_home_path' ) ? get_home_path() : ABSPATH;

			$credentials = request_filesystem_credentials( $form_url, '', false, $home_path, null, true );

			if ( false === $credentials ) {
				echo '</div></div>';
				return;
			}

			if ( true !== WP_Filesystem( $credentials, $home_path, true ) ) {
				request_filesystem_credentials( $form_url, '', true, $home_path, null, true );
				echo '</div></div>';
				return;
			}

			global $wp_filesystem;
			if ( $wp_filesystem->errors->get_error_codes() ) {
				request_filesystem_credentials( $form_url, '', true, $home_path, null, true );
				echo '</div></div>';
				return;
			}

			if ( 'restore' === $file_action ) {
				// A copy's id is positive; a negative one names a background finding.
				$result = $issue_id > 0 ? $this->backups->restore( $issue_id ) : ApiError::validation( 'invalid_backup', __( 'The selected file backup ID is invalid', 'durabl' ) );
			} elseif ( 'delete' === $file_action ) {
				$result = $this->files->delete_file( $issue_id );
			} else {
				$result = $this->files->repair_file( $issue_id );
			}

			if ( is_wp_error( $result ) ) {
				printf(
					'<div class="notice notice-error inline"><p>%s</p></div>',
					esc_html( $result->get_error_message() )
				);
			} else {
				$messages = array(
					'delete'  => __( 'The file was deleted successfully', 'durabl' ),
					'repair'  => __( 'The file was repaired successfully', 'durabl' ),
					'restore' => __( 'The file was restored successfully. It may have been the infected file: run a new scan.', 'durabl' ),
				);
				$msg      = $messages[ $file_action ];
				printf(
					'<div class="notice notice-success inline"><p>%s</p></div>',
					esc_html( $msg )
				);
			}

			printf(
				'<p><a href="%s" class="button button-primary">%s</a></p>',
				esc_url( $scan_url ),
				esc_html__( 'Return to scan results', 'durabl' )
			);

			?>
			</div>
		</div>
		<?php
	}
}
