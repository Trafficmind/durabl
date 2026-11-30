import { useEffect } from '@wordpress/element';

const FOCUSABLE_SELECTOR =
	'a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])';

// The open surfaces, the last opened last. Only that one keeps Tab inside it
// and closes on Escape: a dialog opened over a drawer would otherwise have the
// drawer, heard first, pull the focus back out of it, and one Escape closed
// both.
const openSurfaces = [];

/**
 * Whether a surface is the one on top: open, and nothing opened over it since.
 *
 * @param {Element|null} surface the surface's element, as `containerRef` holds it
 * @return {boolean} whether it is the last open surface
 */
export const isTopSurface = ( surface ) =>
	!! surface && openSurfaces[ openSurfaces.length - 1 ] === surface;

/**
 * Focus handling of a modal surface (`Dialog`, `Drawer`) while it is open.
 *
 * - On opening, the focus goes to the surface itself (it needs
 *   `tabIndex={ -1 }`), not to its first action — a stray Enter on a
 *   destructive confirm must not fire it — or to the field its content marks
 *   with `data-dialog-autofocus`. A child's own `autoFocus` loses to this.
 * - Tab and Shift+Tab cycle through the surface's own controls; without this,
 *   tabbing past the last one continues into the page behind it. With one
 *   surface open over another, the one on top does.
 * - On closing, the focus goes back to whatever had it before the opening, so
 *   keyboard and screen-reader users carry on from the control that opened it.
 *
 * Read off the surface's own root node: on a shadow-DOM page
 * `document.activeElement` is the shadow host, not the focused element, and a
 * key event is heard on the shadow root before it crosses to the document.
 *
 * @param {Object}  root0
 * @param {boolean} root0.open         whether the surface is open
 * @param {Object}  root0.containerRef ref to the surface's element (the dialog card,
 *                                     the drawer panel)
 */
export const useModalFocus = ( { open, containerRef } ) => {
	useEffect( () => {
		if ( ! open ) {
			return;
		}

		const container = containerRef.current;
		const previouslyFocused = container?.getRootNode()?.activeElement;
		(
			container?.querySelector( '[data-dialog-autofocus]' ) ?? container
		)?.focus();

		return () => previouslyFocused?.focus?.();
	}, [ open, containerRef ] );

	useEffect( () => {
		if ( ! open ) {
			return;
		}

		const surface = containerRef.current;
		openSurfaces.push( surface );

		const handleKeyDown = ( e ) => {
			const container = containerRef.current;
			if ( e.key !== 'Tab' || ! container || ! isTopSurface( surface ) ) {
				return;
			}
			const focusable = Array.from(
				container.querySelectorAll( FOCUSABLE_SELECTOR )
			);
			if ( ! focusable.length ) {
				return;
			}
			const first = focusable[ 0 ];
			const last = focusable[ focusable.length - 1 ];
			const active = container.getRootNode().activeElement;

			// From the surface itself (focused on opening) Shift+Tab would
			// leave it backwards: both directions start at its own ends. A
			// focus elsewhere is left alone — it may be in a dialog opened over
			// this surface, which keeps its own Tab inside.
			if ( active === container ) {
				e.preventDefault();
				( e.shiftKey ? last : first ).focus();
			} else if ( e.shiftKey && active === first ) {
				e.preventDefault();
				last.focus();
			} else if ( ! e.shiftKey && active === last ) {
				e.preventDefault();
				first.focus();
			}
		};

		const root = surface?.getRootNode() ?? document;
		root.addEventListener( 'keydown', handleKeyDown );

		return () => {
			root.removeEventListener( 'keydown', handleKeyDown );
			const index = openSurfaces.lastIndexOf( surface );
			if ( -1 !== index ) {
				openSurfaces.splice( index, 1 );
			}
		};
	}, [ open, containerRef ] );
};
