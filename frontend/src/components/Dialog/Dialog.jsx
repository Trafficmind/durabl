import { useLayoutEffect, useRef, useState } from '@wordpress/element';
import classNames from 'classnames';
import { useEscapeToClose } from '../../hooks/useEscapeToClose';
import { useModalFocus } from '../../hooks/useModalFocus';
import { isAccountSurface } from '../../lib/accountSurface';
import styles from './Dialog.module.css';

/**
 * Shared, shadow-DOM-safe modal shell — the only modal in the app (the legacy
 * Bootstrap-flavoured `components/Modal` was retired once its last consumer
 * went).
 *
 * It renders the design-system dialog: a dimmed (`bg-inverse` at 30%) backdrop
 * and a white 16px-radius card with 24px padding. The card lays out its
 * children in a top-to-bottom flex column (24px gap) so callers just drop in
 * the header / fields / footer sections. It renders inline (no portal) and
 * binds `keydown` on its own root node, so it works inside a shadow root.
 *
 * The backdrop is pinned (fixed) to the viewport below the admin bar, so a card
 * taller than the viewport scrolls to its top edge instead of under the bar. In
 * wp-admin it starts at the left menu's right edge, dimming the plugin screen
 * without covering the nav; on a front-end page (`isAccountSurface()`) it spans
 * the full width, since the theme's page around the sections is not the
 * plugin's. Both offsets are measured before paint and re-measured on resize.
 *
 * @param {Object}        props
 * @param {boolean}       props.open                whether the dialog is visible
 * @param {Function}      props.onClose             called on Esc or backdrop click
 * @param {Node}          props.children            dialog content
 * @param {number|string} [props.width]             dialog width — px number or any CSS width
 *                                                  value (default scales 318–460px with the
 *                                                  viewport so the modal isn't tiny on wide
 *                                                  monitors, while matching Figma at normal
 *                                                  screen widths)
 * @param {number|string} [props.maxWidth]          ceiling for the card — px number or any CSS
 *                                                  width value. Defaults to the viewport minus
 *                                                  the backdrop's padding, which is also the
 *                                                  hard floor: a larger value never overflows,
 *                                                  because `width` is bounded by the backdrop.
 * @param {string}        [props.className]         applied to the dialog card
 * @param {string}        [props.backdropClassName] applied to the dialog backdrop
 * @param {string}        [props.label]             aria-label for the dialog
 */
/**
 * Where a wp-admin backdrop starts: the left menu's right edge, else the
 * plugin screen's own.
 *
 * @param {Element|null} backdrop the backdrop node
 * @return {number} the left offset in px
 */
const adminEdge = ( backdrop ) => {
	const menu = document.getElementById( 'adminmenuwrap' );
	const host = backdrop?.getRootNode()?.host;

	return (
		menu?.getBoundingClientRect().right ??
		host?.getBoundingClientRect().left ??
		0
	);
};

