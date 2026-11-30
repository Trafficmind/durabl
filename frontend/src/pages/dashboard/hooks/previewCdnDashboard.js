import { buildPreviewCdnStatisticsCore } from 'lib/previewCdnCore';

/**
 * Sample CDN statistics for the dashboard's locked CDN row (the CDN Overview
 * stat rows + bandwidth bars, and the CDN Activity chart), so the block reads
 * as an active CDN rather than "0 / 0 / 0 B" over an empty chart. Wraps the
 * same core fixture the CDN page's own Statistics tab preview uses
 * (`buildPreviewCdnStatisticsCore`) in this row's bare envelope shape — both
 * read the same `cdnStatistics` query key and must show the same numbers.
 *
 * Injected in the two business hooks off their existing `isInitialized` prop
 * rather than through `placeholderData`: the dashboard shares the
 * `cdnStatistics` query key with the CDN page, and going through the query
 * would risk the two previews crossing over.
 *
 * Returns the full per-bucket `bandwidth` series (unsampled) — down-sampling
 * to fit the Overview card's bar strip is `useCdnOverview`'s job, applied
 * uniformly to real data too (a licensed site's own 24/30-bucket series would
 * overflow the same fixed-width bars otherwise).
 *
 * ⚠️ Read `lib/premiumPreview`'s rules first. This row's lock overlay is
 * hover-only, so this sample data is legible at rest — defensible only while
 * every card in the row carries a `PremiumBadge`.
 *
 * @param {string} period selected range key (e.g. '24h').
 */
export const buildPreviewCdnDashboard = ( period ) => {
	const {
		activeStorages,
		totalFiles,
		totalBytes,
		needsRefresh,
		bandwidth,
		activitySeries,
	} = buildPreviewCdnStatisticsCore( period );

	return {
		summary: {
			total_files: totalFiles,
			total_bytes: totalBytes,
			needs_refresh: needsRefresh,
			active_storages: activeStorages,
		},
		// `{ period, value }` — the Overview card's bar chart needs at least one
		// non-zero value or it falls through to its column placeholder.
		bandwidth,
		activity_series: activitySeries,
	};
};
