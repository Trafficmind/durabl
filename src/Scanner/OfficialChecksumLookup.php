<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Scanner\FileHash\ChecksumsFetcher;
use Durabl\Plugin\Scanner\FileHash\ExpectedDigest;
use Durabl\Plugin\Scanner\FileHash\LineEndings;
use Durabl\Plugin\Scanner\FileHash\PluginOrigin;

defined( 'ABSPATH' ) || exit;

/**
 * Official-release classification of one file for the incremental worker:
 * `known` (matches the official checksum), `vendor` (matches a third party's map of
 * the vendor's release of a plugin updated from outside wordpress.org — part of the
 * release, but not trusted to skip the malware engines), `modified` (a component file
 * that differs), `added` (in a component directory, absent from its checksums) or
 * `unverified` (no usable manifest, or a vendor's map that does not describe the
 * installed build). `known` is decided by {@see ExpectedDigest::matches()}:
 * on SHA-256 wherever the manifest publishes one, on MD5 only for an MD5-only manifest.
 *
 * Only for classification — hash-integrity findings stay with the full scan.
 * Bundled components (default themes, core-bundled plugins) and single-file
 * plugins need the full scan's anchor logic and are `unverified` here.
 *
 * With `$network` false, only checksums the full scan already cached are read:
 * the incremental pipeline makes no request without its own remote opt-in.
 * Manifests are memoised per component for the life of the instance (one tick).
 */
class OfficialChecksumLookup {

	public const KNOWN      = 'known';
	public const VENDOR     = 'vendor';
	public const MODIFIED   = 'modified';
	public const ADDED      = 'added';
	public const UNVERIFIED = 'unverified';

	/** @var ChecksumsFetcher */
	private $fetcher;
	/** @var ScanFileClassifier */
	private $classifier;
	/** @var PluginOrigin|null */
	private $plugin_origin;

	/**
	 * Manifests per component key, loaded once per instance.
	 *
	 * @var array<string,array<string,string|string[]|array{md5: string[], sha256: string[]}>|null>
	 */
	private $manifests = array();

	public function __construct(
		ChecksumsFetcher $fetcher,
		ScanFileClassifier $classifier,
		?PluginOrigin $plugin_origin = null
	) {
		$this->fetcher       = $fetcher;
		$this->classifier    = $classifier;
		$this->plugin_origin = $plugin_origin;
	}

	/**
	 * Classifies one file against its component's official manifest.
	 *
	 * A file that matches once its CRLF line endings are turned into LF is `known`, as
	 * in the full scan's hash checks — decided on $bytes, the same bytes the digests
	 * describe, so it applies only to a file the worker read whole; a streamed one is
	 * compared as it is.
	 *
	 * @param string      $abs    Absolute logical path of the file.
	 * @param string      $md5    MD5 of the bytes just read.
	 * @param string      $sha256 SHA-256 of the same bytes.
	 * @param string|null $bytes  Those bytes, when the worker holds them.
	 * @return array{status:string,component:array{type:string,slug:string,name:string,version:string}}
	 */
	public function lookup( string $abs, string $md5, string $sha256, bool $network, ?string $bytes = null ): array {
		$component = $this->classifier->resolve_component( $abs );
		$located   = $this->manifest_for( $abs, $component, $network );
		if ( null === $located ) {
			return $this->answer( self::UNVERIFIED, $component );
		}
		list( $manifest, $key, $trusted ) = $located;

		if ( ! isset( $manifest[ $key ] ) ) {
			return $this->answer( self::ADDED, $component );
		}
		$match = $trusted ? self::KNOWN : self::VENDOR;
		if ( ExpectedDigest::matches( $manifest[ $key ], $md5, $sha256 ) ) {
			return $this->answer( $match, $component );
		}
		$lf = null !== $bytes ? LineEndings::lf_digests( $bytes ) : null;
		return $this->answer( null !== $lf && ExpectedDigest::matches( $manifest[ $key ], $lf[0], $lf[1] ) ? $match : self::MODIFIED, $component );
	}

