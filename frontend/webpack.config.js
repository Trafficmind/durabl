const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const DependencyExtractionWebpackPlugin = require( '@wordpress/dependency-extraction-webpack-plugin' );
const CopyWebpackPlugin = require( 'copy-webpack-plugin' );
const RtlCssPlugin = require( '@wordpress/scripts/plugins/rtlcss-webpack-plugin' );
const crypto = require( 'crypto' );
const fs = require( 'fs' );
const path = require( 'path' );

const i18nDomainPlugin = require.resolve( './tools/babel-plugin-i18n-domain' );
// Writes frontend/build/shared-chunks.php, which Admin::enqueue_shared_chunks()
// reads so a page downloads only the shared chunks its own runtime requires.
const SharedChunkManifestPlugin = require( './tools/shared-chunk-manifest-plugin' );

/*
 * Cache buster for the i18n-domain plugin.
 *
 * babel-loader inherits `cacheDirectory: true` from @wordpress/scripts and keys
 * the cache on `JSON.stringify( { options, … } )`, where `options.plugins` holds
 * nothing but this file's *path*. Editing the transform therefore does not
 * invalidate node_modules/.cache/babel-loader, and an incremental `make build`
 * silently re-emits the old output for every unchanged source — a stale .pot that
 * bin/i18n.sh cannot catch, since its guard fires on zero frontend references and
 * never on a partial miss. (release.sh is safe either way: `npm ci` wipes the
 * cache.) Passing the content hash as a plugin option puts it inside the `options`
 * babel-loader already hashes, which keeps every other default cache input —
 * @babel/core version, the inherited presets — working as it does now; an explicit
 * `cacheIdentifier` would replace all of them with just this.
 */
const i18nDomainPluginHash = crypto
	.createHash( 'sha1' )
	.update( fs.readFileSync( i18nDomainPlugin ) )
	.digest( 'hex' );

// Same test @wordpress/scripts applies: `start` runs in development, `build` in production.
const isProduction = process.env.NODE_ENV === 'production';

/*
 * Module predicates for the splitChunks cacheGroups below.
 *
 * `nameForCondition()` is webpack's own accessor for "the path this module was
 * resolved from" and is what its docs use for cacheGroup tests. Reading
 * `module.resource` instead misses concatenated and generated modules, which
 * silently leaves part of a dependency behind in the entry bundles.
 *
 * The mini-extract guard matters more than it looks: MiniCssExtractPlugin
 * represents extracted CSS as modules whose condition name is still the .css
 * file. Without the type check those would be pulled out of the per-entry
 * <entry>.css, and the shadow-DOM pages load that file by URL
 * (Admin::enqueue_page_assets passes it to JS) — the styles would simply
 * disappear from those pages. Raw-loaded CSS is a JS module exporting a string
 * and is safe; extracted CSS is not.
 *
 * `shared-styles` keys on the *loader*, not on the `.css` extension, and that
 * distinction is what makes the chunk optional per page. One .css file yields up
 * to three modules — the extracted CssModule, the css-loader module exporting
 * the class-name map, and (for the six shadow imports) the raw-loader module
 * holding the text. Matching on the extension swept the class-name maps in too,
 * and every page has those, so every page needed the chunk however little of it
 * it used: `settings` and `tools` were handed ~890KB of shadow stylesheet text
 * for a handful of hashed class names. `module.loaders` names the loader chain
 * webpack actually ran, so it separates the three exactly. Raw-loaded modules
 * are CommonJS (`module.exports = "…"`), so they are never concatenated and
 * never mini-extracted — no extra guard needed on this one.
 */
const conditionOf = ( module ) =>
	typeof module.nameForCondition === 'function'
		? module.nameForCondition() || ''
		: '';

const isMiniExtract = ( module ) => ! module.type?.startsWith( 'javascript' );

const isNodeModule = ( module ) =>
	/[\\/]node_modules[\\/]/.test( conditionOf( module ) );

const isCssPath = ( module ) => /\.css$/.test( conditionOf( module ) );

const isRawLoaded = ( module ) =>
	( module.loaders ?? [] ).some( ( { loader } ) =>
		/[\\/]raw-loader[\\/]/.test( loader )
	);

