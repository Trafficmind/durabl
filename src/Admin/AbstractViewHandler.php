<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Base class for standalone admin viewer pages served via wp_ajax_*.
 *
 * Centralises all security-critical logic: nonce verification, capability
 * check, and response headers.  Subclasses only implement the data fetch and
 * the page render — they cannot accidentally omit a security control.
 *
 * Every viewer is a scanner surface (a scanned file's contents, its diff against
 * the official original, a run's activity log), so the check demands
 * {@see Scope::NETWORK} like the rest of the scanner: the data describes the whole
 * installation's filesystem, which a subsite administrator is not an actor over.
 * A future non-scanner viewer needs its own reach declared here first.
 */
abstract class AbstractViewHandler {

	public const STYLE_VIEWER   = 'durabl-viewer';
	public const STYLE_PRISM    = 'durabl-viewer-prism';
	public const STYLE_DIFF     = 'durabl-viewer-diff';
	public const STYLE_SCAN_LOG = 'durabl-viewer-scan-log';
	public const SCRIPT_PRISM   = 'durabl-viewer-prism';

	/** Viewer stylesheets by handle, relative to `assets/`. */
	private const STYLES = array(
		self::STYLE_VIEWER   => 'file-viewer.css',
		self::STYLE_PRISM    => 'prism.min.css',
		self::STYLE_DIFF     => 'diff-viewer.css',
		self::STYLE_SCAN_LOG => 'scan-log-viewer.css',
	);

	/** @var string */
	protected $script_nonce = '';

	final public function register(): void {
		add_action( 'wp_ajax_' . $this->ajax_action(), array( $this, 'handle' ) );
		add_action( 'wp_ajax_nopriv_' . $this->ajax_action(), array( $this, 'handle' ) );
	}

	final public function handle(): void {
		FilePostRequest::require_network();

		$this->script_nonce = base64_encode( random_bytes( 18 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- CSP nonce, not obfuscation

		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Frame-Options: DENY' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: no-referrer' );
		header( "Content-Security-Policy: default-src 'none'; script-src 'nonce-{$this->script_nonce}'; style-src 'self' 'unsafe-inline'; img-src 'self'; frame-ancestors 'none'" );
		nocache_headers();

		$id_param = $this->id_param();
		$item_id  = filter_var( FilePostRequest::text( $id_param ), FILTER_VALIDATE_INT );
		if ( false === $item_id || ! $this->valid_id( $item_id ) ) {
			status_header( 400 );
			$this->render_error( $this->invalid_id_message() );
			exit;
		}

		$result = $this->fetch_data( $item_id );

		if ( is_wp_error( $result ) ) {
			$this->render_error( $result->get_error_message() );
			exit;
		}

		$this->render( $result );
		exit;
	}

	/** The wp_ajax_* action name, e.g. 'durabl_view_file'. */
	abstract protected function ajax_action(): string;

	/** Translatable label shown in the nav bar. */
	abstract protected function nav_label(): string;

	/** Body-carried positive integer parameter used to resolve the viewed entity. */
	protected function id_param(): string {
		return 'issue_id';
	}

	/** Whether the parameter names an entity at all; positive ids unless a viewer also serves another source. */
	protected function valid_id( int $id ): bool {
		return $id > 0;
	}

	/** Message shown when the required integer parameter is missing or invalid. */
	protected function invalid_id_message(): string {
		return __( 'The selected security finding ID is invalid', 'durabl' );
	}

	/**
	 * Fetches the data needed to render the page.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	abstract protected function fetch_data( int $issue_id );

	/**
	 * Renders the full page HTML for a successful data fetch.
	 *
	 * @param array<string, mixed> $data Return value of fetch_data().
	 */
	abstract protected function render( array $data ): void;

	/**
	 * Prints the given viewer stylesheets through WordPress's style registry. The
	 * page has no wp_head(), so only these handles are printed.
	 *
	 * @param string[] $handles Keys of {@see self::STYLES}.
	 */
	final protected function print_styles( array $handles ): void {
		foreach ( self::STYLES as $handle => $file ) {
			wp_register_style( $handle, DURABL_PLUGIN_URL . 'assets/' . $file, array(), DURABL_PLUGIN_VERSION );
		}
		wp_print_styles( $handles );
	}

	/** Prints Prism through WordPress's script registry, carrying the page's CSP nonce. */
	final protected function print_prism_script(): void {
		wp_register_script( self::SCRIPT_PRISM, DURABL_PLUGIN_URL . 'assets/js/prism.min.js', array(), DURABL_PLUGIN_VERSION, true );
		add_filter( 'script_loader_tag', array( $this, 'add_script_nonce' ), 10, 2 );
		try {
			wp_print_scripts( self::SCRIPT_PRISM );
		} finally {
			remove_filter( 'script_loader_tag', array( $this, 'add_script_nonce' ), 10 );
		}
	}

	/**
	 * `script_loader_tag` callback: the CSP nonce on Prism's tag only.
	 *
	 * @param string $tag    The script tag.
	 * @param string $handle The script handle.
	 */
	public function add_script_nonce( $tag, $handle = '' ): string {
		if ( self::SCRIPT_PRISM !== $handle || '' === $this->script_nonce ) {
			return (string) $tag;
		}

		return (string) preg_replace( '/<script(?=[\s>])/', '<script nonce="' . esc_attr( $this->script_nonce ) . '"', (string) $tag );
	}

	final protected function render_error( string $message ): void {
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Durabl &middot; <?php esc_html_e( 'Error', 'durabl' ); ?></title>
		<?php $this->print_styles( array( self::STYLE_VIEWER ) ); ?>
</head>
<body>
		<?php $this->render_nav(); ?>
<div class="tm-wrap">
	<div class="tm-info">
		<p class="tm-error"><?php echo esc_html( $message ); ?></p>
	</div>
</div>
</body>
</html>
		<?php
	}

	final protected function render_nav(): void {
		?>
<nav class="tm-nav">
	<img src="<?php echo esc_url( DURABL_PLUGIN_URL . 'assets/durabl.svg' ); ?>" width="81" height="23" alt="Durabl">
	<span class="tm-nav-sep" aria-hidden="true"></span>
	<span class="tm-nav-label"><?php echo esc_html( $this->nav_label() ); ?></span>
</nav>
		<?php
	}

	final protected function format_size( int $bytes ): string {
		if ( $bytes < 1024 ) {
			return $bytes . ' B';
		}
		if ( $bytes < 1048576 ) {
			return round( $bytes / 1024, 1 ) . ' KB';
		}
		return round( $bytes / 1048576, 1 ) . ' MB';
	}
}