	/**
	 * The manifest covering the file, the file's key in it and whether a match makes the
	 * file `known` (false for a third party's map of a vendor's release), or null.
	 *
	 * @param array{type:string,slug:string,name:string,version:string} $component
	 * @return array{0:array<string,string|string[]|array{md5: string[], sha256: string[]}>,1:string,2:bool}|null
	 */
	private function manifest_for( string $abs, array $component, bool $network ): ?array {
		$version = $component['version'];
		if ( '' === $version ) {
			return null;
		}

		switch ( $component['type'] ) {
			case 'core':
				$manifest = $this->memo(
					'core|' . $version,
					function () use ( $network, $version ) {
						return $network ? $this->fetcher->core( $version ) : $this->fetcher->cached_core( $version );
					}
				);
				return null !== $manifest ? array( $manifest, $this->classifier->relative_path( $abs ), true ) : null;

			case 'plugin':
				$root = $this->plugin_root( $component['slug'], $abs );
				if ( null === $root || $this->bundled_plugin( $component['slug'], $network ) ) {
					return null;
				}
				$slug   = $component['slug'];
				$origin = $this->plugin_origin;
				if ( null !== $origin && $origin->vendor_release( $slug, $version, $root, $network ) ) {
					$manifest = $this->memo(
						'premium_plugin|' . $slug . '|' . $version,
						function () use ( $network, $slug, $version, $root, $origin ) {
							$map = $network ? $this->fetcher->premium_plugin( $slug, $version ) : $this->fetcher->cached_premium_plugin( $slug, $version );
							// A map of another build would class the installed files against it.
							return null !== $map && $origin->matches_release( $root, $map ) ? $map : null;
						}
					);
					return null !== $manifest ? array( $manifest, (string) substr( $abs, strlen( $root ) ), false ) : null;
				}
				$manifest = $this->memo(
					'plugin|' . $slug . '|' . $version,
					function () use ( $network, $slug, $version ) {
						return $network ? $this->fetcher->plugin( $slug, $version ) : $this->fetcher->cached_plugin( $slug, $version );
					}
				);
				return null !== $manifest ? array( $manifest, (string) substr( $abs, strlen( $root ) ), true ) : null;

			case 'theme':
				$slug = $component['slug'];
				$root = $this->theme_root( $slug );
				if ( null === $root || Str::starts_with( $slug, 'twenty' ) ) {
					return null;
				}
				$manifest = $this->memo(
					'theme|' . $slug . '|' . $version,
					function () use ( $network, $slug, $version ) {
						return $network ? $this->fetcher->theme( $slug, $version ) : $this->fetcher->cached_theme( $slug, $version );
					}
				);
				return null !== $manifest ? array( $manifest, (string) substr( $abs, strlen( $root ) ), true ) : null;
		}

		return null;
	}

	/**
	 * Whether core ships this plugin. Unknown (no core manifest) counts as
	 * bundled, so a core build is never compared against a standalone package.
	 */
	private function bundled_plugin( string $slug, bool $network ): bool {
		$version = (string) get_bloginfo( 'version' );
		$core    = $this->memo(
			'core|' . $version,
			function () use ( $network, $version ) {
				return $network ? $this->fetcher->core( $version ) : $this->fetcher->cached_core( $version );
			}
		);
		if ( null === $core ) {
			return true;
		}
		$prefix = 'wp-content/plugins/' . $slug . '/';
		foreach ( array_keys( $core ) as $path ) {
			if ( Str::starts_with( (string) $path, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/** Directory root of a directory plugin; null for a single-file plugin. */
	private function plugin_root( string $slug, string $abs ): ?string {
		foreach ( $this->classifier->get_plugin_roots() as $plugin ) {
			if ( $plugin['slug'] === $slug && empty( $plugin['exact'] ) && Str::starts_with( $abs, $plugin['root'] ) ) {
				return $plugin['root'];
			}
		}
		return null;
	}

	private function theme_root( string $slug ): ?string {
		foreach ( $this->classifier->get_theme_roots() as $theme ) {
			if ( $theme['slug'] === $slug ) {
				return $theme['root'];
			}
		}
		return null;
	}

	/**
	 * Loads a manifest once per instance.
	 *
	 * @param callable(): (array<string,string|string[]|array{md5: string[], sha256: string[]}>|null) $load
	 * @return array<string,string|string[]|array{md5: string[], sha256: string[]}>|null
	 */
	private function memo( string $key, callable $load ): ?array {
		if ( ! array_key_exists( $key, $this->manifests ) ) {
			$this->manifests[ $key ] = $load();
		}
		return $this->manifests[ $key ];
	}

	/**
	 * The lookup answer.
	 *
	 * @param array{type:string,slug:string,name:string,version:string} $component
	 * @return array{status:string,component:array{type:string,slug:string,name:string,version:string}}
	 */
	private function answer( string $status, array $component ): array {
		return array(
			'status'    => $status,
			'component' => $component,
		);
	}
}