// The world map's TopoJSON. A `json` module, so `vendor`'s mini-extract guard
// (`type` must start with `javascript`) never takes it, and without a group of
// its own every page drawing a map carried a private ~105KB copy.
const isWorldAtlas = ( module ) =>
	/[\\/]node_modules[\\/]world-atlas[\\/]/.test( conditionOf( module ) );

// Logos, marks and the icon barrel: drawn markup with no __() in it (bin/i18n.sh
// fails the build if a string is ever extracted under brand.js), imported by
// every page through the header and the footer. Their `.svg` imports are
// javascript modules too — @wordpress/scripts' svgr + url-loader rule turns each
// into a base64 data URI — so the logos two or more pages share land here once
// instead of in every entry. The extracted CSS of those folders is excluded like
// vendor's, since the shadow pages load <entry>.css by URL.
//
// The SVGs stay data URIs on purpose, not files: webpack would build a file's URL
// in the browser from the running script's folder, and with the wp-admin static
// proxy on that folder is a `/tm-assets/` path whose `.tmproxy` suffix the image
// URL would lack — a 404 on the servers the suffix exists for (see lib/assets.js).
const isBrandArtwork = ( module ) =>
	/[\\/]src[\\/]assets[\\/](brand|icons)[\\/]/.test(
		conditionOf( module )
	) && ! isMiniExtract( module );

// The plugin's own JavaScript under frontend/src: components/, lib/, hooks/,
// providers/, api/ and the page code two entries import. Unlike the groups
// above, these modules hold __() calls, which is why `common` is the one shared
// chunk with a translation catalogue of its own (see the splitChunks comment).
// Only `javascript/*` modules qualify, as for `vendor`: the extracted CSS of a
// component stays in <entry>.css, which the shadow pages load by URL. The
// css-loader module that exports a stylesheet's class-name map is JavaScript and
// may move; the raw-loaded stylesheet text belongs to `shared-styles`.
const isOwnCode = ( module ) =>
	/[\\/]frontend[\\/]src[\\/]/.test( conditionOf( module ) ) &&
	! isNodeModule( module ) &&
	! isMiniExtract( module ) &&
	! isRawLoaded( module ) &&
	! isBrandArtwork( module );

// Entries that keep their own copy of the shared code instead of loading
// `common`. `common.js` is the union of what any two admin pages share, so it is
// much larger than what these two entries use: `account-security` runs on a
// public page (LoginSecurity\CustomerSurface) and `setup` is the one-time
// privacy screen (Admin\FirstRunSetup). Both stay small without it.
const UNSHARED_ENTRIES = [ 'account-security', 'setup' ];

// Automatic JSX transform: our own sources import react/jsx-runtime like the
// compiled packages in node_modules do. It stays bundled (core registers it only
// from 6.6) and reads React itself from `window.React`, like the rest (see the
// dependency-extraction note below). The classic transform compiled JSX to a bare
// `React.createElement` global, which only resolved while some script had put
// React on `window`; the automatic one never depends on that global name.
// The i18n-domain plugin runs beside it: it re-inserts the text domain that
// lib/i18n.js hides, without which no string extractor — ours or
// translate.wordpress.org's — can see a single frontend string. See the header
// of tools/babel-plugin-i18n-domain.js.
const rules = defaultConfig.module.rules.map( ( rule ) => {
	if ( rule.use && Array.isArray( rule.use ) ) {
		return {
			...rule,
			use: rule.use.map( ( loader ) => {
				if (
					loader.loader &&
					loader.loader.includes( 'babel-loader' )
				) {
					return {
						...loader,
						options: {
							...loader.options,
							plugins: [
								...( loader.options?.plugins ?? [] ),
								[
									'@babel/plugin-transform-react-jsx',
									{ runtime: 'automatic' },
								],
								[
									i18nDomainPlugin,
									{ cacheKey: i18nDomainPluginHash },
								],
							],
						},
					};
				}
				if (
					loader.loader &&
					/[/\\]css-loader[/\\]/.test( loader.loader )
				) {
					return {
						...loader,
						options: {
							...loader.options,
							url: false,
							// Readable CSS-module class names in a development build
							// (`SegmentedTabs__tab--a1B2c`), so DevTools shows which
							// component a rule comes from. The production build keeps
							// css-loader's short hashes.
							...( ! isProduction && {
								modules: {
									...loader.options?.modules,
									localIdentName:
										'[folder]__[local]--[hash:base64:5]',
								},
							} ),
						},
					};
				}
				return loader;
			} ),
		};
	}
	return rule;
} );

