import { useState } from '@wordpress/element';

// How long the copy glyph stays a check mark.
const CONFIRM_MS = 1500;

/**
 * Click-to-copy for one config snippet. Confirms only a write the browser
 * accepted: a rejected one (no permission, insecure context) leaves the button
 * as it was rather than claiming the text is on the clipboard.
 *
 * @param {string} text what the button copies
 */
export const useCopySnippet = ( text ) => {
	const [ copied, setCopied ] = useState( false );

	const copy = () => {
		const clipboard = window.navigator?.clipboard;
		if ( ! text || ! clipboard?.writeText ) {
			return;
		}
		clipboard.writeText( text ).then(
			() => {
				setCopied( true );
				window.setTimeout( () => setCopied( false ), CONFIRM_MS );
			},
			() => {}
		);
	};

	return { copied, copy };
};
