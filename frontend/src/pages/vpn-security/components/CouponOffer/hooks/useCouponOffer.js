import { useRevealVpnPromoCodeMutation } from '../../../hooks/useVpnPromoCodesApi';
import { usePromoCodes } from '../../../hooks/usePromoCodes';
import { couponCard, pendingCouponCards } from '../../../promoCodeView';
import { PLAN_COUPONS, couponTerms, couponsLeft } from '../../../content';

/**
 * The offer: one card per code of the installation. Redeem reveals the code,
 * which then takes the place of the hidden field, and Get VPN opens
 * ApexGuard's page for it; every Redeem waits while one is in flight, so a
 * code is never requested twice. Until the site's key can read the codes, the
 * offer names the state the backend gives (`view`): while the key is being
 * registered (`pending`) the plan's coupons stay drawn under that notice with
 * Redeem inactive; a refused key shows the notice alone.
 *
 * The headline names the panel's count once it has been read, so the page
 * never states two different figures, and the plan's nominal one before that.
 */
export const useCouponOffer = () => {
	const { view, codes, total, available, isLoading } = usePromoCodes();
	const reveal = useRevealVpnPromoCodeMutation();

	const planTotal = total ?? PLAN_COUPONS;
	const pending = 'pending' === view;

	return {
		view,
		total: planTotal,
		leftLabel:
			null === available ? null : couponsLeft( available, planTotal ),
		termsLabel: couponTerms( planTotal ),
		showCards: 'cards' === view || pending,
		cards: pending
			? pendingCouponCards( planTotal )
			: codes.map( couponCard ),
		isLoading,
		unavailable: 'unavailable' === view,
		revealingId: reveal.isPending ? reveal.variables : null,
		// A placeholder card has no code to reveal.
		revealBusy: reveal.isPending || pending,
		handleReveal: ( id ) => {
			if ( ! pending ) {
				reveal.mutate( id );
			}
		},
	};
};
