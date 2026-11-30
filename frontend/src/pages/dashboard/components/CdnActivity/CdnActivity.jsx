import { __ } from 'lib/i18n';
import { token } from 'lib/colors';
import { formatCount } from 'lib/format';
import { CDN_ACTIVITY_COLORS } from 'lib/seriesColors';

import { AreaChartCard } from 'components/AreaChartCard';
import { ChartTooltip } from 'components/ChartTooltip';
import { PremiumBadge } from 'components/PremiumBadge';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { useCdnActivity } from './hooks/useCdnActivity';

// The card is stretched to the row's height, which CDN Overview beside it sets
// from its content (its status rows and 135px chart), so the chart fills
// whatever the card leaves under the legend (16 padding + 47 header + 16 gap +
// 1 divider + 16 gap + 43 stacked legend + 16 gap + 16 padding take 171).
// A fixed height left the card's slack as empty space under the time labels.
// This is the floor, for a card stacked alone on a narrow screen.
const CHART_MIN_HEIGHT = 253;

const UPLOADS_COLOR = CDN_ACTIVITY_COLORS.uploads;
const REFRESHES_COLOR = CDN_ACTIVITY_COLORS.refreshes;
const DELETIONS_COLOR = CDN_ACTIVITY_COLORS.deletions;

const COLOR_BY_LABEL = {
	uploads: UPLOADS_COLOR,
	refreshes: REFRESHES_COLOR,
	deletions: DELETIONS_COLOR,
};

const LEGEND = [
	{ key: 'uploads', color: UPLOADS_COLOR, text: __( 'Uploads' ) },
	{ key: 'refreshes', color: REFRESHES_COLOR, text: __( 'Refreshes' ) },
	{ key: 'deletions', color: DELETIONS_COLOR, text: __( 'Deletions' ) },
];

const SERIES_LABEL = {
	uploads: __( 'Uploads' ),
	refreshes: __( 'Refreshes' ),
	deletions: __( 'Deletions' ),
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

export const CdnActivity = ( {
	period,
	isInitialized = true,
	showPreview = false,
} ) => {
	const { data, totals, counts, isError } = useCdnActivity( {
		period,
		isInitialized,
		showPreview,
	} );
	const isEmpty = ! hasNonZeroValue( data, [
		'uploads',
		'refreshes',
		'deletions',
	] );
	const legend = LEGEND.map( ( item ) => ( {
		...item,
		value: totals[ item.key ],
		count: counts[ item.key ],
	} ) );

	return (
		// Marks the chart below as a locked-feature sample — this card's lock
		// overlay only appears on hover, so without it the preview reads as the
		// site's own data. `showPreview`, not `!isInitialized`, so a licensed
		// site never flashes the badge while the gate is still resolving.
		<AreaChartCard
			unavailable={ isError }
			title={ __( 'CDN activity' ) }
			subtitle={ __(
				'Track CDN uploads, refreshes and deletions over time'
			) }
			actions={ showPreview && <PremiumBadge /> }
			basis="764px"
			legend={ legend }
			legendFormatCount={ formatCount }
			isEmpty={ isEmpty }
			emptyTitle={ __( 'No CDN activity yet' ) }
			emptyDescription={ __(
				'Data will appear when the CDN starts serving requests'
			) }
			fillHeight={ CHART_MIN_HEIGHT }
			data={ data }
			colorByLabel={ COLOR_BY_LABEL }
			standardAxes
			chartProps={ {
				formatterType: 'number',
				// Figma Border/Secondary: lighter than AreaChartGraphic's default
				// `border-neutral-med` grid.
				gridColor: token( 'border-neutral-low' ),
				tooltipContent: renderTooltip,
				margin: { top: 10, right: 3, bottom: 0 },
			} }
		/>
	);
};
