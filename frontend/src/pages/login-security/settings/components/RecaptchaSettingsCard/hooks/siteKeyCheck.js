/**
 * The settings card's key check: Google's script is loaded into the admin page
 * with the site key being saved, asked for one token and removed again. The
 * server verifies that token with the secret, which proves the pair. The only
 * load of Google in wp-admin.
 *
 * The admin app renders in a shadow root, but Google's script and its badge
 * live in the light DOM, so everything here goes to `document.head` and
 * `document.body`. The badge is hidden for the duration: this page has no
 * visitor form for it to belong to.
 */

export const KEY_CHECK_ACTION = 'durabl_key_check';

export const KEY_CHECK = Object.freeze( {
	CHECKING: 'checking',
	WORKS: 'works',
	FAILS: 'fails',
	UNREACHABLE: 'unreachable',
} );

const SCRIPT_URL = 'https://www.google.com/recaptcha/api.js';
const MARKER = 'data-durabl-key-check';
const HIDE_BADGE = '.grecaptcha-badge { visibility: hidden !important; }';

export const KEY_CHECK_TIMEOUT_MS = 10000;

// Google's own script adds a second script (the versioned library) next to
// the loader; both are recognisable by path.
const googleScripts = ( doc ) =>
	Array.from( doc.querySelectorAll( 'script[src]' ) ).filter( ( node ) =>
		/\/recaptcha\//.test( node.getAttribute( 'src' ) )
	);

const removeBadges = ( doc ) =>
	doc.querySelectorAll( '.grecaptcha-badge' ).forEach( ( badge ) => {
		const holder =
			badge.parentElement && badge.parentElement !== doc.body
				? badge.parentElement
				: badge;
		holder.remove();
	} );

/**
 * Mint one key-check token with `siteKey`.
 *
 * @param {string}   siteKey
 * @param {Object}   [env]
 * @param {Document} [env.doc]       the light-DOM document
 * @param {Window}   [env.win]       its window
 * @param {number}   [env.timeoutMs] how long Google gets to answer
 * @return {Promise<{outcome: string, token: string}>} `works` with the token, or why there is none
 */
export const mintKeyCheckToken = (
	siteKey,
	{ doc = document, win = window, timeoutMs = KEY_CHECK_TIMEOUT_MS } = {}
) =>
	new Promise( ( resolve ) => {
		const before = new Set( googleScripts( doc ) );
		const hadGrecaptcha = undefined !== win.grecaptcha;

		const style = doc.createElement( 'style' );
		style.setAttribute( MARKER, '' );
		style.textContent = HIDE_BADGE;
		doc.head.appendChild( style );

		const script = doc.createElement( 'script' );
		script.setAttribute( MARKER, '' );
		script.async = true;
		script.src = `${ SCRIPT_URL }?render=${ encodeURIComponent(
			siteKey
		) }`;

		let settled = false;
		let timer = null;

		const finish = ( outcome, token = '' ) => {
			if ( settled ) {
				return;
			}
			settled = true;
			win.clearTimeout( timer );
			script.remove();
			googleScripts( doc )
				.filter( ( node ) => ! before.has( node ) )
				.forEach( ( node ) => node.remove() );
			removeBadges( doc );
			style.remove();
			if ( ! hadGrecaptcha ) {
				delete win.grecaptcha;
				delete win.___grecaptcha_cfg;
			}
			resolve( { outcome, token } );
		};

		// A key Google does not accept for this host can leave `execute()`
		// pending for good; silence is a failure too.
		timer = win.setTimeout( () => finish( KEY_CHECK.FAILS ), timeoutMs );

		script.onerror = () => finish( KEY_CHECK.UNREACHABLE );
		script.onload = () => {
			const api = win.grecaptcha;
			if ( ! api || 'function' !== typeof api.ready ) {
				finish( KEY_CHECK.UNREACHABLE );
				return;
			}
			try {
				api.ready( () => {
					try {
						Promise.resolve(
							api.execute( siteKey, { action: KEY_CHECK_ACTION } )
						).then(
							( token ) =>
								'string' === typeof token && '' !== token
									? finish( KEY_CHECK.WORKS, token )
									: finish( KEY_CHECK.FAILS ),
							() => finish( KEY_CHECK.FAILS )
						);
					} catch {
						finish( KEY_CHECK.FAILS );
					}
				} );
			} catch {
				finish( KEY_CHECK.FAILS );
			}
		};

		doc.head.appendChild( script );
	} );
