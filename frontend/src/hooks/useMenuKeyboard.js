import { useEffect, useRef } from '@wordpress/element';

// What in a popup the arrow keys walk, in document order (a caller's button,
// link or field), and what in a trigger takes the focus back.
export const FOCUSABLE =
	'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])';

// A field where Home and End move the caret rather than the popup's focus (the
// Performance path picker's search box).
const TEXT_FIELD =
	'input:not([type="checkbox"]):not([type="radio"]):not([type="button"]), textarea, [contenteditable="true"]';

/**
 * The keyboard of a popup of actions or settings — `Dropdown`'s menus and the
 * Quick settings panel — worked as `Select` works its list: Enter, Space or ↓
 * on the trigger open it with the focus on its first item and ↑ on its last,
 * while a mouse click leaves the focus on the trigger; the arrows walk the
 * items, disabled ones skipped, stopping at the ends; Home and End reach the
 * ends outside a text field; Tab closes it, so its items are never Tab stops of
 * their own. Escape stays the popup's own (each already handles it).
 *
 * @param {Object}   options
 * @param {boolean}  options.open      Whether the popup is open.
 * @param {Function} options.openPopup Opens it.
 * @param {Function} options.close     Closes it, the focus back on the trigger
 *                                     when it was inside, so the browser moves
 *                                     on from the trigger once it is gone.
 * @param {Object}   options.popupRef  Ref of the popup's element.
 * @param {boolean}  [options.off]     Leaves the keys alone (a disabled
 *                                     trigger, or a popup that is a form).
 * @return {{onKeyDown: Function, onTriggerClick: Function}} `onKeyDown` for the
 *         element holding both the trigger and the popup; `onTriggerClick`
 *         called with the trigger's click before it toggles the popup.
 */
export const useMenuKeyboard = ( {
	open,
	openPopup,
	close,
	popupRef,
	off = false,
} ) => {
	// Which end of the popup takes the focus once a key has opened it.
	const focusOnOpen = useRef( 0 );
	const items = () =>
		[ ...( popupRef.current?.querySelectorAll( FOCUSABLE ) ?? [] ) ].filter(
			( item ) => ! item.disabled
		);

	useEffect( () => {
		if ( ! open || ! focusOnOpen.current ) {
			return;
		}
		const list = items();
		list[ focusOnOpen.current > 0 ? 0 : list.length - 1 ]?.focus();
		focusOnOpen.current = 0;
		// `items` reads the popup's ref; only an opening moves the focus.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ open ] );

	const onKeyDown = ( e ) => {
		if ( off ) {
			return;
		}
		// A key goes to the focused element; React hands it over unretargeted,
		// inside a shadow root as outside one.
		const active = e.target;
		if ( 'ArrowDown' === e.key || 'ArrowUp' === e.key ) {
			// Arrows never scroll the page from the popup.
			e.preventDefault();
			const step = 'ArrowDown' === e.key ? 1 : -1;
			if ( ! open ) {
				focusOnOpen.current = step;
				openPopup();
				return;
			}
			const list = items();
			const at = list.indexOf( active );
			const next =
				-1 === at
					? list[ 1 === step ? 0 : list.length - 1 ]
					: list[
							Math.min(
								Math.max( at + step, 0 ),
								list.length - 1
							)
					  ];
			next?.focus();
			return;
		}
		if ( ! open ) {
			return;
		}
		if (
			( 'Home' === e.key || 'End' === e.key ) &&
			! active?.matches?.( TEXT_FIELD )
		) {
			e.preventDefault();
			const list = items();
			list[ 'Home' === e.key ? 0 : list.length - 1 ]?.focus();
		} else if ( 'Tab' === e.key ) {
			close();
		}
	};

	// A click with no pointer behind it (Enter or Space on the trigger) opens
	// on the first item, as ↓ does.
	const onTriggerClick = ( e ) => {
		focusOnOpen.current = ! off && ! open && 0 === e.detail ? 1 : 0;
	};

	return { onKeyDown, onTriggerClick };
};
