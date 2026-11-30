import { useMemo } from '@wordpress/element';
import { useFirewallEventsQuery } from '../../../hooks/useDashboardApi';
import { FIREWALL_EVENTS_READ, firewallEventRows } from '../firewallEventRows';

/**
 * Business hook for the Firewall Events card: the latest blocks and challenges
 * of the selected period, and where "View all firewall events" leads.
 * @param {Object} root0
 * @param {string} root0.period selected dashboard period, e.g. '24h'
 */
export const useFirewallEvents = ( { period } ) => {
	const { data, isLoading, isError } = useFirewallEventsQuery( {
		period,
		limit: FIREWALL_EVENTS_READ,
	} );
	const rows = useMemo( () => firewallEventRows( data?.data ), [ data ] );
	const wafUrl = window.durabl?.adminUrls?.waf;

	return {
		rows,
		isLoading,
		unavailable: isError,
		// The server-built WAF page URL, opened on its Events tab.
		eventsUrl: wafUrl ? `${ wafUrl }&subpage=events` : undefined,
	};
};
