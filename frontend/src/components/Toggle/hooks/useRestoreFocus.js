import { useEffect, useRef } from '@wordpress/element';

/**
 * Gives the focus back to a switch that lost it by being disabled.
 *
 * Most callers disable a switch while its save is in flight. A browser moves
 * the focus off a button that becomes disabled (Chrome drops it to <body>)
 * and does not return it when the button is enabled again, so a keyboard user
 * who pressed Space on the switch has to start again from the top of the page.
 * When the switch is enabled again and nothing else has taken the focus in the
 * meantime, the focus goes back to it.
 *
 * The switch is remembered from its own focus until a blur while it is
 * enabled, which is the user moving on. Two blurs keep it remembered: one
 * while it is disabled, which is the browser's (a browser that keeps the focus
 * on a disabled button sends none and needs nothing back), and one into a
 * modal surface (`Dialog`, `Drawer`), which gives the focus back to the switch
 * when it closes — but cannot while the save its confirmation started has
 * disabled the switch (Crawl Control's block of a reserved crawler row).
 *
 * @param {boolean} disabled the switch's `disabled` prop
 * @return {{ ref: Object, onFocus: Function, onBlur: Function }} props for the
 *                                                                 switch's button
 */
export const useRestoreFocus = ( disabled ) => {
	const ref = useRef( null );
	const remembered = useRef( false );

	useEffect( () => {
		const node = ref.current;
		if ( disabled || ! remembered.current || ! node ) {
			return;
		}
		const { activeElement, body } = node.ownerDocument;
		// The focus is lost when it rests on <body> (or nowhere); anything else
		// holding it was chosen by the user while the switch was disabled.
		if ( ! activeElement || activeElement === body ) {
			node.focus( { preventScroll: true } );
		}
		// The shadow root's active element, not the document's: on a shadow
		// page the document only reports the host.
		remembered.current = node.getRootNode().activeElement === node;
	}, [ disabled ] );

	return {
		ref,
		onFocus: () => {
			remembered.current = true;
		},
		onBlur: ( { currentTarget, relatedTarget } ) => {
			remembered.current =
				!! currentTarget.disabled ||
				!! relatedTarget?.closest?.( '[aria-modal="true"]' );
		},
	};
};
