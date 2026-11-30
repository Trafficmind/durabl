import { flushSync, useCallback, useRef } from '@wordpress/element';

// Set on the wrapper of a row's History button, naming the row's URL, so the
// drawer hands the focus back to the button that opened it.
export const HISTORY_ANCHOR = 'data-run-history';

const historyButton = ( root, url ) =>
	Array.from( root?.querySelectorAll?.( `[${ HISTORY_ANCHOR }]` ) ?? [] )
		.find( ( node ) => node.getAttribute( HISTORY_ANCHOR ) === url )
		?.querySelector( 'button' );

/**
 * The run history drawer's focus. `Drawer` focuses its panel as it opens, and
 * each view focuses its heading as it mounts (`heading`, one function for
 * every render, so React calls it on mount alone). That counts when the view
 * switches inside an open drawer: the control that switched it (Compare runs,
 * the arrow) is gone with the old view, and the focus would fall out of the
 * page, Esc no longer closing it. On the drawer's opening, `Drawer`'s effect
 * runs after the heading's ref and moves the focus on to the panel. Closing
 * the drawer (`close`: the ✕, Esc, the backdrop) hands the focus back to the
 * History button of the drawer's URL itself, looked up then: `Drawer` would
 * give it back to what held it when its effect ran, the heading by then, and
 * a trip to a run's details remounts the table; a row no longer on the page
 * takes nothing. Opening a run's details unmounts the drawer without it.
 *
 * @param {string}   url     the drawer's URL
 * @param {Function} onClose closes the drawer
 * @return {{heading: Function, close: Function}} the views' heading ref, and
 *                                                the drawer's close
 */
export const useRunHistoryDrawer = ( url, onClose ) => {
	const node = useRef( null );
	const heading = useCallback( ( element ) => {
		node.current = element;
		element?.focus( { preventScroll: true } );
	}, [] );

	return {
		heading,
		close: () => {
			const button = historyButton( node.current?.getRootNode(), url );
			// The drawer and its scroll lock gone first: the locked page does
			// not scroll, so a button out of view (the page moved under a
			// run's details) is brought into it rather than focused out of
			// sight.
			flushSync( onClose );
			button?.focus();
		},
	};
};
