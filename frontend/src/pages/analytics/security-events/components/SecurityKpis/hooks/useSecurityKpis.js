import { useTopThreatsApi } from '../../../hooks/useSecurityEventsApi';
import { buildSecurityKpis } from './securityKpis';

/**
 * Security Events KPI row view-model: the shared threats-top read, shaped into the
 * four KPI cards by `buildSecurityKpis`.
 * @param {Object}  root0
 * @param {string}  root0.period
 * @param {boolean} root0.isInitialized
 */
export const useSecurityKpis = ( { period, isInitialized } ) => {
	const { data: res } = useTopThreatsApi( { period, isInitialized } );

	return buildSecurityKpis( res );
};
