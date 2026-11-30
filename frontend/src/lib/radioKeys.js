import { clickOnEnter } from './clickOnEnter';

// The arrows and the way each moves through the group.
const STEPS = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 };

/**
 * The keyboard of a radio that is a Tab stop of its own: the radio cards, the
 * plan rows of Settings → General, the scan modes. A browser keeps one Tab stop
 * per radio group, the chosen option, and chooses another as soon as the arrows
 * reach it, which left the other options out of reach by Tab; so each such
 * radio carries a `name` of its own, its `role="radiogroup"` names the set, and
 * this handler is the radio's `onKeyDown`: the arrows move to the group's next
 * or previous radio without choosing (disabled ones skipped, stopping at the
 * ends), and Enter chooses as Space does (`clickOnEnter`), as on the app's
 * other tiles and lists.
 *
 * @param {KeyboardEvent} event The key on the radio.
 */
export const radioKeyDown = ( event ) => {
	clickOnEnter( event );
	const step = STEPS[ event.key ];
	const group = step && event.currentTarget.closest( '[role="radiogroup"]' );
	if ( ! group ) {
		return;
	}
	event.preventDefault();
	const radios = [
		...group.querySelectorAll( 'input[type="radio"]' ),
	].filter( ( radio ) => ! radio.disabled );
	radios[ radios.indexOf( event.currentTarget ) + step ]?.focus();
};
