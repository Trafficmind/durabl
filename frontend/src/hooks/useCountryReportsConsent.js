import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import {
	countryDashboardEmptyCopy,
	countryReportsEmptyCopy,
	countryReportsNeedConsent,
} from 'lib/countryDetection';
import { canManageNetwork } from 'lib/networkScope';

/**
 * The empty-state copy a country report shows in place of its own while the
 * "Country detection" consent is off and the report reads the local aggregates —
 * the report is then empty because no visitor country is resolved, not for lack
 * of traffic. Null otherwise, so the card keeps its own copy.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.dashboard] the Dashboard's Top countries card, which has
 *                                      its own shorter description.
 * @return {?{title: string, description: string}} Consent copy, or null.
 */
export const useCountryReportsConsent = ( { dashboard = false } = {} ) => {
	const { data } = useInstallationStatusQuery();

	if ( ! countryReportsNeedConsent( data ) ) {
		return null;
	}

	return dashboard
		? countryDashboardEmptyCopy( canManageNetwork() )
		: countryReportsEmptyCopy( canManageNetwork() );
};
