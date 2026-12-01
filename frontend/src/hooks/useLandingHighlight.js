import { useCallback, useEffect, useRef, useState } from '@wordpress/element';

// How long the landing highlight stays on — `assets/landing.module.css`'s
// animation (2.4s) plus the delay it waits for the smooth scroll to land
// (0.5s), with room for a late start: taken off sooner, the class cut a fading
// line off at full strength.
export const LANDING_HIGHLIGHT_MS = 3600;

/**
 * The short "you landed here" window a section highlights itself with
 * (`assets/landing.module.css`) after a link or a button brought it into view.
 *
 * `highlight()` turns it on, off for one frame first so a second call replays
 * the animation, and it turns itself off after {@link LANDING_HIGHLIGHT_MS}. A
 * pending frame or timer is cancelled on unmount.
 *
 * @return {{landed: boolean, highlight: Function}} whether the highlight shows
 *   now, and the function that starts it
 */
export const useLandingHighlight = () => {
	const [ landed, setLanded ] = useState( false );
	const frame = useRef( null );

	useEffect(
		() => () => {
			if ( null !== frame.current ) {
				window.cancelAnimationFrame( frame.current );
			}
		},
		[]
	);

	useEffect( () => {
		if ( ! landed ) {
			return undefined;
		}
		const timer = setTimeout(
			() => setLanded( false ),
			LANDING_HIGHLIGHT_MS
		);
		return () => clearTimeout( timer );
	}, [ landed ] );

	const highlight = useCallback( () => {
		if ( null !== frame.current ) {
			window.cancelAnimationFrame( frame.current );
		}
		setLanded( false );
		frame.current = window.requestAnimationFrame( () => {
			frame.current = null;
			setLanded( true );
		} );
	}, [] );

	return { landed, highlight };
};
