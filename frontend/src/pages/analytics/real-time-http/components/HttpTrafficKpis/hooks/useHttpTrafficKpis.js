import { useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatNumberShort, formatBytes } from 'lib/utils';
import { cardFigures } from 'lib/kpiDelta';
import { trendBetween } from 'lib/trend';
import {
	UserRoundPlusIcon,
	GaugeIcon,
	PageViewsIcon,
	ChartNoAxesColumnIncreasingIcon,
	CodeXmlIcon,
} from 'assets/icons';
import { TRAFFIC_METRICS, OVER_TIME_SOURCES } from '../../../../constants';
import {
	useTrafficOverTimeApi,
	useUniqueUsersApi,
} from '../../../hooks/useRealTimeHttpApi';
import { usersEntry } from './usersEntry';

// Per-card UI config keyed by the backend metric (see METRIC_CONFIG /
// TRAFFIC_METRICS in analytics/constants.js). The icon is a design
// choice; `format` matches the backend value mapping (bytes vs count).
// Users keeps the requests key — it is what selecting the card charts below —
// but its figures are distinct visitors (`uniqueUsers`), not requests.
const CARDS = [
	{
		key: TRAFFIC_METRICS.REQUESTS,
		uniqueUsers: true,
		label: __( 'Users' ),
		Icon: UserRoundPlusIcon,
		format: formatNumberShort,
		placeholderVariant: 'rise',
	},
	{
		key: TRAFFIC_METRICS.DATA_TRANSFER,
		label: __( 'Bandwidth' ),
		Icon: GaugeIcon,
		format: formatBytes,
		placeholderVariant: 'hump',
	},
	{
		key: TRAFFIC_METRICS.PAGE_VIEWS,
		label: __( 'Page views' ),
		Icon: PageViewsIcon,
		format: formatNumberShort,
		placeholderVariant: 'ripple',
	},
	{
		key: TRAFFIC_METRICS.VISITS,
		label: __( 'Visits' ),
		Icon: ChartNoAxesColumnIncreasingIcon,
		format: formatNumberShort,
		placeholderVariant: 'valley',
	},
	{
		key: TRAFFIC_METRICS.API_REQUESTS,
		label: __( 'API requests' ),
		Icon: CodeXmlIcon,
		format: formatNumberShort,
		placeholderVariant: 'spike',
	},
];

const EMPTY = { total: 0, prev_total: 0, data: [] };

export const useHttpTrafficKpis = ( { period, isInitialized = true } ) => {
	// total_data carries every metric regardless of the requested metric, so a
	// single ALL/requests query feeds the additive cards.
	const { data, unavailable } = useTrafficOverTimeApi( {
		period,
		metric: TRAFFIC_METRICS.REQUESTS,
		source: OVER_TIME_SOURCES.ALL,
		isInitialized,
	} );
	const users = useUniqueUsersApi( { period, isInitialized } );

	return useMemo( () => {
		const totalData = data?.total_data ?? {};

		const cards = CARDS.map(
			( {
				key,
				uniqueUsers,
				label,
				Icon,
				format,
				placeholderVariant,
			} ) => {
				const entry = uniqueUsers
					? usersEntry( users.total, users.series )
					: totalData?.[ key ]?.total ?? EMPTY;
				const series = ( entry.data ?? [] ).map( ( point ) => ( {
					period: point.period,
					value: Number( point.value ?? 0 ),
				} ) );

				// A card speaks for its own read: Users for the distinct-visitor
				// total, the rest for the over-time totals they share.
				const readFailed = uniqueUsers
					? users.unavailable && null === users.total
					: unavailable && null === data;
				const { value } = cardFigures( {
					entry,
					format,
					showDelta: false,
					unavailable: readFailed,
				} );

				return {
					key,
					label,
					Icon,
					value,
					series,
					period,
					// The sparkline's tooltip in the card's unit: bytes for
					// Bandwidth.
					seriesFormat: format,
					// The change against the previous window, at the end of the
					// label row; none for a failed read. The Dashboard's tiles
					// read it the same way.
					trend: readFailed
						? null
						: trendBetween( entry.total, entry.prev_total ),
					placeholderVariant,
				};
			}
		);

		return { cards };
	}, [
		data,
		unavailable,
		users.total,
		users.series,
		users.unavailable,
		period,
	] );
};
