import { useEffect, useRef, useState } from '@wordpress/element';

const COPIED_MS = 3000;

/**
 * The browser refused every way to copy. Where the text had to be fetched first
 * (a non-secure admin in Safari), the click no longer counts by the time it
 * arrives, while a second click copies text the page already holds.
 */
export class CopyRefusedError extends Error {
	constructor() {
		super( 'Copy refused' );
		this.name = 'CopyRefusedError';
	}
}

/**
 * Copies through a selected, off-screen field: the one way left where the browser
 * withholds `navigator.clipboard` (any admin not served over HTTPS).
 *
 * @param {string}       text
 * @param {?HTMLElement} trigger the control that asked; focus returns to it
 */
const copyThroughSelection = ( text, trigger ) => {
	const doc = trigger?.ownerDocument ?? document;
	const field = doc.createElement( 'textarea' );

	field.value = text;
	field.setAttribute( 'readonly', '' );
	field.style.position = 'fixed';
	field.style.opacity = '0';
	doc.body.appendChild( field );
	field.focus();
	field.select();

	const copied = doc.execCommand( 'copy' );

	field.remove();
	trigger?.focus?.();

	if ( ! copied ) {
		throw new CopyRefusedError();
	}
};

/**
 * Copies text that may still be fetched. Text the getter already holds is copied
 * inside the click itself. Where the browser accepts a pending clipboard item, the
 * write starts inside the click and waits for the text, which is what a browser that
 * wants the copy to come straight from the click (Safari) needs; elsewhere the text
 * is awaited and copied like any other, and a browser that refuses that late copy
 * rejects with `CopyRefusedError`.
 *
 * @param {function(): (string|Promise<string>)} getText the text, or a promise of it
 * @param {?HTMLElement}                         trigger
 * @return {Promise<void>} settles once the text is on the clipboard, rejects if it is not
 */
export const copyPendingText = ( getText, trigger ) => {
	let result;
	try {
		result = getText();
	} catch ( error ) {
		return Promise.reject( error );
	}
	if ( typeof result?.then !== 'function' ) {
		return result
			? copyText( result, trigger )
			: Promise.reject( new Error( 'Nothing to copy' ) );
	}

	const clipboard = window.navigator?.clipboard;
	const fetched = Promise.resolve( result ).then( ( text ) =>
		text ? text : Promise.reject( new Error( 'Nothing to copy' ) )
	);

	if ( clipboard?.write && typeof window.ClipboardItem === 'function' ) {
		const item = new window.ClipboardItem( {
			'text/plain': fetched.then(
				( text ) => new window.Blob( [ text ], { type: 'text/plain' } )
			),
		} );
		return clipboard
			.write( [ item ] )
			.catch( () =>
				fetched.then( ( text ) => copyText( text, trigger ) )
			);
	}

	return fetched.then( ( text ) => copyText( text, trigger ) );
};

/**
 * @param {string}       text
 * @param {?HTMLElement} trigger
 * @return {Promise<void>} settles once the text is on the clipboard, rejects if it is not
 */
export const copyText = ( text, trigger ) => {
	const clipboard = window.navigator?.clipboard;
	if ( ! clipboard?.writeText ) {
		return new Promise( ( resolve ) =>
			resolve( copyThroughSelection( text, trigger ) )
		);
	}

	return clipboard
		.writeText( text )
		.catch( () => copyThroughSelection( text, trigger ) );
};

/**
 * A Copy button's state: `copied` stays true for a few seconds after a copy succeeds.
 *
 * @param {string|function(): (string|Promise<string>)} text      what the button puts
 *                                                                on the clipboard, or a function that answers it, or fetches it on
 *                                                                the click (a secret the page does not hold until asked)
 * @param {function(Error): void}                       [onError] told why a copy failed
 */
export const useCopyText = ( text, onError ) => {
	const [ copied, setCopied ] = useState( false );
	const timer = useRef( null );

	useEffect( () => () => window.clearTimeout( timer.current ), [] );

	const handleCopy = ( event ) => {
		if ( ! text ) {
			return;
		}

		const trigger = event?.currentTarget ?? null;
		// A plain string is copied inside the click itself, where the fallback copy
		// still counts as user-initiated; a function's text is still being fetched.
		const copying =
			typeof text === 'function'
				? copyPendingText( text, trigger )
				: copyText( text, trigger );

		copying.then(
			() => {
				setCopied( true );
				window.clearTimeout( timer.current );
				timer.current = window.setTimeout(
					() => setCopied( false ),
					COPIED_MS
				);
			},
			( error ) => {
				// Refused both ways, or the text could not be fetched: no false
				// confirmation, and the caller decides what to tell.
				onError?.( error );
			}
		);
	};

	return { copied, handleCopy };
};
