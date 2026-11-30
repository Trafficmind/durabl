import { __ } from 'lib/i18n';
import { formatNumberShort, formatBytes } from 'lib/utils';
import { UserRoundPlusIcon, ActivityIcon, PageViewsIcon } from 'assets/icons';
import { ONLINE_CHART_POINTS } from 'lib/onlineChart';
import { trendBetween } from 'lib/trend';
import {
	useOnlineNowQuery,
	useTrafficStatsQuery,
} from '../../../hooks/useDashboardApi';

const seriesOf = ( entry ) =>
	Array.isArray( entry?.data )
		? entry.data.map( ( point ) => ( {
				period: point?.period,
				value: Number( point?.value ?? 0 ),
		  } ) )
		: [];

// A card's change against the window before it; a missing current total is 0.
const trendOf = ( entry ) =>
	trendBetween( entry?.total ?? 0, entry?.prev_total );

/**
 * Reduce the `{ minute: requests }` online chart to a fixed window of the most
 * recent ONLINE_CHART_POINTS values, left-padded with zeros so the bar count is
 * constant across polls (the backend already sends exactly that many).
 * @param {Object|undefined} chart minute-keyed request counts from getTrafficOnline
 * @return {number[]} exactly ONLINE_CHART_POINTS values, oldest → newest
 */
const onlineBarsOf = ( chart ) => {
	const values =
		chart && typeof chart === 'object'
			? Object.keys( chart )
					.sort()
					.map( ( key ) => Number( chart[ key ] ?? 0 ) )
			: [];
	const recent = values.slice( -ONLINE_CHART_POINTS );
	return [
		...Array( Math.max( 0, ONLINE_CHART_POINTS - recent.length ) ).fill(
			0
		),
		...recent,
	];
};

/**
 * Builds the four KPI card view-models from live traffic data. Values default
 * to 0 and series to empty until real data arrives — no mock placeholders.
 * @param root0
 * @param root0.period selected range key
 */
export const useKpiCards = ( { period } ) => {
	const stats = useTrafficStatsQuery( { period } );
	const online = useOnlineNowQuery();

	// Each metric bucket is nested as total_data[metric].total =
	// { data: [...series], total: <number>, prev_total: <number> }.
	const totalData = stats.data?.total_data ?? {};
	const requests = totalData.requests?.total;
	const dataTransfer = totalData.data_transfer?.total;
	const pageViews = totalData.page_views?.total;

	// page_views is a local-only approximation (no RUM beacon yet), so on a
	// remote/bound site the panel omits it and its series is empty — which made
	// the sparkline vanish while Requests/Bandwidth rendered. Fall back to a
	// zero baseline matching the requests grid so all three cards look the same.
	const requestsSeries = seriesOf( requests );
	const pageViewsSeries = seriesOf( pageViews );
	const pageViewsChart = pageViewsSeries.length
		? pageViewsSeries
		: requestsSeries.map( ( point ) => ( {
				period: point.period,
				value: 0,
		  } ) );

	// Two metrics, as the panel reports them: the headline counts distinct
	// visitors over the last 5 minutes, the bars count requests per minute.
	const bars = onlineBarsOf( online.data?.chart );
	const onlineNow = {
		value: formatNumberShort( online.data?.total ?? 0 ),
		bars: bars.map( ( value ) => ( { name: '', value } ) ),
		hasActivity: bars.some( ( value ) => value > 0 ),
	};

	const cards = [
		{
			key: 'requests',
			label: __( 'Requests' ),
			Icon: UserRoundPlusIcon,
			value: formatNumberShort( requests?.total ?? 0 ),
			series: requestsSeries,
			trend: trendOf( requests ),
			placeholderVariant: 'rise',
		},
		{
			key: 'bandwidth',
			label: __( 'Bandwidth' ),
			Icon: ActivityIcon,
			value: formatBytes( dataTransfer?.total ?? 0 ),
			series: seriesOf( dataTransfer ),
			// The sparkline's tooltip in the card's unit, bytes.
			seriesFormat: formatBytes,
			trend: trendOf( dataTransfer ),
			placeholderVariant: 'hump',
		},
		{
			key: 'pageViews',
			label: __( 'Page views' ),
			Icon: PageViewsIcon,
			value: formatNumberShort( pageViews?.total ?? 0 ),
			series: pageViewsChart,
			trend: trendOf( pageViews ),
			placeholderVariant: 'ripple',
		},
	];

	return {
		onlineNow,
		cards,
	};
};