// The reputation providers' PNG logos (`pages/scan/common/ProviderMark`) become
// data URIs instead of files under `build/images/`, for the reason the SVGs stay
// inline (see `isBrandArtwork`): a file's URL would be built from the script's
// folder and miss the static proxy's `.tmproxy` suffix. The default image rule
// skips them so the two rules never both claim one file.
const REPUTATION_LOGO =
	/[\\/]src[\\/]assets[\\/]brand[\\/]reputation[\\/][^\\/]+\.png$/;

const isImageResourceRule = ( rule ) =>
	rule.type === 'asset/resource' &&
	rule.test instanceof RegExp &&
	rule.test.test( 'logo.png' );

const moduleRules = [
	...rules.map( ( rule ) =>
		isImageResourceRule( rule )
			? { ...rule, exclude: REPUTATION_LOGO }
			: rule
	),
	{ test: REPUTATION_LOGO, type: 'asset/inline' },
];

/*
 * React and ReactDOM are read from the page, not bundled: the global each
 * request resolves to and the script handle that provides it. `react-dom/client`
 * is the same ReactDOM — the browser build carries `createRoot` on it.
 * `react/jsx-runtime` stays bundled (core registers it only from 6.6) and
 * resolves its own `react` import here like any other module.
 */
const REACT_EXTERNALS = {
	react: { global: 'React', handle: 'react' },
	'react-dom': { global: 'ReactDOM', handle: 'react-dom' },
	'react-dom/client': { global: 'ReactDOM', handle: 'react-dom' },
};

// The fallback copies Admin registers below WordPress 6.2: React's own browser
// builds, copied as published (they set `window.React`/`window.ReactDOM`). Found
// through each package's folder: neither exports its `umd/` files by name.
const REACT_FALLBACK_FILES = [
	[ 'react', 'umd/react.production.min.js' ],
	[ 'react-dom', 'umd/react-dom.production.min.js' ],
].map( ( [ pkg, file ] ) =>
	path.join(
		path.dirname( require.resolve( `${ pkg }/package.json` ) ),
		file
	)
);

