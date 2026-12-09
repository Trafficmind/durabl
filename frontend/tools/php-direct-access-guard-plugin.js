/**
 * Puts the direct-access guard into every PHP file the build emits.
 *
 * Every PHP file the plugin ships starts with `defined( 'ABSPATH' ) || exit;`, so a
 * request for the file's URL runs nothing (wordpress.org plugin review). The build
 * writes PHP files too: `<entry>.asset.php` from
 * `@wordpress/dependency-extraction-webpack-plugin`, which has no option for a
 * header, and `shared-chunks.php` from `SharedChunkManifestPlugin`, which writes the
 * guard itself. This plugin rewrites
 *
 *     <?php return array( … );
 *
 * as
 *
 *     <?php
 *     defined( 'ABSPATH' ) || exit;
 *     return array( … );
 *
 * so the array a file returns is unchanged and `Admin.php` reads it as before. A file
 * that already holds the guard is left as it is. A PHP file that does not start with
 * `<?php` fails the build: the guard could not be put first in it.
 *
 * It runs after the dependency extraction plugin, which adds the `.asset.php` files at
 * `PROCESS_ASSETS_STAGE_ANALYSE`.
 */
class PhpDirectAccessGuardPlugin {
	apply( compiler ) {
		const { Compilation, sources, WebpackError } = compiler.webpack;

		compiler.hooks.thisCompilation.tap(
			PhpDirectAccessGuardPlugin.name,
			( compilation ) => {
				compilation.hooks.processAssets.tap(
					{
						name: PhpDirectAccessGuardPlugin.name,
						stage: Compilation.PROCESS_ASSETS_STAGE_ANALYSE + 1,
					},
					( assets ) => {
						for ( const name of Object.keys( assets ) ) {
							if ( ! name.endsWith( '.php' ) ) {
								continue;
							}

							const php = String(
								compilation.getAsset( name ).source.source()
							);
							const guarded =
								PhpDirectAccessGuardPlugin.guard( php );

							if ( null === guarded ) {
								compilation.errors.push(
									new WebpackError(
										`${ name } does not start with "<?php", so the direct-access guard cannot be put first in it.`
									)
								);
							} else if ( guarded !== php ) {
								compilation.updateAsset(
									name,
									new sources.RawSource( guarded )
								);
							}
						}
					}
				);
			}
		);
	}

	/**
	 * @param {string} php The PHP file as emitted.
	 * @return {?string} The file with the guard right after the opening tag, the file
	 *                   unchanged when it already holds the guard, or null when it does
	 *                   not start with an opening tag.
	 */
	static guard( php ) {
		if ( ! /^<\?php\s/.test( php ) ) {
			return null;
		}
		if ( php.includes( PhpDirectAccessGuardPlugin.GUARD ) ) {
			return php;
		}

		return php.replace(
			/^<\?php\s+/,
			`<?php\n${ PhpDirectAccessGuardPlugin.GUARD }\n`
		);
	}
}

PhpDirectAccessGuardPlugin.GUARD = "defined( 'ABSPATH' ) || exit;";

module.exports = PhpDirectAccessGuardPlugin;
