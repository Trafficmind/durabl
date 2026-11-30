<?php

namespace Durabl\Plugin\Scanner\FileHash;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Repository\ScanFileEntriesRepository;
use Durabl\Plugin\Scanner\Checks\AbstractFileHashCheck;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether an installed plugin is checked against its vendor's release rather than
 * against wordpress.org's release of the same folder name.
 *
 * {@see PluginUpdateSource}'s signals are written by the site itself: a mirror of the
 * wordpress.org update service rewrites the package host, and anyone able to write the
 * plugin's files or the `update_plugins` transient can add them to hide a wordpress.org
 * plugin from the wordpress.org checksums. A signal is therefore only believed when the
 * files on disk are not wordpress.org's release: when more than half of that release's
 * files are indexed with its digests, the plugin is the wordpress.org one, whatever it
 * declares. Another package published under the same name shares few files, if any. The
 * same rule tells whether a vendor's map describes the installed build ({@see self::matches_release()}).
 *
 * One answer for every caller — the full scan, the incremental worker, the malware
 * findings' actions and Repair — so they never disagree about which original applies.
 */
class PluginOrigin {

	/** @var ChecksumsFetcher */
	private $fetcher;

	/** @var ScanFileEntriesRepository */
	private $file_index;

	/** @var PluginUpdateSource */
	private $update_source;

	/** @var array<string, bool> */
	private $answers = array();

	public function __construct( ChecksumsFetcher $fetcher, ScanFileEntriesRepository $file_index, PluginUpdateSource $update_source ) {
		$this->fetcher       = $fetcher;
		$this->file_index    = $file_index;
		$this->update_source = $update_source;
	}

	/**
	 * Whether the plugin in this folder is checked against its vendor's release.
	 *
	 * @param string $slug    The plugin's folder name.
	 * @param string $version The installed version.
	 * @param string $dir     Absolute plugin directory with a trailing slash.
	 * @param bool   $network False reads only the wordpress.org checksums already cached.
	 */
	public function vendor_release( string $slug, string $version, string $dir, bool $network ): bool {
		$key = $slug . '|' . $version . '|' . ( $network ? '1' : '0' );
		if ( ! isset( $this->answers[ $key ] ) ) {
			$this->answers[ $key ] = $this->update_source->folder_hosted_elsewhere( $slug )
				&& ! $this->is_wporg_release( $slug, $version, $dir, $network );
		}
		return $this->answers[ $key ];
	}

	/**
	 * Whether this one plugin file declares another update source, files unweighed — for a
	 * single-file plugin, whose one file cannot tell another package from a tampered copy.
	 *
	 * @param array<string, mixed> $headers Its headers, as from get_plugins().
	 */
	public function hosted_elsewhere( string $plugin_file, array $headers ): bool {
		return $this->update_source->hosted_elsewhere( $plugin_file, $headers );
	}

	/** The directory of an installed plugin folder, as the scan derives it. */
	public static function plugin_dir( string $slug ): string {
		return WP_PLUGIN_DIR . '/' . $slug . '/';
	}

	/**
	 * Whether the files indexed in this folder are the release the map describes: more than
	 * half of its indexed entries are indexed with its digests. False outside ABSPATH, where
	 * nothing is indexed.
	 *
	 * @param string                                                                $dir Absolute plugin directory with a trailing slash.
	 * @param array<string, string|string[]|array{md5: string[], sha256: string[]}> $map Relative path => {@see ExpectedDigest} entry.
	 */
	public function matches_release( string $dir, array $map ): bool {
		if ( ! Str::starts_with( $dir, ABSPATH ) ) {
			return false;
		}

		$rel_dir = (string) substr( $dir, strlen( ABSPATH ) );
		$indexed = $this->file_index->get_digests_in_dir( $rel_dir );
		$counted = 0;
		$matched = 0;
		foreach ( $map as $rel => $expected ) {
			if ( ! AbstractFileHashCheck::indexed_entry( (string) $rel ) ) {
				continue;
			}
			++$counted;
			$digests = $indexed[ $rel_dir . $rel ] ?? null;
			if ( null === $digests || '' === $digests['md5'] ) {
				continue;
			}
			$sha256 = ExpectedDigest::has_sha256( $expected ) ? $digests['sha256'] : '';
			if ( ExpectedDigest::matches( $expected, $digests['md5'], $sha256 ) ) {
				++$matched;
			}
		}
		return $matched * 2 > $counted;
	}

	private function is_wporg_release( string $slug, string $version, string $dir, bool $network ): bool {
		$map = $network ? $this->fetcher->plugin( $slug, $version ) : $this->fetcher->cached_plugin( $slug, $version );
		return null !== $map && $this->matches_release( $dir, $map );
	}
}
