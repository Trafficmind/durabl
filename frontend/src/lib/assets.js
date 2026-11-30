/**
 * URL of a file shipped under the plugin's `assets/` directory.
 *
 * These URLs are assembled after render, so no server-side rewrite can reach
 * them; the bootstrap hands over the shape instead — `assetsUrl` as the base
 * (already routed through the static-asset proxy when that feature is on for
 * wp-admin), `assetSuffix` to follow the filename in that mode, and
 * `assetVersion` as the cache-busting query after both. Always build such a URL
 * here: concatenating `assetsUrl` directly drops the suffix, which 404s on
 * exactly the servers the suffix exists for, and drops the version, which makes
 * the file cacheable forever with no way to replace it.
 *
 * No base means no URL, rather than a relative one that would resolve against
 * whatever admin page is open.
 *
 * @param {string} path Path relative to the plugin's assets directory.
 * @return {string} Absolute URL, or '' when no base is configured.
 */
export const assetUrl = ( path ) => {
	// Read per call: the bootstrap is injected by an inline script, and a module
	// evaluated before it would freeze the fallback.
	const {
		assetsUrl = '',
		assetSuffix = '',
		assetVersion = '',
	} = window.durabl ?? {};

	if ( ! assetsUrl ) {
		return '';
	}

	// `?ver=` last, after the proxy suffix — the suffix is part of the path the
	// static-asset proxy matches on, so a query ahead of it would swallow it.
	// Nothing else versions these files: they never pass through webpack (no
	// content hash) or wp_enqueue_* (no `ver` appended by core), so without this
	// a replaced logo or flag is served from cache on heuristic freshness alone.
	// Mirrors Admin::asset_url() — keep the four parts in this order.
	const version = assetVersion
		? `?ver=${ encodeURIComponent( assetVersion ) }`
		: '';

	return `${ assetsUrl }${ path }${ assetSuffix }${ version }`;
};
