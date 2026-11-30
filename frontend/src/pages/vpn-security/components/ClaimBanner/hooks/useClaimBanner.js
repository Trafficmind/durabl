import { usePromoCodes } from '../../../hooks/usePromoCodes';
import { COUPONS_ID, PLAN_COUPONS, claimSummary } from '../../../content';

/**
 * Scroll up to the coupon cards, where a coupon is claimed, and move the focus
 * there too: the click cancels the browser's own fragment jump, which is what
 * would have moved it, so without this the next Tab starts from the banner. The
 * page renders inside a shadow root, which a `#` link cannot reach, so the
 * click finds the section through the link's own root.
 *
 * @param {Event} event the link's click
 */
export const scrollToCoupons = ( event ) => {
	event.preventDefault();
	const section = event.currentTarget
		.getRootNode()
		.getElementById?.( COUPONS_ID );
	if ( ! section ) {
		return;
	}
	section.scrollIntoView( { behavior: 'smooth', block: 'start' } );
	if ( ! section.hasAttribute( 'tabindex' ) ) {
		section.tabIndex = -1;
	}
	section.focus( { preventScroll: true } );
};

/**
 * The closing banner's summary — the panel's counts once read, the plan's
 * nominal figure before that — and its call to action, which leads up to the
 * coupon cards rather than off the page.
 */
export const useClaimBanner = () => {
	const { total, available } = usePromoCodes();

	return {
		summary: claimSummary( total ?? PLAN_COUPONS, available ),
		handleClaim: scrollToCoupons,
	};
};
