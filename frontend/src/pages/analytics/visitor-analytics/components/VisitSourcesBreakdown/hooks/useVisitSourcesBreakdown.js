import { useState, useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import {
	browserLabel,
	deviceTypeLabel,
	groupClientRows,
	operatingSystemLabel,
} from 'lib/mappings';
import { formatNumberShort, formatMillisecondsFixed } from 'lib/utils';
import {
	usePageStatisticApi,
	useLoadTimePageStatisticApi,
} from '../../../hooks/useVisitorAnalyticsApi';

const METRIC_LOAD = 'page_load_time';
const METRIC_VISITS = 'visits';

// The dimension group, as segmented tabs in the Figma order.
const CATEGORY_TABS = [
	{ key: 'clients', label: __( 'Clients' ) },
	{ key: 'sources', label: __( 'Sources' ) },
];

// How many rows each card shows.
const ITEMS_OPTIONS = [
	{ value: 5, label: __( 'Show 5' ) },
	{ value: 10, label: __( 'Show 10' ) },
	{ value: 15, label: __( 'Show 15' ) },
];

// category → dimensions. `group` is the list-request response key, `key` the
// per-row label key; a `client` dimension names its values by its vocabulary
// (`lib/mappings`), and the browser one adds the logo.
const CATEGORY_DIMENSIONS = {
	sources: [
		{ group: 'referers', key: 'referer', title: __( 'Referrers' ) },
		{ group: 'paths', key: 'path', title: __( 'Paths' ) },
		{ group: 'hosts', key: 'host', title: __( 'Hosts' ) },
	],
	clients: [
		{
			group: 'browsers',
			key: 'browser',
			title: __( 'Source browsers' ),
			client: browserLabel,
			browser: true,
		},
		{
			group: 'operating_systems',
			key: 'os',
			title: __( 'Source operating systems' ),
			client: operatingSystemLabel,
		},
		{
			group: 'device_types',
			key: 'device_type',
			title: __( 'Source device types' ),
			client: deviceTypeLabel,
		},
	],
};

/**
 * A client dimension's rows with its unknown values (empty, `unknown`,
 * `others` in any case) merged into one "Unknown" row (`lib/mappings` →
 * `clientKeyOf()`): the counts added, the average load time weighted by them.
 * A row stays where the first row of its key arrives.
 *
 * @param {Object[]} rows the dimension's rows
 * @param {string}   key  the per-row label key
 * @return {Object[]} one row per client key
 */
const mergeClientRows = ( rows, key ) =>
	groupClientRows( rows, ( row ) => row[ key ] ).map(
		( { key: clientKey, rows: group } ) => {
			const count = group.reduce(
				( sum, row ) => sum + ( row.count ?? 0 ),
				0
			);
			const timed = group.filter( ( row ) => null != row.load_time );
			const weight = timed.reduce(
				( sum, row ) => sum + ( row.count ?? 0 ),
				0
			);
			let loadTime;
			if ( timed.length ) {
				loadTime =
					weight > 0
						? timed.reduce(
								( sum, row ) =>
									sum +
									Number( row.load_time ) *
										( row.count ?? 0 ),
								0
						  ) / weight
						: timed.reduce(
								( sum, row ) => sum + Number( row.load_time ),
								0
						  ) / timed.length;
			}
			return { [ key ]: clientKey, count, load_time: loadTime };
		}
	);

/**
 * Visit Sources Breakdown view-model. Groups the visitor dimension totals into
 * the Sources / Clients categories and shapes the top-N rows per card. Mirrors
 * the Real-time HTTP Traffic Breakdown (fewer categories, visitor data).
 * @param {Object}  root0
 * @param {string}  root0.period
 * @param {boolean} root0.isInitialized
 * @param {string}  [root0.metric]      'visits' | 'page_views' | 'page_load_time'
 */
export const useVisitSourcesBreakdown = ( {
	period,
	metric = METRIC_VISITS,
	isInitialized = true,
} ) => {
	const [ category, setCategory ] = useState( 'sources' );
	const [ itemsCount, setItemsCount ] = useState( 5 );

	// Page-load view carries an extra per-source measure (avg load time), so it
	// reads the page-load stats; visits/page-views share one hook, toggled by flag.
	const isLoad = metric === METRIC_LOAD;

	const {
		data: statisticData,
		unavailable: statsDown,
		hasData: statsHeld,
	} = usePageStatisticApi( {
		period,
		items: itemsCount,
		isVisitStatistic: metric === METRIC_VISITS,
		isInitialized: isInitialized && ! isLoad,
	} );
	const {
		data: loadData,
		unavailable: loadDown,
		hasData: loadHeld,
	} = useLoadTimePageStatisticApi( {
		period,
		items: itemsCount,
		isInitialized: isInitialized && isLoad,
	} );
	const data = isLoad ? loadData : statisticData;

	const cards = useMemo(
		() =>
			( CATEGORY_DIMENSIONS[ category ] ?? [] ).map( ( dim ) => {
				const answered = Array.isArray( data[ dim.group ] )
					? data[ dim.group ]
					: [];
				const rows = dim.client
					? mergeClientRows( answered, dim.key )
					: answered;
				const items = rows.slice( 0, itemsCount ).map( ( row ) => {
					const raw = row[ dim.key ] ?? '';
					let label;
					if ( dim.client ) {
						label = dim.client( raw );
					} else {
						label = raw || __( 'Unknown' );
					}
					const value = row.count ?? 0;
					return {
						label,
						// Bar ranks by request volume for every metric. Page-load
						// shows "<count> · <avg load time>" in one colour; other
						// metrics just show the count.
						value,
						valueText: isLoad
							? `${ formatNumberShort(
									value
							  ) } · ${ formatMillisecondsFixed(
									row.load_time
							  ) }`
							: formatNumberShort( value ),
						...( dim.browser
							? {
									browser: true,
									iconKey: String( raw ).toLowerCase(),
							  }
							: {} ),
					};
				} );
				return { key: dim.group, title: dim.title, items };
			} ),
		[ data, category, itemsCount, isLoad ]
	);

	return {
		// Only the read behind the selected metric is drawn.
		unavailable: isLoad ? loadDown : statsDown,
		category,
		setCategory,
		categoryTabs: CATEGORY_TABS,
		itemsCount,
		setItemsCount,
		itemsOptions: ITEMS_OPTIONS,
		cards,
		// From the answer, never from the chosen slice: a slice with no rows must
		// not hide the control that picked it (PageCard `hasData`).
		hasData: isLoad ? loadHeld : statsHeld,
	};
};
