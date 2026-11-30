import { useEffect, useRef } from '@wordpress/element';
import { useLandingHighlight } from './useLandingHighlight';

// The fixed WP admin bar covers the top of the viewport.
const ADMIN_BAR_PX = 32;

const fullyVisible = ( node ) => {
	const rect = node.getBoundingClientRect();
	return rect.top >= ADMIN_BAR_PX && rect.bottom <= window.innerHeight;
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
	const { landed, highlight } = useLandingHighlight();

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
		if ( ! fullyVisible( node ) ) {
			node.scrollIntoView( {
				behavior: 'smooth',
				block: 'start',
			} );
		}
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
	}, [ id, ready, focus, highlight ] );

	return { ref, landed };
};
