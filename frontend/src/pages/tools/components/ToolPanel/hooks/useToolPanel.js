import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { FOCUSABLE } from '../../../../../hooks/useMenuKeyboard';
import { clampPosition, initialPosition } from '../panelPosition';

const viewport = () => ( {
	width: window.innerWidth,
	height: window.innerHeight,
} );

/**
 * Whether an Escape is the panel's to act on: not one already handled, and not
 * one pressed inside a dialog the panel holds (Maintenance Mode's "Lock the
 * website?" question, its preview), which closes that dialog alone.
 *
 * @param {KeyboardEvent} event the keydown, bubbled to the panel
 * @param {Element}       panel the panel's own `role="dialog"` element
 * @return {boolean} whether the panel should close
 */
export const closesPanel = ( event, panel ) =>
	'Escape' === event.key &&
	! event.defaultPrevented &&
	panel === event.target.closest?.( '[role="dialog"]' );

// What in the panel Tab stops on, in order: a dialog it holds counts too, as
// the browser walks it.
const tabbables = ( panel ) =>
	[ ...panel.querySelectorAll( FOCUSABLE ) ].filter(
		( item ) =>
			! item.disabled &&
			item.tabIndex >= 0 &&
			! item.closest( '[hidden], [inert]' )
	);

/**
 * Business hook for a floating tool panel: where it sits, dragging it by its
 * header, taking the focus when it opens, and closing it on Escape while the
 * focus is inside it — never on an Escape meant for the page behind, which
 * stays usable, or for a dialog inside it.
 *
 * The panel sits last in the page but floats by the header button that opens
 * it (the one whose `aria-controls` names it), so the keyboard walks it there:
 * Tab from that button goes into the panel, Tab from its last control goes on
 * to what follows the button, Shift+Tab from what follows the button comes
 * back into the panel's end, Shift+Tab from its start goes back to the button,
 * and closing it from inside gives the focus back to the button. Left alone in
 * the page's order, Tab ran from the panel into the footer and Shift+Tab into
 * the bottom of the tab behind it.
 *
 * @param {Object}   props
 * @param {string}   props.id      the panel's element id
 * @param {number}   props.order   how many panels were open before this one
 * @param {Function} props.onClose closes the panel
 */
