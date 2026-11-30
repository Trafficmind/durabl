import { __ } from 'lib/i18n';
import { token } from 'lib/colors';
import { formatCount } from 'lib/format';
import { EDGE_NOT_PROXIED_COPY } from 'lib/pendingEdge';

import { AreaChartCard } from 'components/AreaChartCard';
import { ChartTooltip } from 'components/ChartTooltip';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { PremiumBadge } from 'components/PremiumBadge';
import styles from './styles.module.css';

const PROCESSED_COLOR = token( 'bg-accent' );
const CHALLENGED_COLOR = token( 'bg-caution' );
const BLOCKED_COLOR = token( 'bg-critical' );

const COLOR_BY_LABEL = {
	processed: PROCESSED_COLOR,
	challenged: CHALLENGED_COLOR,
	blocked: BLOCKED_COLOR,
};

const LEGEND = [
	{ key: 'processed', color: PROCESSED_COLOR, text: __( 'Processed' ) },
	{ key: 'challenged', color: CHALLENGED_COLOR, text: __( 'Challenged' ) },
	{ key: 'blocked', color: BLOCKED_COLOR, text: __( 'Blocked' ) },
];

// The placeholder's copy: the card's own, or — while the edge serves none of the
// sites (TM-2909) — why there is nothing measured yet. Looked up, never chosen by
// a ternary between two `__()` calls.
const EMPTY_COPY = {
	empty: {
		title: __( 'No request data yet' ),
		description: __(
			'Activity will appear when your site receives traffic'
		),
	},
	notProxied: EDGE_NOT_PROXIED_COPY,
};

const SERIES_LABEL = {
	processed: __( 'Processed' ),
	challenged: __( 'Challenged' ),
	blocked: __( 'Blocked' ),
};

const renderTooltip = ( { active, payload, label } ) => {
	if ( ! active || ! payload || payload.length === 0 ) {
		return null;
	}
	return (
		<ChartTooltip
			title={ label }
			mutedTitle
			rows={ payload.map( ( entry ) => ( {
				color: COLOR_BY_LABEL[ entry.dataKey ],
				text: `${ entry.value } ${
					SERIES_LABEL[ entry.dataKey ] || entry.dataKey
				}`,
			} ) ) }
		/>
	);
};

export const RequestsTrend = ( {
	data,
	totals = {},
	counts = {},
	notProxied = false,
	unavailable,
	showPreview = false,
} ) => {
	const emptyCopy = EMPTY_COPY[ notProxied ? 'notProxied' : 'empty' ];
	const isEmpty =
		notProxied ||
		! hasNonZeroValue( data, [ 'processed', 'challenged', 'blocked' ] );
	const legend = LEGEND.map( ( item ) => ( {
		...item,
		value: totals[ item.key ],
		count: counts[ item.key ],
	} ) );

	return (
		// Stretched to the Crawl Control card beside it, whose height follows
		// its rows — so the chart fills the card instead of a fixed height.
		<AreaChartCard
			className={ styles.card }
			title={ __( 'Request activity' ) }
			actions={ showPreview && <PremiumBadge /> }
			subtitle={ __(
				'Compare request outcomes over the selected period'
			) }
			legend={ legend }
			legendFormatCount={ formatCount }
			isEmpty={ isEmpty }
			emptyTitle={ emptyCopy.title }
			emptyDescription={ emptyCopy.description }
			// On the placeholder only, as before: on the card it would also
			// hide the Premium badge in the header.
			emptyProps={ { unavailable } }
			fillHeight={ 210 }
			data={ data }
			colorByLabel={ COLOR_BY_LABEL }
			standardAxes
			chartProps={ {
				formatterType: 'number',
				tooltipContent: renderTooltip,
				margin: { top: 10, right: 3, bottom: 0 },
				dxYAxis: undefined,
				// The card's own X tick margin (AreaChartCard's 12px), as on the
				// other chart cards: the time labels sit under the plot with the
				// card's padding under them (Figma 10359:172474), not hugging
				// the plot over an empty band.
			} }
		/>
	);
};
