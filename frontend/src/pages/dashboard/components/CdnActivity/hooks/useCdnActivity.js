import { useMemo } from '@wordpress/element';
import { useDashboardCdnStatisticsQuery } from '../../../hooks/useDashboardApi';
import { buildPreviewCdnDashboard } from '../../../hooks/previewCdnDashboard';
import { formatChartTime } from 'lib/dates';
import { formatCount } from 'lib/format';

/**
 * Business hook for the CdnActivity card: pulls CDN statistics for the selected
 * period and maps `activity_series` into the `{ name, uploads, refreshes,
 * deletions }` rows the area chart renders (the backend keys are `period`,
 * `uploads`, `refresh`, `deletes`). Surfaces a failed read so the card can show
 * an explicit state — the statistics endpoint has no local fallback (unbound
 * sites return 409, upstream failures 502), so without this the chart would
 * render empty as if there were no activity.
 * While locked the fetch is skipped (the backend would 402) and the chart shows
 * a sample series instead of an empty state — see `previewCdnDashboard`.
 *
 * @param root0
 * @param root0.period
 * @param root0.isInitialized whether the CDN feature is unlocked — skips the
 *                            fetch (the backend would 402) while locked.
 * @param root0.showPreview   whether to render the sample fixture. NOT simply
 *                            `!isInitialized`: that fails closed while the
 *                            license is still resolving, which is right for
 *                            `isInitialized` (never fire a forbidden request)
 *                            but would flash fabricated numbers at a licensed
 *                            user for the first frames of every page load.
 */
export const useCdnActivity = ( {
	period,
	isInitialized = true,
	showPreview = false,
} ) => {
	const query = useDashboardCdnStatisticsQuery( {
		period,
		enabled: isInitialized,
	} );
	const { isError } = query;
	// Memoised so the chart series keeps a stable identity across renders.
	const preview = useMemo(
		() => ( showPreview ? buildPreviewCdnDashboard( period ) : null ),
		[ showPreview, period ]
	);
	const data = preview ?? query.data;

	const series = Array.isArray( data?.activity_series )
		? data.activity_series
		: [];

	const rows = series.map( ( row ) => ( {
		name: formatChartTime( row.period, period ),
		uploads: Number( row.uploads ?? 0 ),
		refreshes: Number( row.refresh ?? 0 ),
		deletions: Number( row.deletes ?? 0 ),
	} ) );

	// Each series summed over the period — the figure under its legend label,
	// and the raw sum "+N More" adds up for the series it hides.
	const totals = {};
	const counts = {};
	for ( const key of [ 'uploads', 'refreshes', 'deletions' ] ) {
		counts[ key ] = rows.reduce( ( sum, row ) => sum + row[ key ], 0 );
		totals[ key ] = formatCount( counts[ key ] );
	}

	return {
		data: rows,
		totals,
		counts,
		isError,
	};
};
