<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Service\ScanIssueFileService;

defined( 'ABSPATH' ) || exit;

/**
 * Serves a self-contained HTML page showing file metadata and highlighted
 * contents.  The file path is resolved from the DB — the client only supplies
 * an issue ID, so path traversal from user input is impossible.
 */
class FileViewHandler extends AbstractViewHandler {

	/** @var ScanIssueFileService */
	private $files;

	public function __construct( ScanIssueFileService $files ) {
		$this->files = $files;
	}

	/**
	 * Maps file extensions to Prism.js language identifiers.
	 * Extensions absent from this map fall back to plain-text rendering.
	 */
	private const LANGUAGE_MAP = array(
		'php'   => 'php',
		'php3'  => 'php',
		'php4'  => 'php',
		'php5'  => 'php',
		'php7'  => 'php',
		'phtml' => 'php',
		'phar'  => 'php',
		'js'    => 'javascript',
		'jsx'   => 'javascript',
		'ts'    => 'typescript',
		'tsx'   => 'typescript',
		'css'   => 'css',
		'scss'  => 'css',
		'html'  => 'markup',
		'htm'   => 'markup',
		'xml'   => 'markup',
		'svg'   => 'markup',
		'json'  => 'json',
		'sql'   => 'sql',
		'sh'    => 'bash',
		'bash'  => 'bash',
		'yaml'  => 'yaml',
		'yml'   => 'yaml',
		'diff'  => 'diff',
	);

	protected function ajax_action(): string {
		return 'durabl_view_file';
	}

	/** A scan issue (positive) or a background finding (negative, see ScanIncrementalFinding::file_action_id()). */
	protected function valid_id( int $id ): bool {
		return 0 !== $id;
	}

	protected function nav_label(): string {
		return __( 'File Viewer', 'durabl' );
	}

	/**
	 * Load the contents of the file the scan issue refers to.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	protected function fetch_data( int $issue_id ) {
		return $this->files->view_file( $issue_id );
	}

	/**
	 * Renders the file viewer page.
	 *
	 * @param array<string, mixed> $data What {@see self::fetch_data()} returned. Reads
	 *                                   `path` (string), `size` (int), `modified` (int|null)
	 *                                   and `content` (string).
	 */
	protected function render( array $data ): void {
		$path     = $data['path'];
		$filename = basename( $path );
		$ext      = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$size     = $this->format_size( $data['size'] );
		$modified = (bool) $data['modified'] ? date_i18n( 'Y-m-d H:i:s', $data['modified'] ) : '—';
		$lang     = self::LANGUAGE_MAP[ $ext ] ?? null;

		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Durabl &middot; <?php echo esc_html( $filename ); ?></title>
		<?php $this->print_styles( array( self::STYLE_PRISM, self::STYLE_VIEWER ) ); ?>
</head>
<body>
		<?php $this->render_nav(); ?>
<div class="tm-wrap">
	<div class="tm-info">
		<div class="tm-path"><?php echo esc_html( $path ); ?></div>
		<div class="tm-fields">
			<div>
				<span class="tm-field-label"><?php esc_html_e( 'Filename', 'durabl' ); ?></span>
				<span class="tm-field-value"><?php echo esc_html( $filename ); ?></span>
			</div>
			<div>
				<span class="tm-field-label"><?php esc_html_e( 'File Size', 'durabl' ); ?></span>
				<span class="tm-field-value"><?php echo esc_html( $size ); ?></span>
			</div>
			<div>
				<span class="tm-field-label"><?php esc_html_e( 'Last Modified', 'durabl' ); ?></span>
				<span class="tm-field-value"><?php echo esc_html( $modified ); ?></span>
			</div>
		</div>
	</div>
	<div class="tm-code">
		<?php if ( null !== $lang ) : ?>
		<pre class="line-numbers"><code class="language-<?php echo esc_attr( $lang ); ?>"><?php echo esc_html( $data['content'] ); ?></code></pre>
		<?php else : ?>
		<pre class="tm-plain"><?php echo esc_html( $data['content'] ); ?></pre>
		<?php endif; ?>
	</div>
</div>
		<?php $this->print_prism_script(); ?>
</body>
</html>
		<?php
	}
}
