<?php

namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Repository\ScanFileEntriesRepository;
use Durabl\Plugin\Scanner\DeletePolicy;
use Durabl\Plugin\Scanner\FileHash\ChecksumsFetcher;
use Durabl\Plugin\Scanner\FileHash\ExpectedDigest;
use Durabl\Plugin\Scanner\FileHash\PluginOrigin;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

class PluginFileHashCheck extends AbstractIndexedFileHashCheck {

	/** @var PluginOrigin|null */
	private $origin;

	public function __construct(
		ChecksumsFetcher $fetcher,
		?ScanFileEntriesRepository $file_index = null,
		?PluginOrigin $origin = null
	) {
		parent::__construct( $fetcher, $file_index );
		$this->origin = $origin;
	}

	public function id(): string {
		return ScanSettings::CHECK_PLUGIN_FILE_HASH;
	}

	public function label(): string {
		return __( 'Verifying plugin file integrity', 'durabl' );
	}

	protected function file_finding_type(): string {
		return CheckFinding::TYPE_PLUGIN_FILE;
	}

	protected function emit_findings(): bool {
		return ScanGeneral::is_enabled( ScanGeneral::OPTION_PLUGIN_FILE_HASH );
	}

	/**
	 * Returns all installed plugins as plugin_file => plugin_data.
	 *
	 * @return array<string, mixed>
	 */
	protected function all_items(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return get_plugins();
	}

	/**
	 * Warms the plugin checksums cache for every installed plugin in one batched
	 * request.  Mirrors resolve()'s slug derivation (directory plugin → first path
	 * segment; single-file plugin → TextDomain, else filename) so the warmed
	 * transients match the keys the per-component loop reads.  Bundled plugins are
	 * harmlessly included — if resolve() later takes the core-feed path the warmed
	 * per-version entry simply goes unused, at no extra request cost. So are plugins
	 * updated from somewhere else: whether their files are wordpress.org's release is
	 * decided on wordpress.org's map ({@see PluginOrigin}).
	 *
	 * @param array<string, mixed> $items plugin_file => plugin_data, as from get_plugins().
	 */
	protected function prefetch_checksums( array $items ): void {
		$slug_versions = array();
		foreach ( $items as $key => $data ) {
			if ( ! is_array( $data ) ) {
				continue;
			}
			$version = (string) ( $data['Version'] ?? '' );
			if ( '' === $version ) {
				continue;
			}
			$parts = explode( '/', (string) $key );
			if ( count( $parts ) >= 2 ) {
				$slug = $parts[0];
			} else {
				$text_domain = trim( (string) ( $data['TextDomain'] ?? '' ) );
				$slug        = '' !== $text_domain ? $text_domain : basename( (string) $key, '.php' );
			}
			$slug_versions[ $slug ] = $version;
		}
		$this->fetcher->warm_plugins( $slug_versions );
	}

