import { useEffect } from '@wordpress/element';

/**
 * Freeze the page behind an open overlay — only the overlay itself scrolls.
 *
 * The lock is the root's `overflow: hidden` alone, which stops the viewport
 * scrolling and keeps its offset. `body` is left alone: wp-admin gives `html`
 * and `body` `height: 100%`, so a `body` with `overflow: hidden` becomes a
 * box one screen high clipping the page, the document shrinks to the
 * viewport, and the browser clamps the scroll to the top — every drawer
 * opened down a page threw the page back to its start.
 *
 * The document's scrollbar (if any) disappears along with `overflow: hidden`,
 * widening the visible viewport by its track width and shifting the page, so
 * the lock compensates with matching padding on `body`. Both properties are
 * restored to whatever they were on release.
 *
 * `components/Dialog` deliberately does NOT use this: it pins `body` with
 * `position: fixed` instead — see the comment in `Dialog.jsx` before moving
 * either one onto the other.
 *
 * @param {boolean} active whether the lock is engaged.
 */
export const useBodyScrollLock = ( active ) => {
	useEffect( () => {
		if ( ! active ) {
			return;
		}

		const html = document.documentElement;
		const { body } = document;
		const prevHtml = html.style.overflow;
		const prevBodyPaddingRight = body.style.paddingRight;
		const scrollbarWidth = window.innerWidth - html.clientWidth;

		html.style.overflow = 'hidden';
		if ( scrollbarWidth > 0 ) {
			body.style.paddingRight = `${ scrollbarWidth }px`;
		}

		return () => {
			html.style.overflow = prevHtml;
			body.style.paddingRight = prevBodyPaddingRight;
		};
	}, [ active ] );
};
