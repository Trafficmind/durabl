/**
 * Put the text domain back into the compiled bundles.
 *
 * `lib/i18n.js` wraps `@wordpress/i18n` so call sites read `__( 'Text' )` instead
 * of repeating `'durabl'` 2,700 times. That is good ergonomics and a fatal
 * problem for extraction: every i18n scanner (WP-CLI's `i18n make-pot`, and the
 * one translate.wordpress.org runs over the uploaded ZIP) is a *static* scanner.
 * It matches a call whose first argument is a string literal and whose domain
 * argument is a string literal too — a domain hidden inside the wrapper's body is
 * a domain the scanner cannot see, so the wrapper made every frontend string
 * invisible: the shipped catalogue held PHP strings only, and no language pack
 * the directory ever builds could contain a single JS string either.
 *
 * This plugin appends the domain literal to each wrapper call at build time, so
 * `frontend/build/*.js` — the files that are actually enqueued, and therefore the
 * files whose paths the JSON catalogue names — carry `__( 'Text', 'durabl' )`
 * the way hand-written WordPress code would. Source stays unchanged; the extra
 * argument is inert at runtime because the wrapper passes the domain itself.
 *
 * Extraction therefore runs against the build output (see bin/i18n.sh), which is
 * also what makes the JSON file names come out right: WordPress looks for
 * `durabl-<locale>-<md5 of the script path relative to the plugin>.json`,
 * and only a catalogue extracted from `frontend/build/<entry>.js` carries that
 * path as its reference.
 */

// Keep in sync with DOMAIN in src/lib/i18n.js and the plugin's Text Domain header.
const DOMAIN = 'durabl';

// Wrapper export => how many arguments it takes before the domain. Mirrors the
// @wordpress/i18n signatures the wrapper forwards to.
const DOMAIN_POSITION = {
	__: 1, // __( text )
	_n: 3, // _n( single, plural, number )
	_x: 2, // _x( text, context )
	_nx: 4, // _nx( single, plural, number, context )
};

// The wrapper module, as imported: the `lib` webpack alias from anywhere, or a
// relative path from inside src/lib itself.
const WRAPPER_MODULE = /^(lib\/i18n|(?:\.\.?\/)+(?:lib\/)?i18n)$/;

module.exports = function i18nDomainPlugin( { types: t } ) {
	return {
		name: 'durabl-i18n-domain',
		visitor: {
			ImportDeclaration( path ) {
				if ( ! WRAPPER_MODULE.test( path.node.source.value ) ) {
					return;
				}

				for ( const specifier of path.node.specifiers ) {
					if ( ! t.isImportSpecifier( specifier ) ) {
						continue;
					}

					const imported = t.isIdentifier( specifier.imported )
						? specifier.imported.name
						: specifier.imported.value;
					const arity = DOMAIN_POSITION[ imported ];

					if ( undefined === arity ) {
						continue;
					}

					/*
					 * A renamed binding cannot survive the build, so refuse it here
					 * rather than let it ship.
					 *
					 * @wordpress/scripts reserves exactly `__`/`_n`/`_x`/`_nx` from
					 * Terser's mangler. Any other local name is mangled to a single
					 * letter in the bundle, and every extractor matches the callee
					 * by name — so `import { __ as translate }` yields a call no
					 * scanner can see, with the build, the tests and the release
					 * gate all green. Nothing imports a helper under another name
					 * today; this keeps it that way.
					 */
					if ( specifier.local.name !== imported ) {
						throw path.buildCodeFrameError(
							`Renaming the i18n helper \`${ imported }\` to \`${ specifier.local.name }\` makes its strings unextractable: ` +
								'only __, _n, _x and _nx are reserved from minification. Import it under its own name.'
						);
					}

					const binding = path.scope.getBinding(
						specifier.local.name
					);

					if ( ! binding ) {
						continue;
					}

					for ( const reference of binding.referencePaths ) {
						const call = reference.parentPath;

						// Only a direct call of the imported name. A reference
						// passed around as a value (`onClick={ __ }`) keeps the
						// wrapper's own domain and needs nothing here.
						if (
							! call ||
							! call.isCallExpression() ||
							call.node.callee !== reference.node
						) {
							continue;
						}

						// Exactly the un-domained arity: anything else is either
						// already domained or a call shape we do not recognise,
						// and appending to it would corrupt the arguments.
						if ( call.node.arguments.length !== arity ) {
							continue;
						}

						call.node.arguments.push( t.stringLiteral( DOMAIN ) );

						/*
						 * Keep the wrapper visible as a callee.
						 *
						 * Terser inlines a single-use arrow function at its call
						 * site, and the wrapper is exactly that in an entry whose
						 * graph calls a given helper once: `_n( a, b, n )` came out
						 * as `((e,t,n,o=a)=>(0,r._n)(e,t,n,o))(a,b,n,"durabl")`,
						 * an IIFE whose callee is no longer the reserved identifier
						 * `_n`. Every extractor matches the callee *name*, so those
						 * call sites were skipped in silence — ai-bot-detection and
						 * settings each lost their only plural string, while entries
						 * with two or more calls of the same helper extracted fine.
						 *
						 * Terser reads `#__NOINLINE__` off the comments before a
						 * call and leaves that call's callee alone. The annotation
						 * itself never reaches the bundle: @wordpress/scripts keeps
						 * only `translators:` comments in the output. It is
						 * prepended, so a translators comment stays adjacent to the
						 * call where the extractor looks for it.
						 */
						t.addComment( call.node, 'leading', '#__NOINLINE__' );
					}
				}
			},
		},
	};
};
