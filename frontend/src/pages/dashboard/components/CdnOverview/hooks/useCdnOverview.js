import { useMemo } from '@wordpress/element';
import { formatBytes, formatNumberShort } from 'lib/format';
import { useDashboardCdnStatisticsQuery } from '../../../hooks/useDashboardApi';
import { buildPreviewCdnDashboard } from '../../../hooks/previewCdnDashboard';
import { formatChartTime } from 'lib/dates';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';

// The Bandwidth Saved chart draws fixed-width 20px bars flush to both edges,
// so it only fits about this many before they crowd each other. A full per-bucket series (24 points for 24h)
// overflows — true of the real data just as much as the preview fixture, so
// this applies to both rather than living only in the preview builder.
const BANDWIDTH_BARS = 8;

// Evenly sample a period series down to `count` points, keeping the first and
// last bucket so the bars still span the whole selected range.
const sampleEvenly = ( series, count ) => {
	if ( series.length <= count ) {
		return series;
	}
	const step = ( series.length - 1 ) / ( count - 1 );
	return Array.from(
		{ length: count },
		( _, index ) => series[ Math.round( index * step ) ]
	);
};

/**
 * Business hook for the CdnOverview card: pulls CDN statistics for the selected
 * period and projects the `summary` block into the props the pure component
 * renders. File counts and byte totals arrive raw, so they're run through the
 * shared `formatNumberShort` / `formatBytes` helpers here. Surfaces a failed
 * read so the card can show an explicit state — the statistics
 * endpoint has no local fallback (unbound sites return 409, upstream failures
 * 502), so without this the card would render misleading zeros.
 * While locked (a *settled* locked verdict — see `showPreview`) the fetch is
 * skipped (the backend would 402) and the card shows sample statistics
 * instead of zeros — see `previewCdnDashboard`.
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
export const useCdnOverview = ( {
	period,
	isInitialized = true,
	showPreview = false,
} ) => {
	const query = useDashboardCdnStatisticsQuery( {
		period,
		enabled: isInitialized,
	} );
	const { isError } = query;
	// Memoised so the bandwidth bars keep a stable identity across renders.
	const preview = useMemo(
		() => ( showPreview ? buildPreviewCdnDashboard( period ) : null ),
		[ showPreview, period ]
	);
	const data = preview ?? query.data;
	const summary = data?.summary ?? {};
	const bandwidthData = sampleEvenly(
		Array.isArray( data?.bandwidth ) ? data.bandwidth : [],
		BANDWIDTH_BARS
	).map( ( bar ) => ( {
		period: bar.period,
		value: Number( bar.value ) || 0,
		label: formatChartTime( bar.period, period ),
	} ) );

	return {
		volumes: summary.active_storages ?? 0,
		totalFiles: formatNumberShort( summary.total_files ?? 0 ),
		filesSize: formatBytes( summary.total_bytes ?? 0 ),
		refreshRequired: summary.needs_refresh ?? 0,
		bandwidthData,
		hasBandwidth: hasNonZeroValue( bandwidthData, [ 'value' ] ),
		isError,
	};
};