module.exports = {
	...defaultConfig,
	// Expand the per-error appendix (resolved paths / extensions tried) instead
	// of webpack 5's default "N errors have detailed information that is not
	// shown" — makes module-resolution failures debuggable straight from CI.
	stats: {
		...( typeof defaultConfig.stats === 'object'
			? defaultConfig.stats
			: {} ),
		errorDetails: true,
	},
	entry: {
		analytics: path.resolve( __dirname, 'src/pages/analytics/index.jsx' ),
		'crawl-control': path.resolve(
			__dirname,
			'src/pages/crawl-control/index.jsx'
		),
		'ai-bot-detection': path.resolve(
			__dirname,
			'src/pages/ai-bot-detection/index.jsx'
		),
		dashboard: path.resolve( __dirname, 'src/pages/dashboard/index.jsx' ),
		setup: path.resolve( __dirname, 'src/pages/setup/index.jsx' ),
		settings: path.resolve( __dirname, 'src/pages/settings/index.jsx' ),
		plans: path.resolve( __dirname, 'src/pages/plans/index.jsx' ),
		scan: path.resolve( __dirname, 'src/pages/scan/index.jsx' ),
		waf: path.resolve( __dirname, 'src/pages/waf/index.jsx' ),
		'ssl-tls': path.resolve( __dirname, 'src/pages/ssl-tls/index.jsx' ),
		tools: path.resolve( __dirname, 'src/pages/tools/index.jsx' ),
		'login-security': path.resolve(
			__dirname,
			'src/pages/login-security/index.jsx'
		),
		performance: path.resolve(
			__dirname,
			'src/pages/performance/index.jsx'
		),
		caching: path.resolve( __dirname, 'src/pages/caching/index.jsx' ),
		cdn: path.resolve( __dirname, 'src/pages/cdn/index.jsx' ),
		dns: path.resolve( __dirname, 'src/pages/dns/index.jsx' ),
		'ddos-protection': path.resolve(
			__dirname,
			'src/pages/ddos-protection/index.jsx'
		),
		'vpn-security': path.resolve(
			__dirname,
			'src/pages/vpn-security/index.jsx'
		),
		// The account's own sections on a front-end page, enqueued by
		// LoginSecurity\CustomerSurface rather than by Admin.
		'account-security': path.resolve(
			__dirname,
			'src/pages/account-security/index.jsx'
		),
	},
	module: {
		...defaultConfig.module,
		rules: moduleRules,
	},
	/*
	 * React and ReactDOM are external, everything else is bundled.
	 *
	 * WordPress registers React 18 under `react`/`react-dom` from 6.2, and a
	 * plugin may not ship its own copy of a library core provides, so the bundles
	 * read `window.React`/`window.ReactDOM` and each `.asset.php` names the two
	 * handles (REACT_EXTERNALS above). Below 6.2 core has no React (before 5.0)
	 * or one too old for `createRoot` (16/17), so Admin::build_asset() swaps the
	 * two handles for the fallback copies in build/react/ (REACT_FALLBACK_FILES),
	 * registered under `durabl-react`/`durabl-react-dom`.
	 *
	 * Every other package stays bundled — `react/jsx-runtime` and every
	 * @wordpress/* one — because WordPress 4.7 registers none of their handles
	 * (`react-jsx-runtime`, `wp-element`, `wp-i18n`, …) and a missing dependency
	 * makes WordPress skip the page script without a word. `useDefaults: false`
	 * keeps the default @wordpress/* mapping off; release.sh checks the handles
	 * the `.asset.php` files name.
	 *
	 * Translations are the one place core's copy is still used: on 5.0+
	 * wp_set_script_translations() feeds `wp.i18n`, and lib/i18n.js reads through
	 * it — see Admin::set_script_translations().
	 *
	 * RtlCssPlugin is dropped: it wrote an `<entry>-rtl.css` beside every
	 * stylesheet, half of the CSS in the ZIP, and nothing loads one — the shadow
	 * pages <link> `<entry>.css` by URL and the two light-DOM pages enqueue it
	 * without `wp_style_add_data( …, 'rtl', 'replace' )`.
	 */
	plugins: [
		...defaultConfig.plugins.filter(
			( plugin ) =>
				! ( plugin instanceof DependencyExtractionWebpackPlugin ) &&
				! ( plugin instanceof RtlCssPlugin )
		),
		new DependencyExtractionWebpackPlugin( {
			useDefaults: false,
			requestToExternal: ( request ) =>
				REACT_EXTERNALS[ request ]?.global,
			requestToHandle: ( request ) => REACT_EXTERNALS[ request ]?.handle,
		} ),
		new CopyWebpackPlugin( {
			patterns: REACT_FALLBACK_FILES.map( ( file ) => ( {
				from: file,
				to: 'react/[name][ext]',
			} ) ),
		} ),
		new SharedChunkManifestPlugin(),
	],
	/*
	 * Pull the code every admin page shares out of the 13 per-page bundles.
	 *
	 * @wordpress/scripts ships `cacheGroups.default: false`, so nothing was ever
	 * split: each entry embedded its own private copy of React Query, recharts,
	 * FontAwesome and — the expensive part at the time — the raw-loaded stylesheet
	 * text injected into every shadow root, then still the Falcon theme. That put
	 * ~16MB of JS in frontend/build for ~3MB of distinct code, in a plugin whose
	 * ZIP has a hard 10MB ceiling at wordpress.org. The stylesheet half is ~35KB
	 * since that theme was deleted; the group stays because the next global sheet
	 * added to lib/mountShadowApp.js's list would otherwise be copied per entry.
	 *
	 * ONE RULE GOVERNS WHAT MAY MOVE: a translatable string may only land in a
	 * chunk that has a translation catalogue of its own. The per-script JSON
	 * catalogue is named after the md5 of 'frontend/build/<chunk>.js' (see
	 * bin/i18n.sh and Admin::set_script_translations()), and a catalogue is loaded
	 * only for a handle wp_set_script_translations() was called for. A string
	 * extracted under any other chunk's path is loaded by nobody and ships
	 * untranslated, with no error anywhere. The groups below keep to it:
	 *
	 *   vendor        node_modules only. tools/babel-plugin-i18n-domain.js never
	 *                 runs there (babel-loader excludes node_modules), so no
	 *                 module in it can carry our text domain.
	 *   shared-styles modules pulled in through raw-loader. These are stylesheet
	 *                 text, not code — there is no __() to extract.
	 *   geo           world-atlas' TopoJSON: data, not code.
	 *   brand         src/assets/brand and src/assets/icons: our own JSX, but
	 *                 drawn markup only.
	 *   common        the rest of our own JavaScript that two or more admin pages
	 *                 import (components/, lib/, hooks/, providers/, api/, shared
	 *                 page code). It holds __() calls, so it is the one shared
	 *                 chunk with a catalogue: Admin::enqueue_shared_chunks()
	 *                 calls Admin::set_script_translations() for its handle
	 *                 (Admin::TRANSLATED_SHARED_CHUNKS), and bin/i18n.sh builds
	 *                 the catalogue for frontend/build/common.js like an entry's.
	 *
	 * bin/i18n.sh fails the build if a string is ever extracted under vendor.js,
	 * shared-styles.js, geo.js or brand.js, which have no catalogue.
	 *
	 * `common` takes no module from UNSHARED_ENTRIES: those entries keep their
	 * own copy of what they import, as before.
	 *
	 * Splitting `common` does not change the CSS. Only JavaScript modules move;
	 * the extracted stylesheet of a component stays in each <entry>.css, in the
	 * same order, because mini-css-extract orders CSS by the module graph and not
	 * by chunk.
	 *
	 * `minChunks: 2` keeps a dependency used by a single page in that page,
	 * so the light entries (settings, tools) do not start paying for recharts.
	 * Each group has a fixed name, so a page downloads the whole group even
	 * where it uses only part of it: `settings` loads all of `common` as it
	 * loads all of `vendor`. The other way, webpack names a chunk per set of
	 * pages that share it, which was measured at 66 files and ~30 <script>
	 * tags per page.
	 */
	optimization: {
		...defaultConfig.optimization,
		splitChunks: {
			...( defaultConfig.optimization?.splitChunks ?? {} ),
			cacheGroups: {
				// Keeps wp-scripts' own `style` group and its `default: false`.
				...( defaultConfig.optimization?.splitChunks?.cacheGroups ??
					{} ),
				'shared-styles': {
					test: isRawLoaded,
					name: 'shared-styles',
					chunks: 'all',
					minChunks: 2,
					minSize: 0,
					// Above `vendor` so a node_modules sheet imported through
					// raw-loader (react-datepicker.css) lands here with the rest
					// of the injected stylesheet text rather than in the JS
					// bundle — one file per kind of thing.
					priority: 20,
					reuseExistingChunk: true,
				},
				vendor: {
					test: ( module ) =>
						isNodeModule( module ) &&
						! isCssPath( module ) &&
						! isMiniExtract( module ),
					name: 'vendor',
					chunks: 'all',
					minChunks: 2,
					minSize: 0,
					priority: 10,
					reuseExistingChunk: true,
				},
				// Its own chunk rather than part of `vendor`, which every page
				// loads: only the pages that draw a map download the map.
				geo: {
					test: isWorldAtlas,
					name: 'geo',
					chunks: 'all',
					minChunks: 2,
					minSize: 0,
					priority: 10,
					reuseExistingChunk: true,
				},
				brand: {
					test: isBrandArtwork,
					name: 'brand',
					chunks: 'all',
					minChunks: 2,
					minSize: 0,
					priority: 10,
					reuseExistingChunk: true,
				},
				// Below the other groups, so a module one of them claims
				// stays there.
				common: {
					test: isOwnCode,
					name: 'common',
					chunks: ( chunk ) =>
						! UNSHARED_ENTRIES.includes( chunk.name ),
					minChunks: 2,
					minSize: 0,
					priority: 0,
					reuseExistingChunk: true,
				},
			},
		},
	},
	resolve: {
		...defaultConfig.resolve,
		alias: {
			...( defaultConfig.resolve?.alias ?? {} ),
			'@api': path.resolve( __dirname, 'src/api' ),
			lib: path.resolve( __dirname, 'src/lib' ),
			providers: path.resolve( __dirname, 'src/providers' ),
			hooks: path.resolve( __dirname, 'src/hooks' ),
			constants: path.resolve( __dirname, 'src/constants' ),
			assets: path.resolve( __dirname, 'src/assets' ),
			components: path.resolve( __dirname, 'src/components' ),
			analyticsCommon: path.resolve(
				__dirname,
				'src/pages/analytics/common'
			),
		},
	},
};
