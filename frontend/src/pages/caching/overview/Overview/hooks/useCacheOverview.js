import { useState } from '@wordpress/element';
import { useCachePerformanceQuery } from '../../hooks/useCacheOverviewApi';

/**
 * Overview-level state: the metric the page displays. The Key Metrics tiles
 * act as tabs (Figma: the active tile carries the accent border) switching
 * every block between request counts and transferred bytes.
 *
 * `notProxied`: the zone is bound but the edge serves none of the sites, so it
 * has measured nothing and the tab says so above the cards. Read off the
 * performance query the cards share, so it costs no request of its own.
 *
 * A failed read on this tab is reported by the Caching page's
 * `PageErrorBanner`, and each card says "Data unavailable" from its own query.
 *
 * @param {string} period selected range key
 */
export const useCacheOverview = ( period ) => {
	const [ viewMode, setViewMode ] = useState( 'requests' );
	const performance = useCachePerformanceQuery( { period } );

	return {
		viewMode,
		setViewMode,
		notProxied: true === performance.data?.notProxied,
	};
};
