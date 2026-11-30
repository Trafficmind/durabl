<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The build this copy of the plugin is, as the panel reads it.
 *
 * Every request to the panel names the build in its `User-Agent`
 * (`Durabl/<version> (WordPress)`), and that header is the only place the panel
 * takes the version from — the heartbeat and the token exchange carry no version
 * field. The format is the wire contract in `contract/plugin-heartbeat/`.
 *
 * A release reports its bare version. Anything else carries Semantic Versioning
 * build metadata: `release.sh` run outside the release workflow stamps the commit
 * into `DURABL_PLUGIN_BUILD`, and the source tree keeps `source`, so neither a
 * branch build nor a stand reads as a release.
 */
final class PluginBuild {

	private const BUILD_PATTERN = '/^(?:[0-9a-f]{7,40}|source)$/';

	/**
	 * The full version the panel reads: `1.2.0` for a release, `1.2.0+3f8b7fece0a1`
	 * for a build of any other commit, `1.0.0+source` for the source tree.
	 */
	public static function semver(): string {
		$version = defined( 'DURABL_PLUGIN_VERSION' ) ? DURABL_PLUGIN_VERSION : '';
		if ( '' === $version ) {
			return 'unknown';
		}

		$build = defined( 'DURABL_PLUGIN_BUILD' ) ? DURABL_PLUGIN_BUILD : 'source';
		if ( '' === $build ) {
			return $version;
		}

		return $version . '+' . ( 1 === preg_match( self::BUILD_PATTERN, $build ) ? $build : 'source' );
	}

	/**
	 * Whether this build is older than `$version` (MAJOR.MINOR.PATCH). Only
	 * MAJOR.MINOR.PATCH of this build is compared, so a pre-release or a branch
	 * build counts as its release. Never older than an invalid `$version`.
	 */
	public static function older_than( string $version ): bool {
		$own = defined( 'DURABL_PLUGIN_VERSION' ) ? DURABL_PLUGIN_VERSION : '';
		if ( 1 !== preg_match( '/^\d+\.\d+\.\d+$/', $version ) || 1 !== preg_match( '/^(\d+\.\d+\.\d+)/', $own, $core ) ) {
			return false;
		}

		return version_compare( $core[1], $version, '<' );
	}

	public static function user_agent(): string {
		return 'Durabl/' . self::semver() . ' (WordPress)';
	}
}
