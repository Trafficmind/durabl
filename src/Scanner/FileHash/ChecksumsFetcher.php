<?php

namespace Durabl\Plugin\Scanner\FileHash;

use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PluginBuild;
use Durabl\Plugin\Client\RestrictedKeyApiClient;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\ConsentService;
use Durabl\Plugin\Service\RestrictedKeyRegistration;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches file checksums, preferring the Trafficmind API and falling back to the
 * public WP.org endpoints. A connected site asks the platform with its installation
 * token, which also lets the platform fetch and store a release it lacks; a site
 * without an account asks the same public routes with no credential and is answered
 * from what the platform already stores, so a miss there only means "not stored yet".
 * A site without an account asks the platform only with the "Vulnerability database
 * lookup" consent ({@see self::platform_lookup_permitted()}): the lookups name every
 * installed component and its version. Without it core and plugins come from WP.org
 * alone, a standalone theme has no map, and no vendor map is requested.
 * Themes have no WP.org fallback: WordPress.org publishes no theme checksums feed,
 * so a standalone theme's map comes from the platform alone. Default twenty* themes
 * use only the core-bundled lookup, never the standalone map.
 *
 * Cache keys are shared between sources — the data is identical regardless of
 * where it came from, so a hit written by either source is always valid.
 *
 * The cache is a **site transient**: the checksums describe one filesystem, and the scan
 * chain hops blogs (a loopback or cron step lands wherever it lands), so a per-blog
 * transient would be missed by the next step and re-fetch what the batch warm just
 * collapsed into one request. On single-site core stores site transients in the same
 * `wp_options` rows, so nothing there changes.
 *
 * TM failures (network, any HTTP error) fall through silently to WP.org for the
 * kinds that have a WP.org feed — core and plugins — so a TM outage never breaks
 * the scanner there; a theme has no such feed, so a TM failure for a theme
 * resolves to null.  Only WP.org 404s are cached as definitive
 * misses, because a released version's asset either exists on WP.org or it
 * doesn't — that never changes.  TM 404s are NOT cached: TM may simply not have
 * indexed the asset yet, and WP.org might still have it.
 *
 * TTL strategy:
 *   found=true  → FOUND_TTL (24 h): released checksums are immutable.
 *   found=false → NOT_FOUND_TTL (30 min): retry sooner — a newly-released
 *                 version may not have propagated to WP.org yet.
 *
 * Map values are {@see ExpectedDigest} entries. The plugin feeds (the platform's and
 * downloads.wordpress.org's alike) and the platform's theme feed publish a SHA-256 per
 * file, which is kept and decides the match; the core feed and the bundled-component lookups derived
 * from it publish MD5 only.
 *
 * The premium plugin maps ({@see self::premium_plugin()}) are the exception to all of the
 * above: a third party's catalogue of releases sold outside WordPress.org, served by the
 * platform alone to a credential — the installation token, or without an account the
 * restricted key — with no WP.org fallback (WP.org's map of the same slug describes another
 * package), a platform 404 cached as a miss, kept under their own prefix and SHA-256 only.
 * A match against one is never `known` ({@see PluginOrigin}).
 *
 * The platform marks a plugin map whose files cannot be restored from WordPress.org
 * (`restore_unavailable`). The flag is kept beside the map in the cache entry, as the
 * latest answer gave it; an entry without it can be restored.
 */
class ChecksumsFetcher {

	/** Confirmed checksums are immutable once released. */
	const FOUND_TTL = DAY_IN_SECONDS;

	/** Definitive WP.org miss — retry after 30 min in case of new releases. */
	const NOT_FOUND_TTL = 30 * MINUTE_IN_SECONDS;

	/** HTTP timeout for both WP.org and TM API requests. */
	const REQUEST_TIMEOUT = 7;

	/** Max items per batched checksums request — matches the platform cap (wpChecksumsMaxBatch). */
	const BATCH_SIZE = 50;

	/**
	 * Transient prefixes of the per-plugin and per-theme maps. Distinct from the
	 * `chksum_` prefix the MD5-only maps use, so a map cached without its SHA-256
	 * digests is never read as one that has them.
	 */
	const PLUGIN_CACHE_PREFIX = DURABL_PREFIX . 'chksum2_plugin_';
	const THEME_CACHE_PREFIX  = DURABL_PREFIX . 'chksum2_theme_';

	/** Transient prefix of the premium plugin maps, kept apart from the wordpress.org ones of the same slug. */
	const PREMIUM_PLUGIN_CACHE_PREFIX = DURABL_PREFIX . 'chksum2_premium_';

	/** Why premium_plugin() has no map: no account and no usable restricted key (not registered yet, or refused). */
	const PREMIUM_MISS_NO_CREDENTIAL = 'no_credential';

	/**
	 * Why premium_plugin() has no map: no account and no "Vulnerability database lookup"
	 * consent, so the platform was not asked and no key was registered.
	 */
	const PREMIUM_MISS_NOT_CONSENTED = 'not_consented';

	/** Why premium_plugin() has no map: the platform did not answer this time. Never cached. */
	const PREMIUM_MISS_UNAVAILABLE = 'unavailable';

	/** Why premium_plugin() has no map: the platform publishes no SHA-256 map of this release. */
	const PREMIUM_MISS_NOT_PUBLISHED = 'not_published';

	/**
	 * Why a premium map is not used: it does not describe the installed build
	 * ({@see PluginOrigin::matches_release()}). Set by the caller, never by premium_plugin().
	 */
	const PREMIUM_MISS_BUILD_MISMATCH = 'build_mismatch';

	/** @var ApiClient */
	private $api_client;

	/** @var RestrictedKeyRegistration|null */
	private $registration;

	public function __construct( ApiClient $api_client, ?RestrictedKeyRegistration $registration = null ) {
		$this->api_client   = $api_client;
		$this->registration = $registration;
	}

	/**
	 * Returns core file checksums for the given WP version, or null if unavailable.
	 * Keys are paths relative to ABSPATH (e.g. 'wp-admin/admin.php').
	 *
	 * @return array<string, string>|null
	 */
	public function core( string $version ): ?array {
		$locale = get_locale();
		return $this->resolve(
			DURABL_PREFIX . 'chksum_core_' . $version . '_' . $locale,
			array(
				'kind'    => 'core',
				'version' => $version,
				'locale'  => $locale,
			),
			'https://api.wordpress.org/core/checksums/1.0/?version=' . rawurlencode( $version ) . '&locale=' . rawurlencode( $locale ),
			static function ( $body ) {
				return is_array( $body['checksums'] ?? null )
					? array_map( 'strtolower', $body['checksums'] )
					: null;
			}
		);
	}

	/**
	 * Returns plugin file checksums for the given slug + version, or null if not on WP.org.
	 * Keys are relative to the plugin root directory (e.g. 'includes/class-foo.php').
	 *
	 * @return array<string, string|string[]|array{md5: string[], sha256: string[]}>|null
	 */
	public function plugin( string $slug, string $version ): ?array {
		return $this->resolve(
			self::PLUGIN_CACHE_PREFIX . $slug . '_' . $version,
			array(
				'kind'    => 'plugin',
				'slug'    => $slug,
				'version' => $version,
			),
			'https://downloads.wordpress.org/plugin-checksums/' . rawurlencode( $slug ) . '/' . rawurlencode( $version ) . '.json',
			static function ( $body ) {
				return self::extract_digest_map( $body['files'] ?? null );
			}
		);
	}

	/**
	 * Checksums of a plugin sold outside wordpress.org, or null when none are available.
	 *
	 * Only the platform answers, and only to a credential — the installation token, or on a
	 * site without an account the restricted key, registered on first need
	 * ({@see RestrictedKeyRegistration::ensure()}, at most one attempt a minute): there is
	 * no wordpress.org fallback, whose map for the same slug describes another package.
	 * Without an account it is asked only while {@see self::platform_lookup_permitted()},
	 * before any key registration.
	 * Only SHA-256 entries are kept: an MD5 must not decide a match. A 404 is cached as a
	 * miss like a wordpress.org 404, since the platform is the only source; any other
	 * failure is not.
	 *
	 * @param string|null $miss Set to a PREMIUM_MISS_* reason when null is returned, else null.
	 * @param-out string|null $miss
	 * @return array<string, string|string[]|array{md5: string[], sha256: string[]}>|null
	 */
	public function premium_plugin( string $slug, string $version, ?string &$miss = null ): ?array {
		$miss   = null;
		$key    = self::PREMIUM_PLUGIN_CACHE_PREFIX . $slug . '_' . $version;
		$cached = get_site_transient( $key );
		if ( is_array( $cached ) ) {
			if ( ! empty( $cached['found'] ) && is_array( $cached['data'] ?? null ) ) {
				return $cached['data'];
			}
			$miss = self::PREMIUM_MISS_NOT_PUBLISHED;
			return null;
		}
		if ( ! $this->platform_lookup_permitted() ) {
			$miss = self::PREMIUM_MISS_NOT_CONSENTED;
			return null;
		}
		$client = $this->premium_client();
		if ( null === $client ) {
			$miss = self::PREMIUM_MISS_NO_CREDENTIAL;
			return null;
		}

		$query = array(
			'slug'    => $slug,
			'version' => $version,
		);
		try {
			$response = $client->get( '/wordpress/checksums/premium', $query );
		} catch ( ApiException $e ) {
			if ( 404 === $e->status ) {
				set_site_transient( $key, array( 'found' => false ), self::NOT_FOUND_TTL );
				$miss = self::PREMIUM_MISS_NOT_PUBLISHED;
				return null;
			}
			Logger::log_warning(
				'Premium plugin checksums fetch failed.',
				array(
					'kind'   => 'premium_plugin',
					'query'  => $query,
					'status' => $e->status,
				)
			);
			$miss = self::PREMIUM_MISS_UNAVAILABLE;
			return null;
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				'Premium plugin checksums fetch failed.',
				array(
					'kind'  => 'premium_plugin',
					'query' => $query,
					'error' => $e->getMessage(),
				)
			);
			$miss = self::PREMIUM_MISS_UNAVAILABLE;
			return null;
		}

		$checksums = self::extract_digest_map( $response['payload']['resource']['files'] ?? null );
		if ( null !== $checksums ) {
			$checksums = array_filter( $checksums, array( ExpectedDigest::class, 'has_sha256' ) );
		}
		if ( empty( $checksums ) ) {
			$miss = self::PREMIUM_MISS_NOT_PUBLISHED;
			return null;
		}
		set_site_transient(
			$key,
			array(
				'found' => true,
				'data'  => $checksums,
			),
			self::FOUND_TTL
		);
		return $checksums;
	}

	/**
	 * Whether the platform may be asked for checksums: always while the site is connected
	 * (its account covers the request), and without an account only with the
	 * "Vulnerability database lookup" consent ({@see ConsentService::AGREEMENT_VULNERABILITY_SCAN}),
	 * since every lookup names an installed component and its version. Read on each
	 * lookup, so a grant or a revocation applies to the next one. The core-bundled
	 * lookups are not gated: they ran on every site before the platform lookups did.
	 */
	public function platform_lookup_permitted(): bool {
		return $this->api_client->has_credentials()
			|| ConsentService::granted( ConsentService::AGREEMENT_VULNERABILITY_SCAN );
	}

	/**
	 * The client the premium lookup goes through, or null when no credential can be
	 * presented: the account's while connected, otherwise one holding the restricted
	 * key, which is registered now when it has no answered registration. A key client
	 * is built after the registration, since it takes the registration it sends under
	 * when it is built.
	 */
	private function premium_client(): ?ApiClient {
		if ( $this->api_client->has_credentials() ) {
			return $this->api_client;
		}
		if ( RestrictedKeyRegistration::READY !== $this->registration()->ensure() ) {
			return null;
		}
		$client = $this->key_client();

		return $client->has_credentials() ? $client : null;
	}

	/**
	 * A client presenting the restricted key. A seam for tests.
	 */
	protected function key_client(): ApiClient {
		return new RestrictedKeyApiClient( RestrictedKeyApiClient::CONSUMER_CHECKSUMS );
	}

	private function registration(): RestrictedKeyRegistration {
		if ( null === $this->registration ) {
			$this->registration = new RestrictedKeyRegistration();
		}

		return $this->registration;
	}

	/**
	 * Returns theme file checksums for the given slug + version, or null when the platform
	 * has none. Keys are relative to the theme root directory.
	 *
	 * Only the platform answers: WordPress.org publishes no theme checksums feed.
	 * ThemeFileHashCheck calls this only for non-default themes; default twenty*
	 * themes use bundled_checksums() instead.
	 *
	 * @return array<string, string|string[]|array{md5: string[], sha256: string[]}>|null
	 */
	public function theme( string $slug, string $version ): ?array {
		return $this->resolve(
			self::THEME_CACHE_PREFIX . $slug . '_' . $version,
			array(
				'kind'    => 'theme',
				'slug'    => $slug,
				'version' => $version,
			)
		);
	}

	/**
	 * The core() answer from the cache alone: never a network request. Null on a
	 * cache miss as well as on a cached "not found".
	 *
	 * @return array<string, string>|null
	 */
	public function cached_core( string $version ): ?array {
		return $this->cached( DURABL_PREFIX . 'chksum_core_' . $version . '_' . get_locale() );
	}

	/**
	 * The plugin() answer from the cache alone: never a network request.
	 *
	 * @return array<string, string|string[]|array{md5: string[], sha256: string[]}>|null
	 */
	public function cached_plugin( string $slug, string $version ): ?array {
		return $this->cached( self::PLUGIN_CACHE_PREFIX . $slug . '_' . $version );
	}

	/**
	 * The premium_plugin() answer from the cache alone: never a network request.
	 *
	 * @return array<string, string|string[]|array{md5: string[], sha256: string[]}>|null
	 */
	public function cached_premium_plugin( string $slug, string $version ): ?array {
		return $this->cached( self::PREMIUM_PLUGIN_CACHE_PREFIX . $slug . '_' . $version );
	}

	/**
	 * The theme() answer from the cache alone: never a network request.
	 *
	 * @return array<string, string|string[]|array{md5: string[], sha256: string[]}>|null
	 */
	public function cached_theme( string $slug, string $version ): ?array {
		return $this->cached( self::THEME_CACHE_PREFIX . $slug . '_' . $version );
	}

	/**
	 * The data a found entry carries under $key, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	private function cached( string $key ): ?array {
		$cached = get_site_transient( $key );
		return is_array( $cached ) && ! empty( $cached['found'] ) && is_array( $cached['data'] ?? null ) ? $cached['data'] : null;
	}

	/**
	 * Whether the plugin() map cached for this release is marked as one whose files
	 * cannot be restored from WordPress.org. Reads the cache alone, never the network;
	 * false when nothing is cached. The platform marks plugin releases only.
	 */
	public function restore_unavailable( string $slug, string $version ): bool {
		$cached = get_site_transient( self::PLUGIN_CACHE_PREFIX . $slug . '_' . $version );
		return is_array( $cached ) && ! empty( $cached['found'] ) && ! empty( $cached['restore_unavailable'] );
	}

	/**
	 * Pre-warms the per-plugin transient cache in one (or a few) batched requests,
	 * replacing the per-plugin GET /wordpress/checksums calls that resolve() would
	 * otherwise issue one component at a time.
	 *
	 * @param array<string, string> $slug_versions slug => installed version.
	 */
	public function warm_plugins( array $slug_versions ): void {
		$this->warm_batch( '/wordpress/checksums/plugins', self::PLUGIN_CACHE_PREFIX, $slug_versions );
	}

	/**
	 * Theme analogue of warm_plugins(): one batched request fills the per-theme
	 * transients the per-component loop reads. A theme the platform answers without
	 * a map stays uncached, so resolve() asks again. Default twenty* themes are not
	 * included in the batch because they use bundled_checksums() instead.
	 *
	 * @param array<string, string> $slug_versions slug => installed version.
	 */
	public function warm_themes( array $slug_versions ): void {
		$this->warm_batch( '/wordpress/checksums/themes', self::THEME_CACHE_PREFIX, $slug_versions );
	}

	/**
	 * Extracts checksums for a core-bundled directory plugin (e.g. Akismet) from the
	 * core checksums API.  Keys are relative to the plugin root directory.
	 *
	 * WordPress ships some plugins under wp-content/plugins/{slug}/ — for those the
	 * core feed is the authoritative source for the *bundled* build, which can differ
	 * from the standalone WP.org package of the same version number.  This is the
	 * Uses the same source-agnostic core() resolution and prefix-strip as the other
	 * bundled-component lookups, so the result is shaped like plugin().
	 *
	 * @return array<string, string>|null
	 */
	public function plugin_from_core( string $slug ): ?array {
		return $this->core_subtree( 'wp-content/plugins/' . $slug . '/' );
	}

	/**
	 * Returns the core-feed MD5 for a single bundled file addressed by its full
	 * ABSPATH-relative path (e.g. 'wp-content/plugins/hello.php' for the Hello Dolly
	 * single-file plugin, or a 'wp-content/.../index.php' directory guard).
	 *
	 * Used for files that ship with WordPress core but live under wp-content/ without
	 * belonging to a plugin/theme subdirectory.  Source-agnostic via core().
	 *
	 * The TM API feed (extract_digest_map) may carry multiple valid MD5s for one path as an
	 * array, so the return mirrors core()'s value shape — a string or a string[] — and
	 * callers must accept both.
	 *
	 * @return string|string[]|null Lowercase MD5(s), or null if the file is not in the core feed.
	 */
	public function bundled_file_from_core( string $content_path ) {
		$core = $this->core( get_bloginfo( 'version' ) );
		if ( null === $core || ! isset( $core[ $content_path ] ) ) {
			return null;
		}
		return $core[ $content_path ];
	}

	/**
	 * Extracts the subtree of the core checksums feed under $prefix, with the prefix
	 * stripped so the result is shaped like the per-component endpoints (plugin()/theme()).
	 *
	 * Resolves through core(), so it honours the TM API → WP.org precedence and is
	 * source-agnostic.  Returns null when the prefix has no entries (the component is
	 * not bundled with this WordPress release).
	 *
	 * @return array<string, string>|null
	 */
	private function core_subtree( string $prefix ): ?array {
		$core = $this->core( get_bloginfo( 'version' ) );
		if ( null === $core ) {
			return null;
		}

		$prefix_len = strlen( $prefix );
		$result     = array();

		foreach ( $core as $path => $hash ) {
			if ( Str::starts_with( $path, $prefix ) ) {
				// The path starts with the prefix, so the rest is a string, '' at the least.
				$result[ (string) substr( $path, $prefix_len ) ] = $hash;
			}
		}

		return empty( $result ) ? null : $result;
	}

	/**
	 * Resolves a core-bundled component (default theme, bundled directory plugin) at an
	 * installed version to its checksums via the public TM endpoint
	 * GET /wordpress/checksums/bundled (no API key required).
	 *
	 * The backend looks up the candidate core releases for (kind, slug, version) and
	 * returns the subtree of the release whose anchor file matches $anchor_md5 — so a
	 * version that shipped several builds resolves to the exact one on disk. Returns
	 * ['version' => matched_core_release, 'checksums' => path => {@see ExpectedDigest} entry
	 * map — MD5 only, since the subtree comes from the core feed], or null when
	 * there is no mapping, no anchor match, or the endpoint is unavailable. Successful
	 * results are cached so a re-scan does not re-query.
	 *
	 * @param string $kind       'theme' or 'plugin'.
	 * @param string $slug       Component slug.
	 * @param string $version    Installed component version.
	 * @param string $anchor_rel Anchor path relative to the component root (theme: 'style.css').
	 * @param string $anchor_md5 MD5 of the anchor file on disk.
	 * @return array{version: string, checksums: array<string, string|string[]|array{md5: string[], sha256: string[]}>}|null
	 */
	public function bundled_checksums( string $kind, string $slug, string $version, string $anchor_rel, string $anchor_md5 ): ?array {
		$anchor_md5 = strtolower( trim( $anchor_md5 ) );
		if ( '' === $anchor_md5 ) {
			return null;
		}

		$cache_key = DURABL_PREFIX . 'chksum_bundled_' . md5( $kind . '|' . $slug . '|' . $version . '|' . $anchor_rel . '|' . $anchor_md5 );
		$cached    = self::cached_bundled( get_site_transient( $cache_key ) );
		if ( null !== $cached ) {
			return $cached;
		}

		try {
			$response = $this->api_client->get(
				'/wordpress/checksums/bundled',
				array(
					'kind'       => $kind,
					'slug'       => $slug,
					'version'    => $version,
					'anchor'     => $anchor_rel,
					'anchor_md5' => $anchor_md5,
				),
				false
			);
		} catch ( \Throwable $e ) {
			return null;
		}

		$resource     = $response['payload']['resource'] ?? array();
		$core_version = (string) ( $resource['core_version'] ?? '' );
		$checksums    = self::extract_digest_map( $resource['files'] ?? null );
		if ( '' === $core_version || null === $checksums ) {
			return null;
		}

		$result = array(
			'version'   => $core_version,
			'checksums' => $checksums,
		);
		set_site_transient( $cache_key, $result, self::FOUND_TTL );
		return $result;
	}

	/**
	 * A cached bundled_checksums() result, or null when the value is not one: a miss,
	 * so the lookup runs again. Only found results are cached, so a value without a
	 * version or without checksums was never stored by that method.
	 *
	 * @param mixed $cached
	 * @return array{version: string, checksums: array<string, string|string[]|array{md5: string[], sha256: string[]}>}|null
	 */
	private static function cached_bundled( $cached ): ?array {
		if ( ! is_array( $cached ) || ! isset( $cached['version'], $cached['checksums'] )
			|| ! is_string( $cached['version'] ) || '' === $cached['version'] || ! is_array( $cached['checksums'] ) ) {
			return null;
		}

		$checksums = array();
		foreach ( $cached['checksums'] as $path => $entry ) {
			if ( ! ExpectedDigest::is_entry( $entry ) ) {
				return null;
			}
			$checksums[ (string) $path ] = $entry;
		}

		return empty( $checksums ) ? null : array(
			'version'   => $cached['version'],
			'checksums' => $checksums,
		);
	}

	/**
	 * Resolves a single-file bundled component (Hello Dolly) to the union of its valid
	 * MD5s via GET /wordpress/checksums/bundled?kind=file. The file's version header
	 * is frozen while its contents change across releases, so it cannot be matched by version —
	 * the backend returns every distinct official build of the file and the caller
	 * checks membership. Returns the list of accepted MD5s, or null when unmapped or
	 * unavailable. Successful results are cached. The builds come from the core feed, so
	 * they are MD5 only; an entry carrying a SHA-256 is not an MD5 list a caller may
	 * compare on alone, and reads as unavailable.
	 *
	 * @param string $content_path File path relative to ABSPATH (e.g. 'wp-content/plugins/hello.php').
	 * @return string[]|null
	 */
	public function bundled_file_checksums( string $content_path ): ?array {
		$cache_key = DURABL_PREFIX . 'chksum_bundled_file_' . md5( $content_path );
		$cached    = get_site_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return isset( $cached['md5s'] ) ? $cached['md5s'] : null;
		}

		try {
			$response = $this->api_client->get(
				'/wordpress/checksums/bundled',
				array(
					'kind' => 'file',
					'path' => $content_path,
				),
				false
			);
		} catch ( \Throwable $e ) {
			return null;
		}

		$checksums = self::extract_digest_map( $response['payload']['resource']['files'] ?? null );
		$md5s      = ExpectedDigest::md5_only( $checksums[ $content_path ] ?? null );
		if ( null === $md5s ) {
			return null;
		}

		set_site_transient( $cache_key, array( 'md5s' => $md5s ), self::FOUND_TTL );
		return $md5s;
	}

	/**
	 * Cache → TM API (with the installation token when connected, with no credential
	 * otherwise, and only while {@see self::platform_lookup_permitted()}) → WP.org
	 * fallback, when there is a WP.org URL.
	 *
	 * @param array<string, scalar>                                     $tm_query  Query params for the TM checksums endpoint.
	 * @param string|null                                               $wporg_url WP.org feed URL, or null when the platform is the only source.
	 * @param (callable(array<mixed>): (array<string, mixed>|null))|null $extract   Pulls the checksums map out of a decoded WP.org body.
	 * @return array<string, mixed>|null
	 */
	private function resolve( string $key, array $tm_query, ?string $wporg_url = null, ?callable $extract = null ): ?array {
		$cached = get_site_transient( $key );
		if ( is_array( $cached ) ) {
			return (bool) $cached['found'] ? $cached['data'] : null;
		}

		if ( $this->platform_lookup_permitted() ) {
			$restore_unavailable = false;
			$result              = $this->try_tm_api( $tm_query, $restore_unavailable );
			if ( null !== $result ) {
				set_site_transient( $key, self::found_entry( $result, $restore_unavailable ), self::FOUND_TTL );
				return $result;
			}
		}

		if ( null === $wporg_url || null === $extract ) {
			return null;
		}
		return $this->fetch_wporg( $key, $wporg_url, $extract );
	}

	/**
	 * Tries the TM checksums endpoint.  Returns null on any failure so the caller
	 * falls through to WP.org where the kind has one (core and plugins; a theme
	 * resolves to null instead) — a TM outage must never block a scan.
	 *
	 * The TM API returns the v2 envelope: payload.resource.files is always in
	 * {path: {md5, sha256}} format for all asset types (core, plugin, theme); the core
	 * entries carry no sha256. extract_digest_map() normalises each entry to an
	 * {@see ExpectedDigest} entry.
	 *
	 * @param array<string, scalar> $query  kind, slug (optional), version, locale (optional).
	 * @param bool                  $restore_unavailable Set to whether the map is marked as not restorable.
	 * @param-out bool $restore_unavailable
	 * @return array<string, mixed>|null
	 */
	private function try_tm_api( array $query, bool &$restore_unavailable ): ?array {
		$restore_unavailable = false;
		$authenticated       = $this->api_client->has_credentials();
		try {
			$response            = $this->api_client->get( '/wordpress/checksums', $query, $authenticated );
			$resource            = $response['payload']['resource'] ?? null;
			$map                 = self::extract_digest_map( $resource['files'] ?? null );
			$restore_unavailable = null !== $map && self::is_restore_unavailable( $resource );
			return $map;
		} catch ( \Throwable $e ) {
			// Without a credential the platform answers from its store, so a 404 is the
			// ordinary "not stored yet", not a failure worth a line on every scan.
			if ( ! $authenticated && $e instanceof ApiException && 404 === $e->status ) {
				return null;
			}
			Logger::log_warning(
				'Checksums TM API fetch failed.',
				array(
					'query' => $query,
					'error' => $e->getMessage(),
				)
			);
			return null;
		}
	}

	/**
	 * POSTs {slug: version} batches to a TM batch checksums endpoint and writes the
	 * per-item transients that resolve() reads, so the per-component scan loop hits a
	 * warm cache instead of issuing one GET per component.
	 *
	 * Best-effort and source-consistent with resolve(): asks the platform with the
	 * installation token when connected and with no credential otherwise (WP.org has no
	 * batch endpoint; without an account the platform answers from its store only, and is
	 * asked only while {@see self::platform_lookup_permitted()}). Only status='ok'
	 * items are cached; 'not_found' /
	 * 'pending' / 'unavailable' / 'error' are left uncached so resolve() still
	 * issues its single GET (→ WP.org for a plugin; a theme has no WP.org feed),
	 * preserving the "TM 404 is never cached" invariant.  A theme the platform
	 * is still building ('pending') is found by a later scan.  Any transport
	 * failure is logged and swallowed — resolve() stays the source of truth.
	 *
	 * Each response item is matched back to its request by slug (case-insensitively —
	 * the platform lower-cases the echoed slug) and cached under the slug *and* version
	 * as sent, because that is what resolve() keys on (the installed directory name and
	 * installed version).  Items the platform echoes under an unrequested slug, or under
	 * a version it normalised differently from the one sent, are skipped rather than
	 * written under a key resolve() would never read.
	 *
	 * @param array<string, string> $slug_versions slug => version.
	 */
	private function warm_batch( string $endpoint, string $key_prefix, array $slug_versions ): void {
		if ( empty( $slug_versions ) || ! $this->platform_lookup_permitted() ) {
			return;
		}

		$authenticated = $this->api_client->has_credentials();
		foreach ( array_chunk( $slug_versions, self::BATCH_SIZE, true ) as $chunk ) {
			try {
				$response = $this->api_client->post( $endpoint, $chunk, $authenticated );
			} catch ( \Throwable $e ) {
				Logger::log_warning(
					'Checksums batch warm failed — falling back to per-item resolution.',
					array(
						'endpoint' => $endpoint,
						'count'    => count( $chunk ),
						'error'    => $e->getMessage(),
					)
				);
				continue;
			}

			$items = $response['payload']['resource'] ?? null;
			if ( ! is_array( $items ) ) {
				continue;
			}

			// lower(slug) => [slug, version] as sent, so each response item can be matched
			// back to its request regardless of how the platform cases or normalises its echo.
			$sent = array();
			foreach ( $chunk as $slug => $version ) {
				$sent[ strtolower( (string) $slug ) ] = array( (string) $slug, (string) $version );
			}

			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || 'ok' !== ( $item['status'] ?? '' ) ) {
					continue;
				}
				$echoed = strtolower( (string) ( $item['slug'] ?? '' ) );
				// Cache only items we requested, keyed by the slug AND version as sent —
				// what resolve() reads.  An item echoed under an unrequested slug, or under
				// a version the platform normalised differently from the one sent, would
				// land under a key resolve() never queries, so skip it.
				if ( ! isset( $sent[ $echoed ] ) ) {
					continue;
				}
				list( $slug, $version ) = $sent[ $echoed ];
				$map                    = self::extract_digest_map( $item['files'] ?? null );
				if ( '' === $slug || '' === $version || null === $map ) {
					continue;
				}
				set_site_transient( $key_prefix . $slug . '_' . $version, self::found_entry( $map, self::is_restore_unavailable( $item ) ), self::FOUND_TTL );
			}
		}
	}

	/**
	 * Fetches checksums from a WP.org URL with transient caching.
	 *
	 * Cached outcomes:
	 *   200 + valid checksums → FOUND_TTL (24 h): released checksums are immutable.
	 *   404                   → NOT_FOUND_TTL (30 min): retry sooner for new releases.
	 *
	 * Not cached (auto-retry next scan):
	 *   WP_Error, 5xx, rate-limit, malformed or empty body.
	 *
	 * @param callable(array<mixed>): (array<string, mixed>|null) $extract Extracts checksums from decoded JSON body.
	 * @return array<string, string|string[]>|null
	 */
	private function fetch_wporg( string $key, string $url, callable $extract ): ?array {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => self::REQUEST_TIMEOUT,
				// Its own, so WordPress.org is not sent the site's address in WordPress's default.
				'user-agent' => PluginBuild::user_agent(),
			)
		);

		if ( is_wp_error( $response ) ) {
			Logger::log_warning(
				'Checksums fetch failed: network error.',
				array(
					'api_url' => $url,
					'error'   => $response->get_error_message(),
				)
			);
			return null;
		}

		$code = wp_remote_retrieve_response_code( $response );

		if ( 404 === $code ) {
			set_site_transient( $key, array( 'found' => false ), self::NOT_FOUND_TTL );
			return null;
		}

		if ( 200 !== $code ) {
			Logger::log_warning(
				'Checksums fetch failed: unexpected HTTP status.',
				array(
					'api_url' => $url,
					'status'  => $code,
				)
			);
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			return null;
		}

		$checksums = $extract( $body );
		if ( ! is_array( $checksums ) || empty( $checksums ) ) {
			return null;
		}

		set_site_transient(
			$key,
			array(
				'found' => true,
				'data'  => $checksums,
			),
			self::FOUND_TTL
		);
		return $checksums;
	}

	/**
	 * The cache entry of a found map, carrying `restore_unavailable` only when it is set.
	 *
	 * @param array<string, mixed> $data
	 * @return array{found: true, data: array<string, mixed>, restore_unavailable?: true}
	 */
	private static function found_entry( array $data, bool $restore_unavailable ): array {
		$entry = array(
			'found' => true,
			'data'  => $data,
		);
		if ( $restore_unavailable ) {
			$entry['restore_unavailable'] = true;
		}
		return $entry;
	}

	/**
	 * Whether a platform answer (a single resource or a batch item) marks its map as one
	 * whose files cannot be restored from WordPress.org. The platform omits the field otherwise.
	 *
	 * @param mixed $answer
	 */
	private static function is_restore_unavailable( $answer ): bool {
		return is_array( $answer ) && true === ( $answer['restore_unavailable'] ?? null );
	}

	/**
	 * Normalises a files map to path => {@see ExpectedDigest} entry.
	 *
	 * WP.org and the platform return each plugin/theme entry as an object —
	 * {"file.php": {"md5": "abc123", "sha256": "..."}}, either value possibly a list of
	 * valid digests. Where a SHA-256 is present only the SHA-256 is kept, so the match on
	 * that path is decided on it; an entry without one (the core feed) keeps its MD5.
	 *
	 * @param mixed $files Raw value of the 'files' key from the API response.
	 * @return array<string, string|string[]|array{md5: string[], sha256: string[]}>|null
	 */
	private static function extract_digest_map( $files ): ?array {
		if ( ! is_array( $files ) ) {
			return null;
		}
		$result = array();
		foreach ( $files as $path => $data ) {
			$entry = ExpectedDigest::from_feed( $data );
			if ( null !== $entry ) {
				$result[ (string) $path ] = $entry;
			}
		}
		return empty( $result ) ? null : $result;
	}
}