	/**
	 * Resolves one plugin entry into a scan descriptor, or null to skip.
	 *
	 * Handles two cases:
	 *   - Directory plugin (e.g. "akismet/akismet.php"): slug = first path segment.
	 *   - Single-file plugin (e.g. "hello.php"): slug derived from TextDomain header,
	 *     with a sanity check that the filename is a key in the fetched checksums to
	 *     guard against a mismatched slug silently passing the wrong file's hash.
	 *     find_added is false because there is no plugin subdirectory to walk.
	 *
	 * @param string     $key  Plugin file key (relative to WP_PLUGIN_DIR), e.g. "akismet/akismet.php".
	 * @param mixed      $data Plugin data array from get_plugins(), or null if gone.
	 * @return array{id: string, slug: string, name: string, version: string, dir: string, checksums: array<string, string|string[]|array{md5: string[], sha256: string[]}>, find_added: bool, c_type?: string, bundled?: bool, core_prefix?: string, wp_version?: string, premium?: bool}|array{id: string, slug: string, name: string, version: string, unverified: true, unverified_reason: string, unverified_description?: string}|null
	 */
	protected function resolve( string $key, $data ): ?array {
		if ( ! is_array( $data ) ) {
			return null;
		}

		$version = (string) ( $data['Version'] ?? '' );
		$name    = CheckFinding::plain_text( (string) ( $data['Name'] ?? $key ) );

		if ( '' === $version ) {
			return null;
		}

		$parts = explode( '/', $key );
		if ( count( $parts ) < 2 ) {
			return $this->resolve_single_file( $key, $data, $version, $name );
		}

		$slug       = $parts[0];
		$plugin_dir = WP_PLUGIN_DIR . '/' . $slug . '/';

		if ( ! is_dir( $plugin_dir ) ) {
			return null;
		}

		$bundled = null !== $this->fetcher->plugin_from_core( $slug );
		if ( $bundled ) {
			$anchor_rel = basename( $key );
			$anchor_md5 = null !== $this->file_index
				? (string) $this->file_index->get_md5( (string) substr( $plugin_dir . $anchor_rel, strlen( ABSPATH ) ) )
				: '';
			if ( '' !== $anchor_md5 ) {
				$resolved = $this->fetcher->bundled_checksums( 'plugin', $slug, $version, $anchor_rel, $anchor_md5 );
				if ( null !== $resolved ) {
					return array(
						'id'          => $key,
						'slug'        => $slug,
						'name'        => $name,
						'version'     => $version,
						'dir'         => $plugin_dir,
						'checksums'   => $resolved['checksums'],
						'find_added'  => true,
						'c_type'      => 'plugin',
						'bundled'     => true,
						'core_prefix' => 'wp-content/plugins/' . $slug . '/',
						'wp_version'  => $resolved['version'],
					);
				}
			}
		}

		// A plugin sold outside wordpress.org is checked against the vendor's release as
		// the platform publishes it, never against wordpress.org's map of the same slug.
		// Outside the WordPress root nothing is indexed to weigh, so it stays wordpress.org's.
		$deciding  = null === $this->resumed_premium;
		$premium   = $this->resumed_premium ?? (
			null !== $this->origin
			&& $this->under_wordpress_root( $plugin_dir )
			&& $this->origin->vendor_release( $slug, $version, $plugin_dir, true )
		);
		$miss      = null;
		$checksums = $premium ? $this->fetcher->premium_plugin( $slug, $version, $miss ) : $this->fetcher->plugin( $slug, $version );
		// A vendor's map of another build would report the installed files as modified.
		// Weighed only on the step that decides the component, over a complete index.
		if (
			$premium
			&& $deciding
			&& null !== $checksums
			&& null !== $this->origin
			&& $this->is_index_complete()
			&& ! $this->origin->matches_release( $plugin_dir, $checksums )
		) {
			$checksums = null;
			$miss      = ChecksumsFetcher::PREMIUM_MISS_BUILD_MISMATCH;
		}
		if ( null === $checksums ) {
			if ( $premium ) {
				$this->log_no_vendor_checksums( (string) $miss, $name, $slug, $version );
				$description = $this->premium_unverified_reason( (string) $miss, $name, $slug, $version );
				if ( null !== $description ) {
					return array(
						'id'                     => $key,
						'slug'                   => $slug,
						'name'                   => $name,
						'version'                => $version,
						'unverified'             => true,
						// The ignore identity: a missing vendor map is one reason, whichever miss.
						'unverified_reason'      => ChecksumsFetcher::PREMIUM_MISS_BUILD_MISMATCH === $miss
							? ChecksumsFetcher::PREMIUM_MISS_BUILD_MISMATCH
							: self::UNVERIFIED_NO_VENDOR_MAP,
						'unverified_description' => $description,
					);
				}
			}
			return $bundled
				? array(
					'id'                => $key,
					'slug'              => $slug,
					'name'              => $name,
					'version'           => $version,
					'unverified'        => true,
					'unverified_reason' => self::UNVERIFIED_BUNDLED,
				)
				: null;
		}

		$item = array(
			'id'         => $key,
			'slug'       => $slug,
			'name'       => $name,
			'version'    => $version,
			'dir'        => $plugin_dir,
			'checksums'  => $checksums,
			'find_added' => true,
			'c_type'     => 'plugin',
		);
		if ( $premium ) {
			$item['premium'] = true;
		}
		return $item;
	}