export const useToolPanel = ( { id, order, onClose } ) => {
	const ref = useRef( null );
	const opener = () =>
		ref.current
			?.getRootNode()
			?.querySelector?.( `[aria-controls="${ id }"]` ) ?? null;
	const drag = useRef( null );
	const [ position, setPosition ] = useState( null );

	// Placed before the first paint, once its width is known.
	useLayoutEffect( () => {
		const width = ref.current?.offsetWidth ?? 532;
		setPosition( initialPosition( order, width, viewport() ) );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// Opening a panel moves the focus into it, once it is placed: until then
	// it is hidden and cannot take the focus. It is last in the page, so a
	// keyboard user would otherwise have to tab past everything to reach it.
	const placed = null !== position;
	useEffect( () => {
		if ( placed ) {
			ref.current?.focus( { preventScroll: true } );
		}
	}, [ placed ] );

	// A smaller window keeps the panel reachable.
	useLayoutEffect( () => {
		const keep = () =>
			setPosition( ( current ) =>
				current
					? clampPosition(
							current,
							{ width: ref.current?.offsetWidth ?? 532 },
							viewport()
					  )
					: current
			);
		window.addEventListener( 'resize', keep );
		return () => window.removeEventListener( 'resize', keep );
	}, [] );

	// Tab from the opening button goes into the panel rather than on along
	// the header, and Shift+Tab coming back to the button from what follows
	// it goes into the panel's end first. Heard on the root: the button and
	// what follows it are not the panel's.
	useEffect( () => {
		const root = ref.current?.getRootNode();
		if ( ! root ) {
			return undefined;
		}
		// A Shift+Tab the panel's own start did not take, whose focus move
		// `backIntoPanel` then sees.
		let shiftTab = false;
		const intoPanel = ( event ) => {
			const panel = ref.current;
			const button = opener();
			shiftTab =
				'Tab' === event.key &&
				event.shiftKey &&
				! event.defaultPrevented;
			if (
				'Tab' !== event.key ||
				event.shiftKey ||
				event.defaultPrevented ||
				! panel ||
				! button ||
				// Pressed on the button itself: the panel's own end hands the
				// focus to the button during this same key, which must then
				// move on from it rather than back in.
				event.target !== button
			) {
				return;
			}
			event.preventDefault();
			( tabbables( panel )[ 0 ] ?? panel ).focus();
		};
		const backIntoPanel = ( event ) => {
			const backwards = shiftTab;
			shiftTab = false;
			const panel = ref.current;
			if (
				! backwards ||
				! panel ||
				event.target !== opener() ||
				( event.relatedTarget && panel.contains( event.relatedTarget ) )
			) {
				return;
			}
			const items = tabbables( panel );
			( items[ items.length - 1 ] ?? panel ).focus();
		};
		root.addEventListener( 'keydown', intoPanel );
		root.addEventListener( 'focusin', backIntoPanel );
		return () => {
			root.removeEventListener( 'keydown', intoPanel );
			root.removeEventListener( 'focusin', backIntoPanel );
		};
		// `opener` reads the panel's ref and its `id`.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ id ] );

	// Closing from inside gives the focus back to the button that opened it:
	// the panel unmounts, and the focus would fall to the page.
	const close = () => {
		const panel = ref.current;
		const active = panel?.getRootNode()?.activeElement;
		const inside = Boolean( active && panel?.contains( active ) );
		const button = opener();
		onClose();
		if ( inside ) {
			button?.focus();
		}
	};

	const move = ( event ) => {
		if ( ! drag.current ) {
			return;
		}
		setPosition(
			clampPosition(
				{
					left: event.clientX - drag.current.x,
					top: event.clientY - drag.current.y,
				},
				{ width: ref.current?.offsetWidth ?? 532 },
				viewport()
			)
		);
	};

	return {
		ref,
		style: position
			? { left: position.left, top: position.top }
			: { visibility: 'hidden' },
		handleProps: {
			onPointerDown: ( event ) => {
				// The close button, and anything else the header may hold, is
				// clicked rather than dragged.
				if ( 0 !== event.button || event.target.closest( 'button' ) ) {
					return;
				}
				drag.current = {
					x: event.clientX - position.left,
					y: event.clientY - position.top,
				};
				event.currentTarget.setPointerCapture?.( event.pointerId );
				event.preventDefault();
			},
			onPointerMove: move,
			onPointerUp: () => {
				drag.current = null;
			},
			onPointerCancel: () => {
				drag.current = null;
			},
		},
		close,
		handleKeyDown: ( event ) => {
			const panel = event.currentTarget;
			// Left to bubble when it is not the panel's, so a dialog inside it
			// still hears it.
			if ( closesPanel( event, panel ) ) {
				event.stopPropagation();
				close();
				return;
			}
			// A dialog the panel holds keeps its own Tab.
			if (
				'Tab' !== event.key ||
				event.defaultPrevented ||
				panel !== event.target.closest?.( '[role="dialog"]' )
			) {
				return;
			}
			const button = opener();
			const items = tabbables( panel );
			const atStart =
				event.target === panel || event.target === items[ 0 ];
			const atEnd =
				event.target === items[ items.length - 1 ] ||
				( event.target === panel && ! items.length );
			if ( ! button ) {
				return;
			}
			if ( event.shiftKey && atStart ) {
				event.preventDefault();
				button.focus();
			} else if ( ! event.shiftKey && atEnd ) {
				// Back on the button first, so the browser moves on from it.
				button.focus();
			}
		},
	};
};
