<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Service\ScanIssueFileService;

defined( 'ABSPATH' ) || exit;

/**
 * Serves a self-contained HTML page showing a side-by-side diff between the
 * on-disk file and the official released version from WP.org.  The file path
 * is resolved from the DB — the client only supplies an issue ID.
 */
class DiffViewHandler extends AbstractViewHandler {

	/** The markup SideBySideRenderer writes, and nothing else. */
	private const DIFF_TAGS = array(
		'table' => array( 'class' => true ),
		'thead' => array(),
		'tbody' => array( 'class' => true ),
		'tr'    => array(),
		'th'    => array(
			'class'   => true,
			'colspan' => true,
			'width'   => true,
		),
		'td'    => array(
			'class'   => true,
			'colspan' => true,
		),
		'p'     => array( 'class' => true ),
		'span'  => array(),
	);

	/** @var ScanIssueFileService */
	private $files;

	public function __construct( ScanIssueFileService $files ) {
		$this->files = $files;
	}

	protected function ajax_action(): string {
		return 'durabl_view_diff';
	}

	/** A scan issue (positive) or a background finding (negative, see ScanIncrementalFinding::file_action_id()). */
	protected function valid_id( int $id ): bool {
		return 0 !== $id;
	}

	protected function nav_label(): string {
		return __( 'Diff Viewer', 'durabl' );
	}

	/**
	 * Load the diff between the issue's file and its official original.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	protected function fetch_data( int $issue_id ) {
		return $this->files->view_diff( $issue_id );
	}

	/**
	 * Renders the diff viewer page.
	 *
	 * @param array<string, mixed> $data What {@see self::fetch_data()} returned. Reads
	 *                                   `path` (string), `size` (int), `modified` (int|null),
	 *                                   `has_changes` (bool), `diff_html` (string), `c_name`
	 *                                   (string) and `c_version` (string).
	 */
	protected function render( array $data ): void {
		$path        = $data['path'];
		$filename    = basename( $path );
		$size        = $this->format_size( $data['size'] );
		$modified    = (bool) $data['modified'] ? date_i18n( 'Y-m-d H:i:s', $data['modified'] ) : '—';
		$has_changes = $data['has_changes'];
		$diff_html   = $data['diff_html'];

		// Build a readable component label: "WordPress 6.7.2" or "akismet 5.3.1".
		$component = $data['c_name'] . ' ' . $data['c_version'];

		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Durabl &middot; <?php echo esc_html( $filename ); ?></title>
		<?php $this->print_styles( array( self::STYLE_VIEWER, self::STYLE_DIFF ) ); ?>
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
			<div>
				<span class="tm-field-label"><?php echo esc_html( ucfirst( $data['c_type'] ) ); ?></span>
				<span class="tm-field-value"><?php echo esc_html( $component ); ?></span>
			</div>
		</div>
		<p class="tm-diff-desc"><?php esc_html_e( 'The two panels below show a before and after view of a file on your system that has been modified. The left panel shows the original file before modification. The right panel shows your version of the file. Use this view to determine if a file has been modified by an attacker or if this is a change you or another trusted person made. If you are satisfied with the modifications shown here, you can choose to ignore this issue in the scan results.', 'durabl' ); ?></p>
	</div>
	<div class="tm-diff-wrap">
		<?php if ( ! (bool) $has_changes ) : ?>
		<p class="tm-diff-identical"><?php esc_html_e( 'The files are identical', 'durabl' ); ?></p>
		<?php else : ?>
			<?php echo wp_kses( $diff_html, self::DIFF_TAGS ); ?>
		<?php endif; ?>
	</div>
</div>
</body>
</html>
		<?php
	}
}