	/**
	 * Why a plugin checked against its vendor's release earns a low "could not verify"
	 * finding instead of a silent skip, or null when the skip stays silent.
	 *
	 * A missing vendor verdict is the cheapest hiding place the majority rule
	 * ({@see PluginOrigin::matches_release()}) leaves an attacker: modify more than
	 * half of a vendor build's files and the folder reads as "another build", or add
	 * an `Update URI` to a wordpress.org plugin and do the same — both drop the plugin
	 * out of verification. So the gap is flagged whenever the vendor's map does not
	 * describe the installed build, and whenever no vendor map can be had but
	 * wordpress.org publishes a release of the same folder name and version. A transient
	 * fetch failure without such a wordpress.org release stays a silent skip.
	 *
	 * @param string $miss A ChecksumsFetcher::PREMIUM_MISS_* reason.
	 */
	private function premium_unverified_reason( string $miss, string $name, string $slug, string $version ): ?string {
		if ( ChecksumsFetcher::PREMIUM_MISS_BUILD_MISMATCH === $miss ) {
			return sprintf(
				/* translators: 1: plugin name, 2: plugin version */
				__( '"%1$s" is updated from outside WordPress.org, but its installed build does not match the vendor\'s published release of version %2$s, so its files could not be verified. The plugin may have been modified. Review it manually.', 'durabl' ),
				$name,
				$version
			);
		}

		$hidden_wporg_plugin = in_array(
			$miss,
			array( ChecksumsFetcher::PREMIUM_MISS_NOT_PUBLISHED, ChecksumsFetcher::PREMIUM_MISS_NO_CREDENTIAL, ChecksumsFetcher::PREMIUM_MISS_NOT_CONSENTED, ChecksumsFetcher::PREMIUM_MISS_UNAVAILABLE ),
			true
		) && null !== $this->fetcher->plugin( $slug, $version );
		if ( ! $hidden_wporg_plugin ) {
			return null;
		}
		return sprintf(
			/* translators: 1: plugin name, 2: plugin version */
			__( '"%1$s" is updated from outside WordPress.org and no checksums of its release could be retrieved from the vendor, but WordPress.org publishes a plugin with the same folder name at version %2$s, so its files could not be verified. The plugin may have been modified. Review it manually.', 'durabl' ),
			$name,
			$version
		);
	}

	/**
	 * Records why a plugin checked against its vendor's release was skipped.
	 *
	 * @param string $miss A ChecksumsFetcher::PREMIUM_MISS_* reason.
	 */
	private function log_no_vendor_checksums( string $miss, string $name, string $slug, string $version ): void {
		$context = array(
			'slug'    => $slug,
			'version' => $version,
			'reason'  => $miss,
		);

		if ( ChecksumsFetcher::PREMIUM_MISS_UNAVAILABLE === $miss ) {
			$this->log_error(
				'plugin_file_hash_no_vendor_checksums',
				sprintf(
					/* translators: %s: plugin name */
					__( 'The files of "%s" were not checked: it is updated from outside WordPress.org, and the checksums of its release could not be retrieved from Trafficmind. The next scan will try again.', 'durabl' ),
					$name
				),
				$context
			);
			return;
		}

		if ( ChecksumsFetcher::PREMIUM_MISS_BUILD_MISMATCH === $miss ) {
			$this->log_info(
				'plugin_file_hash_no_vendor_checksums',
				sprintf(
					/* translators: 1: plugin name, 2: plugin version */
					__( 'The files of "%1$s" were not checked: it is updated from outside WordPress.org, and its installed build does not match the published release of version %2$s', 'durabl' ),
					$name,
					$version
				),
				$context
			);
			return;
		}

		if ( ChecksumsFetcher::PREMIUM_MISS_NOT_CONSENTED === $miss ) {
			$this->log_info(
				'plugin_file_hash_no_vendor_checksums',
				sprintf(
					/* translators: %s: plugin name */
					__( 'The files of "%s" were not checked: it is updated from outside WordPress.org, and without a Trafficmind account the checksums of its release are requested only after Vulnerability database lookup is turned on in Settings → Privacy and data', 'durabl' ),
					$name
				),
				$context
			);
			return;
		}

		$this->log_info(
			'plugin_file_hash_no_vendor_checksums',
			ChecksumsFetcher::PREMIUM_MISS_NO_CREDENTIAL === $miss
				? sprintf(
					/* translators: %s: plugin name */
					__( 'The files of "%s" were not checked: it is updated from outside WordPress.org, and without a Trafficmind account the checksums of its release are requested with this installation\'s key, which Trafficmind has not accepted', 'durabl' ),
					$name
				)
				: sprintf(
					/* translators: %s: plugin name */
					__( 'The files of "%s" were not checked: it is updated from outside WordPress.org, and no checksums of its release are published', 'durabl' ),
					$name
				),
			$context
		);
	}

