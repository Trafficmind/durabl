import { useState } from '@wordpress/element';

/**
 * Whether a WAF rule editor's draft would change the rule it opened: the body
 * Save would send now, compared with the one it would have sent on the first
 * render. Shared by useEditCustomRule and useEditRateLimitRule, whose Save
 * waits for a change.
 *
 * The baseline is that first body rather than the rule as stored, because the
 * condition builder writes an expression back in its own form (every group in
 * parentheses, its own spacing): a rule written elsewhere rebuilds to another
 * text with nothing edited, and Save would be offered as the drawer opens.
 *
 * @param {Object} body what Save sends, with any list whose order means nothing sorted
 * @return {boolean} the draft differs from the rule as opened
 */
export const useDraftChanged = ( body ) => {
	const key = JSON.stringify( body );
	const [ opened ] = useState( key );
	return key !== opened;
};