export const Dialog = ( {
	open,
	onClose,
	children,
	width = 'clamp(318px, 22vw, 460px)',
	maxWidth,
	className = '',
	backdropClassName = '',
	label,
} ) => {
	const backdropRef = useRef( null );
	const dialogRef = useRef( null );
	const [ box, setBox ] = useState( { left: 0, top: 0 } );

	// Focus into the dialog (the card, or the field marked for it), Tab kept
	// inside it, and back to whatever opened it on close (`useModalFocus`).
	useModalFocus( { open, containerRef: dialogRef } );
	// Escape closes it — only while nothing is open over it, so a dialog
	// raised over a drawer closes alone.
	useEscapeToClose( { open, onClose, ref: dialogRef } );

	// Freeze the page while the dialog is open — only its own content scrolls.
	// `overflow: hidden` resets the scroll offset to 0 as a side effect, and
	// confirmed (via a temporary `scroll`-listener probe) that reset fires
	// asynchronously — the browser already paints a frame at `scrollY: 0`
	// before any JS-side restore (synchronous or via a `scroll` listener/
	// `requestAnimationFrame`) can run, so every restore-after-the-fact
	// approach shows a visible flash. `position: fixed` sidesteps the whole
	// race instead of chasing it: `body` is pinned to the exact box it
	// already occupies (measured via `getBoundingClientRect()` below) before
	// the reset can move anything, so the reset has no visual effect.
	//
	// Height is set to an explicit `${innerHeight - rect.top}px` rather than
	// left to `bottom: 0` + auto — wp-admin already gives `body` its own
	// `height` (e.g. `100%`), and a fixed-position box with a non-auto height
	// uses it as-is instead of deriving one from `top`/`bottom`, so `bottom: 0`
	// was silently ignored and the box stayed one viewport tall — short of the
	// visible area by `rect.top`, cutting off that much content at the bottom
	// (or showing whatever's behind it, depending on what's there). An
	// explicit inline pixel height overrides that external rule outright.
	useLayoutEffect( () => {
		if ( ! open ) {
			return;
		}

		const scrollY = window.scrollY;
		const html = document.documentElement;
		const { body } = document;
		const prevHtmlOverflow = html.style.overflow;
		const prevBodyOverflow = body.style.overflow;
		const prevBodyPosition = body.style.position;
		const prevBodyTop = body.style.top;
		const prevBodyLeft = body.style.left;
		const prevBodyWidth = body.style.width;
		const prevBodyHeight = body.style.height;
		const prevBodyBoxSizing = body.style.boxSizing;
		// wp-admin's sticky menu is `position: fixed` with no `top`, so it sits
		// where normal flow puts it: inside `body`, which is about to be pinned
		// at `-scrollY`. Left alone it rides up with the body and leaves the
		// screen on any page that was scrolled. Pin it where it is now.
		const menu = document.getElementById( 'adminmenuwrap' );
		const pinMenu =
			menu && 'fixed' === window.getComputedStyle( menu ).position;
		const prevMenuTop = menu?.style.top;
		const menuTop = pinMenu ? menu.getBoundingClientRect().top : 0;

		// Capture body's actual on-screen box before freezing it — this
		// already encodes any layout offset from the viewport's own edges
		// (e.g. wp-admin reserves 32px at the top for its fixed admin bar via
		// a margin on `html`, so `body` doesn't start at y:0 to begin with)
		// combined with however far the page is currently scrolled.
		// Reproducing this exact box under `position: fixed` is what keeps
		// the page from visibly jumping. Using `top: -scrollY` alone (as this
		// used to) ignores wp-admin's own top offset and snaps `body` flush
		// to the viewport's edges — a jump of exactly that offset (32px
		// here) every time a dialog opened, and back again on close.
		const rect = body.getBoundingClientRect();

		html.style.overflow = 'hidden';
		body.style.overflow = 'hidden';
		body.style.position = 'fixed';
		body.style.top = `${ rect.top }px`;
		body.style.left = `${ rect.left }px`;
		// The measured box is the border box, padding included, so it is set as
		// one: on a `body` with side padding — an open drawer's scrollbar
		// compensation (`useBodyScrollLock`), a theme's own — the width would
		// otherwise count that padding twice and the page behind the dialog
		// would widen by it.
		body.style.boxSizing = 'border-box';
		body.style.width = `${ rect.width }px`;
		body.style.height = `${ window.innerHeight - rect.top }px`;
		if ( pinMenu ) {
			menu.style.top = `${ menuTop }px`;
		}

		return () => {
			if ( pinMenu ) {
				menu.style.top = prevMenuTop;
			}
			html.style.overflow = prevHtmlOverflow;
			body.style.overflow = prevBodyOverflow;
			body.style.position = prevBodyPosition;
			body.style.top = prevBodyTop;
			body.style.left = prevBodyLeft;
			body.style.width = prevBodyWidth;
			body.style.height = prevBodyHeight;
			body.style.boxSizing = prevBodyBoxSizing;
			// `body` is back in normal flow (no longer offset by `top`), so
			// the document's own scrollTop must be reinstated to match.
			window.scrollTo( 0, scrollY );
		};
	}, [ open ] );

	// The backdrop's box, see the component doc. Measured before paint to avoid
	// a flash, and re-measured on resize (both bars are responsive).
	useLayoutEffect( () => {
		if ( ! open ) {
			return;
		}

		const measure = () => {
			const edge = isAccountSurface()
				? 0
				: adminEdge( backdropRef.current );
			const bar = document.getElementById( 'wpadminbar' );
			const top = Math.max( 0, bar?.getBoundingClientRect().bottom ?? 0 );
			setBox( { left: edge, top } );
		};

		measure();
		window.addEventListener( 'resize', measure );

		return () => window.removeEventListener( 'resize', measure );
	}, [ open ] );

	if ( ! open ) {
		return null;
	}

	const backdropStyle = { top: box.top, right: 0, bottom: 0, left: box.left };

	return (
		<div
			ref={ backdropRef }
			className={ classNames( styles.backdrop, backdropClassName ) }
			style={ backdropStyle }
			onClick={ ( e ) => {
				if ( e.target === backdropRef.current ) {
					onClose();
				}
			} }
		>
			<div
				ref={ dialogRef }
				className={ classNames( styles.dialog, className ) }
				style={ {
					'--tm-dialog-width':
						typeof width === 'number' ? `${ width }px` : width,
					...( maxWidth === undefined
						? {}
						: {
								'--tm-dialog-max-width':
									typeof maxWidth === 'number'
										? `${ maxWidth }px`
										: maxWidth,
						  } ),
				} }
				role="dialog"
				aria-modal="true"
				aria-label={ label }
				tabIndex={ -1 }
			>
				{ children }
			</div>
		</div>
	);
};
