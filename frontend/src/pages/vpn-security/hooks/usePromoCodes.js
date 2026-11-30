import { offerView } from '../promoCodeAccess';
import { useVpnPromoCodesQuery } from './useVpnPromoCodesApi';

/**
 * The promo code read the coupon offer and the closing banner share. The read
 * is always sent: the backend answers whether the site's key can be used for
 * the codes yet, and `view` is that answer as the offer draws it (`offerView`).
 *
 * @return {{view: string, codes: Array<Object>, total: ?number, available: ?number, isLoading: boolean}} `total`/`available`
 *                                                                                                        are null until the
 *                                                                                                        panel has answered
 */
export const usePromoCodes = () => {
	const query = useVpnPromoCodesQuery();
	const codes = query.data?.codes ?? [];

	return {
		view: offerView( { error: query.error, data: query.data } ),
		codes,
		total: query.data?.total ?? null,
		available: query.data?.available ?? null,
		isLoading: query.isLoading,
	};
};
