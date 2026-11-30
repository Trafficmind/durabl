<?php

namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Scanner\DeletePolicy;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Scanner\Settings\ScanSettings;

defined( 'ABSPATH' ) || exit;

class ThemeFileHashCheck extends AbstractIndexedFileHashCheck {

	public function id(): string {
		return ScanSettings::CHECK_THEME_FILE_HASH;
	}

	public function label(): string {
		return __( 'Verifying theme file integrity', 'durabl' );
	}

	protected function file_finding_type(): string {
		return CheckFinding::TYPE_THEME_FILE;
	}

	protected function emit_findings(): bool {
		return ScanGeneral::is_enabled( ScanGeneral::OPTION_THEME_FILE_HASH );
	}

	/**
	 * Returns all installed themes as slug => WP_Theme.
	 *
	 * @return array<string, mixed>
	 */
	protected function all_items(): array {
		return wp_get_themes();
	}

	/**
	 * Warms the standalone checksums cache for every installed non-default theme in
	 * one batched request. The theme slug is the stylesheet directory name (the
	 * all_items() key), matching the transient key resolve() reads. Default twenty*
	 * themes are excluded because their standalone ZIP can be a different build of
	 * the same version; they use only the core-bundled lookup, so a standalone batch
	 * request for them would be unused.
	 *
	 * @param array<string, mixed> $items slug => WP_Theme, as from wp_get_themes().
	 */
	protected function prefetch_checksums( array $items ): void {
		$slug_versions = array();
		foreach ( $items as $key => $data ) {
			if ( ! ( $data instanceof \WP_Theme ) || Str::starts_with( (string) $key, 'twenty' ) ) {
				continue;
			}
			$version = (string) ( $data->get( 'Version' ) ?? '' );
			if ( '' === $version ) {
				continue;
			}
			$slug_versions[ (string) $key ] = $version;
		}
		$this->fetcher->warm_themes( $slug_versions );
	}

	/**
	 * Resolves one theme into a scan descriptor, or returns null to skip.
	 *
	 * A default twenty* theme has exactly one possible source: its core-bundled build.
	 * The standalone ZIP is never a fallback because the same theme version can have
	 * different bundled and standalone builds. Other themes use only the standalone
	 * platform map. With one source per theme, a resumed step cannot switch maps and
	 * no source decision needs to be stored in the check state.
	 *
	 * @param string    $key  Theme slug.
	 * @param mixed     $data WP_Theme object from wp_get_themes(), or null if gone.
	 * @return array{id: string, slug: string, name: string, version: string, dir: string, checksums: array<string, string|string[]|array{md5: string[], sha256: string[]}>, find_added: bool, c_type?: string, bundled?: bool, core_prefix?: string, wp_version?: string, premium?: bool}|array{id: string, slug: string, name: string, version: string, unverified: true, unverified_reason: string}|null
	 */
	protected function resolve( string $key, $data ): ?array {
		if ( ! ( $data instanceof \WP_Theme ) ) {
			return null;
		}

		$version = (string) ( $data->get( 'Version' ) ?? '' );
		$name    = CheckFinding::plain_text( (string) ( $data->get( 'Name' ) ?? $key ) );

		if ( '' === $version ) {
			return null;
		}

		$dir           = trailingslashit( $data->get_stylesheet_directory() );
		$bundled_theme = Str::starts_with( $key, 'twenty' );
		$anchor_md5    = $bundled_theme && null !== $this->file_index
			? (string) $this->file_index->get_md5( (string) substr( $dir . 'style.css', strlen( ABSPATH ) ) )
			: '';

		if ( $bundled_theme && '' === $anchor_md5 ) {
			// Without an indexed anchor there is no build identity to match. In particular,
			// a theme outside ABSPATH must not receive a misleading bundled_unmatched finding.
			return null;
		}

		if ( $bundled_theme ) {
			// The backend anchor-matches the installed style.css against the candidate
			// releases for this version and returns the matching build's subtree (+ the core
			// release it came from). A version that shipped several builds resolves to the
			// exact one on disk. A null result can mean either no matching build or an
			// unavailable service; neither makes the standalone ZIP a safe substitute.
			$bundled = $this->fetcher->bundled_checksums( 'theme', $key, $version, 'style.css', $anchor_md5 );
			if ( null !== $bundled ) {
				return array(
					'id'          => $key,
					'slug'        => $key,
					'name'        => $name,
					'version'     => $version,
					'dir'         => $dir,
					'checksums'   => $bundled['checksums'],
					'find_added'  => true,
					'c_type'      => 'theme',
					'bundled'     => true,
					'core_prefix' => 'wp-content/themes/' . $key . '/',
					'wp_version'  => $bundled['version'],
				);
			}
		} else {
			$checksums = $this->fetcher->theme( $key, $version );
			if ( null !== $checksums ) {
				return array(
					'id'         => $key,
					'slug'       => $key,
					'name'       => $name,
					'version'    => $version,
					'dir'        => $dir,
					'checksums'  => $checksums,
					'find_added' => true,
					'c_type'     => 'theme',
				);
			}
			// No map is normal for a child, custom or commercial theme. It means that
			// integrity cannot be checked, not that the theme has an integrity problem.
			return null;
		}

		// No mapping, no anchor match (stale beyond config / modified style.css), or
		// endpoint unavailable — surface as unverifiable instead of skipping silently.
		// No file-level finding or Repair/Delete source is safe without the exact build.
		return array(
			'id'                => $key,
			'slug'              => $key,
			'name'              => $name,
			'version'           => $version,
			'unverified'        => true,
			'unverified_reason' => self::UNVERIFIED_BUNDLED,
		);
	}