	/**
	 * Resolves a single-file plugin (e.g. hello.php) into a scan descriptor.
	 *
	 * @param array<string, mixed> $data Plugin header data from get_plugins().
	 * @return array{id: string, slug: string, name: string, version: string, dir: string, checksums: array<string, string|string[]|array{md5: string[], sha256: string[]}>, find_added: bool, c_type?: string, bundled?: bool, core_prefix?: string, wp_version?: string, premium?: bool}|null
	 */
	private function resolve_single_file( string $key, array $data, string $version, string $name ): ?array {
		// TextDomain often matches the WP.org slug; fall back to filename sans .php.
		$text_domain = trim( (string) ( $data['TextDomain'] ?? '' ) );
		$slug        = '' !== $text_domain ? $text_domain : basename( $key, '.php' );

		$core_hash = $this->fetcher->bundled_file_from_core( 'wp-content/plugins/' . $key );
		if ( null !== $core_hash ) {
			// The core feed may carry one or several valid MD5s (TM API) — accept all. The
			// plugin endpoint's build is accepted on its SHA-256 when it publishes one.
			$endpoint = $this->fetcher->plugin( $slug, $version );
			// A single-file bundle (Hello Dolly) has a frozen version but a file that
			// changes across releases, so the current-core hash alone misses a stale copy.
			// Accept the union of its official builds from the /wordpress/checksums/bundled endpoint.
			$accepted = ExpectedDigest::union(
				$core_hash,
				is_array( $endpoint ) ? ( $endpoint[ $key ] ?? null ) : null,
				$this->fetcher->bundled_file_checksums( 'wp-content/plugins/' . $key )
			);
			return array(
				'id'          => $key,
				'slug'        => $slug,
				'name'        => $name,
				'version'     => $version,
				'dir'         => WP_PLUGIN_DIR . '/',
				'checksums'   => array( $key => $accepted ),
				'find_added'  => false,
				'c_type'      => 'plugin',
				'bundled'     => true,
				'core_prefix' => 'wp-content/plugins/',
				'wp_version'  => get_bloginfo( 'version' ),
			);
		}

		$checksums = $this->fetcher->plugin( $slug, $version );

		// If the plugin filename is not a key in the checksums the slug was wrong
		// (resolved to a different plugin) — skip rather than report false positives.
		if ( null === $checksums || ! isset( $checksums[ $key ] ) ) {
			return null;
		}

		// A single file that differs from its wordpress.org entry cannot tell another
		// vendor's plugin from a tampered one, so one updated elsewhere is not compared.
		// But the signal alone proves nothing: a file that IS the wordpress.org release
		// is checked against it, whatever update source the header declares.
		if (
			null !== $this->origin
			&& $this->origin->hosted_elsewhere( $key, $data )
			&& ! $this->matches_wporg_file( $key, $checksums[ $key ] )
		) {
			$this->log_info(
				'plugin_file_hash_no_vendor_checksums',
				sprintf(
					/* translators: 1: plugin name, 2: plugin version */
					__( 'The file of "%1$s" was not checked: it declares an update source outside WordPress.org and differs from the WordPress.org release of version %2$s, so another vendor\'s build cannot be told from a tampered copy', 'durabl' ),
					$name,
					$version
				),
				array(
					'slug'    => $slug,
					'version' => $version,
					'reason'  => ChecksumsFetcher::PREMIUM_MISS_BUILD_MISMATCH,
				)
			);
			return null;
		}

		// Verify only the single plugin file; ignore readme.txt and other package
		// extras that the API may list but that are not installed on disk.
		return array(
			'id'         => $key,
			'slug'       => $slug,
			'name'       => $name,
			'version'    => $version,
			'dir'        => WP_PLUGIN_DIR . '/',
			'checksums'  => array( $key => $checksums[ $key ] ),
			'find_added' => false,
			'c_type'     => 'plugin',
		);
	}

