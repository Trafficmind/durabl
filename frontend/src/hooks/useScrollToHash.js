import { useEffect, useRef, useState } from '@wordpress/element';
import { useLandingHighlight } from './useLandingHighlight';

// The fixed WP admin bar covers the top of the viewport.
const ADMIN_BAR_PX = 32;

// How long a landed section is kept in place while the page settles.
export const SETTLE_MS = 5000;

// What tells the page the operator has taken over the scrolling.
const TAKE_OVER_EVENTS = [ 'wheel', 'touchstart', 'keydown', 'pointerdown' ];

const fullyVisible = ( node ) => {
	const rect = node.getBoundingClientRect();
	return rect.top >= ADMIN_BAR_PX && rect.bottom <= window.innerHeight;
};

/**
 * Keeps a landed section in place while the page around it settles: cards
 * above it that are still loading grow once their data arrives and push it
 * down, out of the view the landing scrolled to (TM-3472). Each change of the
 * app root's size scrolls it back — or into view, when it was on screen at the
 * landing and has been pushed off — until the operator scrolls, clicks or
 * types, or {@link SETTLE_MS} has passed.
 *
 * @param {Element} node     the landed section
 * @param {boolean} scrolled whether the landing scrolled to it
 * @return {Function} stops it early
 */
const keepInPlace = ( node, scrolled ) => {
	const view = node.ownerDocument.defaultView;
	if ( ! view?.ResizeObserver ) {
		return () => {};
	}
	const root = node.closest( '.tmRoot' ) ?? node.ownerDocument.body;
	let height = root.getBoundingClientRect().height;
	let pinned = scrolled;
	const observer = new view.ResizeObserver( () => {
		const next = root.getBoundingClientRect().height;
		if ( next === height ) {
			return;
		}
		height = next;
		if ( ! pinned && fullyVisible( node ) ) {
			return;
		}
		pinned = true;
		node.scrollIntoView( { block: 'start' } );
	} );
	let timer = null;
	const stop = () => {
		observer.disconnect();
		view.clearTimeout( timer );
		TAKE_OVER_EVENTS.forEach( ( type ) =>
			view.removeEventListener( type, stop, true )
		);
	};
	observer.observe( root );
	timer = view.setTimeout( stop, SETTLE_MS );
	TAKE_OVER_EVENTS.forEach( ( type ) =>
		view.addEventListener( type, stop, true )
	);
	return stop;
};

/**
 * When the URL's hash names a section, brings it into view once its content
 * has rendered — scrolling only if it is not already fully on screen — and
 * reports a short "you landed here" window the section highlights itself with
 * (`assets/landing.module.css`, `hooks/useLandingHighlight`).
 *
 * The browser's own jump to `#id` happens at page load, before React has drawn
 * anything, so a link like the Dashboard checklist's `…settings#privacy` would
 * land at the top of the page without this. `ready` holds the scroll until the
 * section's data is in, so it lands where the finished layout puts it rather
 * than where a loading skeleton was.
 *
 * The section is reached through the returned ref, not `document`, because
 * half the admin pages render inside a shadow root (`lib/mountShadowApp`),
 * where a document-level id lookup finds nothing.
 *
 * The section is then kept in place while the cards above it finish loading
 * (`keepInPlace`), and a hash set later on the same page (a link to `#id`
 * followed without a reload) lands on it again.
 *
 * With `focus`, the section also takes the focus (`tabIndex=-1` unless it has
 * one), without a second scroll, so a keyboard user starts from it, and the
 * hash is then dropped from the URL (`?…` kept): a remount — a tab reopened in
 * the same page view — must not pull the focus there again.
 *
 * @param {string}  id                    The hash that names the section, without `#`.
 * @param {boolean} ready                 Whether the section has rendered its content.
 * @param {Object}  [options]
 * @param {boolean} [options.focus=false] Move the focus to the section on landing.
 * @return {{ref: Object, landed: boolean}} `ref` for the section's root; `landed`
 *                                          true for a few seconds after the scroll.
 */
export const useScrollToHash = ( id, ready = true, { focus = false } = {} ) => {
	const ref = useRef( null );
	const done = useRef( false );
	const settle = useRef( null );
	// Bumped by a hash change to this section, so the landing runs again.
	const [ visit, setVisit ] = useState( 0 );
	const { landed, highlight } = useLandingHighlight();

	useEffect( () => {
		const onHashChange = () => {
			if ( window.location.hash === `#${ id }` ) {
				done.current = false;
				setVisit( ( n ) => n + 1 );
			}
		};
		window.addEventListener( 'hashchange', onHashChange );
		return () => {
			window.removeEventListener( 'hashchange', onHashChange );
			settle.current?.();
		};
	}, [ id ] );

	useEffect( () => {
		if ( done.current || ! ready || window.location.hash !== `#${ id }` ) {
			return;
		}
		if ( ! ref.current ) {
			return;
		}
		done.current = true;
		const node = ref.current;
		// A card already fully on screen (the Account card at the top of
		// Settings) only needs the highlight — scrolling it to the top would
		// just nudge the page.
		const scrolled = ! fullyVisible( node );
		if ( scrolled ) {
			node.scrollIntoView( {
				behavior: 'smooth',
				block: 'start',
			} );
		}
		settle.current?.();
		settle.current = keepInPlace( node, scrolled );
		if ( focus ) {
			if ( ! node.hasAttribute( 'tabindex' ) ) {
				node.tabIndex = -1;
			}
			node.focus( { preventScroll: true } );
			window.history.replaceState(
				window.history.state,
				'',
				window.location.pathname + window.location.search
			);
		}
		highlight();
	}, [ id, ready, focus, highlight, visit ] );

	return { ref, landed };
};