	/**
	 * Converts per-category file lists into one MEDIUM finding per affected file.
	 *
	 * @param string[]                                                                                                                        $modified
	 * @param string[]                                                                                                                        $deleted
	 * @param string[]                                                                                                                        $oversized
	 * @param string[]                                                                                                                        $added
	 * @param array{id: string, slug: string, name: string, version: string, dir: string, checksums: array<string, string|string[]|array{md5: string[], sha256: string[]}>, find_added: bool, c_type?: string, bundled?: bool, core_prefix?: string, wp_version?: string, premium?: bool} $item
	 * @return CheckFinding[]
	 */
	protected function make_findings(
		array $modified,
		array $deleted,
		array $oversized,
		array $added,
		array $item
	): array {
		$findings = array();
		$slug     = $item['slug'];
		$version  = $item['version'];
		$name     = $item['name'];
		$dir      = $item['dir'];
		$rel_dir  = (string) substr( $dir, strlen( ABSPATH ) );

		foreach ( $modified as $rel ) {
			$finding = $this->medium(
				CheckFinding::TYPE_THEME_FILE,
				sprintf(
					/* translators: 1: theme name, 2: relative file path from WordPress root */
					__( 'Modified theme file in %1$s: %2$s', 'durabl' ),
					$name,
					$rel_dir . $rel
				),
				sprintf(
					/* translators: 1: relative file path, 2: theme name */
					__( 'The file "%1$s" in theme "%2$s" has been modified and differs from the official WordPress.org release', 'durabl' ),
					$rel_dir . $rel,
					$name
				),
				array(
					'c_key'    => $slug,
					'can_view' => true,
					'can_fix'  => true,
					'can_diff' => true,
				)
			);
			$findings[] = $this->tag_finding( $finding, $item, $rel );
		}

		foreach ( $deleted as $rel ) {
			$finding = $this->medium(
				CheckFinding::TYPE_THEME_FILE,
				sprintf(
					/* translators: 1: theme name, 2: relative file path from WordPress root */
					__( 'Missing theme file in %1$s: %2$s', 'durabl' ),
					$name,
					$rel_dir . $rel
				),
				sprintf(
					/* translators: 1: relative file path, 2: theme name */
					__( 'The file "%1$s" is listed in the official release of theme "%2$s" but is missing from disk', 'durabl' ),
					$rel_dir . $rel,
					$name
				),
				array(
					'c_key'                         => $slug,
					'can_fix'                       => true,
					CheckFinding::DATA_MISSING_FILE => true,
				)
			);
			$findings[] = $this->tag_finding( $finding, $item, $rel );
		}

		foreach ( $oversized as $rel ) {
			$mb      = intdiv( FileIndexCheck::MAX_FILE_SIZE, 1024 * 1024 );
			$finding = $this->medium(
				CheckFinding::TYPE_THEME_FILE,
				sprintf(
					/* translators: 1: theme name, 2: relative file path from WordPress root */
					__( 'Oversized theme file in %1$s (not verified): %2$s', 'durabl' ),
					$name,
					$rel_dir . $rel
				),
				sprintf(
					/* translators: 1: file size limit in megabytes, 2: theme name */
					__( 'A file in theme "%2$s" exceeds the %1$d MB scan limit and could not be verified against the official release. Review it manually or restore it with Repair.', 'durabl' ),
					$mb,
					$name
				),
				// Listed in the release, so it is restored, never removed.
				array_merge(
					array(
						'c_key'     => $slug,
						'can_view'  => true,
						'can_fix'   => true,
						// Past the size limit no backup copy can be taken, so Repair asks for a go-ahead instead.
						'no_backup' => true,
					),
					$this->delete_flags( DeletePolicy::relative_to_root( $dir . $rel ), true, 'theme' )
				)
			);
			$findings[] = $this->tag_finding( $finding, $item, $rel );
		}

		foreach ( $added as $rel ) {
			$finding = $this->medium(
				CheckFinding::TYPE_THEME_FILE,
				sprintf(
					/* translators: 1: theme name, 2: relative file path from WordPress root */
					__( 'Unknown file in theme %1$s: %2$s', 'durabl' ),
					$name,
					$rel_dir . $rel
				),
				sprintf(
					/* translators: 1: relative file path, 2: theme name */
					__( 'The file "%1$s" in theme "%2$s" is not part of the official WordPress.org release and may have been injected. Delete it only if you did not add it and nothing in the theme loads it.', 'durabl' ),
					$rel_dir . $rel,
					$name
				),
				// The checksums were read and do not list it: an extra file.
				array_merge(
					array(
						'c_key'    => $slug,
						'can_view' => true,
					),
					$this->delete_flags( DeletePolicy::relative_to_root( $dir . $rel ), false, 'theme' )
				)
			);
			$findings[] = $this->tag_finding( $finding, $item, $rel );
		}

		return $findings;
	}
}