	/**
	 * Whether the one file of a single-file plugin is the wordpress.org release's
	 * file: its indexed digests match the release's entry, on SHA-256 when the
	 * release publishes one. False when the file has no usable digests in the index,
	 * which proves nothing either way.
	 *
	 * @param string                                                  $key      Plugin file relative to WP_PLUGIN_DIR (e.g. "hello.php").
	 * @param string|string[]|array{md5: string[], sha256: string[]} $expected Its wordpress.org checksums entry.
	 */
	private function matches_wporg_file( string $key, $expected ): bool {
		if ( null === $this->file_index ) {
			return false;
		}
		$rel = (string) substr( WP_PLUGIN_DIR . '/' . $key, strlen( ABSPATH ) );
		$md5 = (string) $this->file_index->get_md5( $rel );
		if ( '' === $md5 ) {
			return false;
		}
		$sha256 = ExpectedDigest::has_sha256( $expected ) ? (string) $this->file_index->get_sha256( $rel ) : '';
		return ExpectedDigest::matches( $expected, $md5, $sha256 );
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
		// No original of a premium plugin's file can be fetched, so it is neither repaired nor compared.
		$premium = ! empty( $item['premium'] );
		// Nor of a release the platform marks as not restorable from WordPress.org. A bundled
		// component restores from core.svn, so the standalone map's mark never applies to it.
		$restore_unavailable = ! $premium
			&& empty( $item['bundled'] )
			&& ( ! empty( $modified ) || ! empty( $deleted ) || ! empty( $oversized ) || ! empty( $added ) )
			&& $this->fetcher->restore_unavailable( $slug, $version );
		$reinstall_note      = $restore_unavailable
			? __( 'This release is not available from WordPress.org, so the original cannot be restored. Reinstall the plugin from its source.', 'durabl' )
			: '';

		if ( $premium ) {
			/* translators: 1: relative file path, 2: plugin name */
			$modified_text = __( 'The file "%1$s" in plugin "%2$s" has been modified and differs from the vendor\'s release', 'durabl' );
		} elseif ( $restore_unavailable ) {
			/* translators: 1: relative file path, 2: plugin name */
			$modified_text = __( 'The file "%1$s" in plugin "%2$s" has been modified and differs from the plugin\'s release', 'durabl' );
		} else {
			/* translators: 1: relative file path, 2: plugin name */
			$modified_text = __( 'The file "%1$s" in plugin "%2$s" differs from the official WordPress.org release. Review the change to determine whether it is expected.', 'durabl' );
		}

		foreach ( $modified as $rel ) {
			$finding = $this->medium(
				CheckFinding::TYPE_PLUGIN_FILE,
				sprintf(
					/* translators: 1: plugin name, 2: relative file path from WordPress root */
					__( 'Modified plugin file in %1$s: %2$s', 'durabl' ),
					$name,
					$rel_dir . $rel
				),
				Sentences::join( sprintf( $modified_text, $rel_dir . $rel, $name ), $reinstall_note ),
				array(
					'c_key'    => $slug,
					'can_view' => true,
					'can_fix'  => ! ( $premium || $restore_unavailable ),
					'can_diff' => ! ( $premium || $restore_unavailable ),
				)
			);
			$findings[] = $this->tag_finding( $finding, $item, $rel );
		}

		foreach ( $deleted as $rel ) {
			$finding = $this->medium(
				CheckFinding::TYPE_PLUGIN_FILE,
				sprintf(
					/* translators: 1: plugin name, 2: relative file path from WordPress root */
					__( 'Missing plugin file in %1$s: %2$s', 'durabl' ),
					$name,
					$rel_dir . $rel
				),
				Sentences::join(
					sprintf(
						/* translators: 1: relative file path, 2: plugin name */
						__( 'The file "%1$s" is listed in the official release of plugin "%2$s" but is missing from disk', 'durabl' ),
						$rel_dir . $rel,
						$name
					),
					$reinstall_note
				),
				array(
					'c_key'                         => $slug,
					'can_fix'                       => ! ( $premium || $restore_unavailable ),
					CheckFinding::DATA_MISSING_FILE => true,
				)
			);
			$findings[] = $this->tag_finding( $finding, $item, $rel );
		}

		foreach ( $oversized as $rel ) {
			$mb      = intdiv( FileIndexCheck::MAX_FILE_SIZE, 1024 * 1024 );
			$finding = $this->medium(
				CheckFinding::TYPE_PLUGIN_FILE,
				sprintf(
					/* translators: 1: plugin name, 2: relative file path from WordPress root */
					__( 'Oversized plugin file in %1$s (not verified): %2$s', 'durabl' ),
					$name,
					$rel_dir . $rel
				),
				$premium || $restore_unavailable
					? Sentences::join(
						sprintf(
							/* translators: 1: file size limit in megabytes, 2: plugin name */
							__( 'A file in plugin "%2$s" exceeds the %1$d MB scan limit and could not be verified against the official release. Review it manually.', 'durabl' ),
							$mb,
							$name
						),
						$reinstall_note
					)
					: sprintf(
						/* translators: 1: file size limit in megabytes, 2: plugin name */
						__( 'A file in plugin "%2$s" exceeds the %1$d MB scan limit and could not be verified against the official release. Review it manually or restore it with Repair.', 'durabl' ),
						$mb,
						$name
					),
				// Listed in the release, so it is restored, never removed.
				array_merge(
					array(
						'c_key'     => $slug,
						'can_view'  => true,
						'can_fix'   => ! ( $premium || $restore_unavailable ),
						// Past the size limit no backup copy can be taken, so Repair asks for a go-ahead instead.
						'no_backup' => true,
					),
					$this->delete_flags( DeletePolicy::relative_to_root( $dir . $rel ), true, (string) ( $item['c_type'] ?? 'plugin' ) )
				)
			);
			$findings[] = $this->tag_finding( $finding, $item, $rel );
		}

		if ( $premium ) {
			/* translators: 1: relative file path, 2: plugin name */
			$added_text = __( 'The file "%1$s" in plugin "%2$s" is not part of the vendor\'s release and may have been injected. Delete it only if you did not add it and nothing in the plugin loads it.', 'durabl' );
		} elseif ( $restore_unavailable ) {
			/* translators: 1: relative file path, 2: plugin name */
			$added_text = __( 'The file "%1$s" in plugin "%2$s" is not part of the plugin\'s release and may have been injected. Delete it only if you did not add it and nothing in the plugin loads it.', 'durabl' );
		} else {
			/* translators: 1: relative file path, 2: plugin name */
			$added_text = __( 'The file "%1$s" in plugin "%2$s" is not part of the official WordPress.org release and may have been injected. Delete it only if you did not add it and nothing in the plugin loads it.', 'durabl' );
		}

		foreach ( $added as $rel ) {
			$finding = $this->medium(
				CheckFinding::TYPE_PLUGIN_FILE,
				sprintf(
					/* translators: 1: plugin name, 2: relative file path from WordPress root */
					__( 'Unknown file in plugin %1$s: %2$s', 'durabl' ),
					$name,
					$rel_dir . $rel
				),
				sprintf( $added_text, $rel_dir . $rel, $name ),
				// The checksums were read and do not list it: an extra file.
				array_merge(
					array(
						'c_key'    => $slug,
						'can_view' => true,
					),
					$this->delete_flags( DeletePolicy::relative_to_root( $dir . $rel ), false, (string) ( $item['c_type'] ?? 'plugin' ) )
				)
			);
			$findings[] = $this->tag_finding( $finding, $item, $rel );
		}

		return $findings;
	}
}
