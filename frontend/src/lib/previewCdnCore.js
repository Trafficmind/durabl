import { previewSeries, previewMultiSeries } from 'lib/premiumPreview';

/**
 * Core CDN-statistics fixture values, shared by the CDN page's own Statistics
 * tab preview (`pages/cdn/statistics/hooks/previewCdnStatistics`) and the
 * dashboard's CDN row (`pages/dashboard/hooks/previewCdnDashboard`) — both
 * read the same `cdnStatistics` query key and must show the same numbers,
 * just wrapped in each surface's own envelope shape (the CDN tab's
 * `{ data: { summary, … } }` vs the dashboard's bare
 * `{ summary, … }`, injected outside `placeholderData` — see each caller for
 * why). Lives in `lib/` rather than under either page so neither page reaches
 * across the other's boundary for it. `totalBytes` is deliberately NOT the
 * sum of the bandwidth series (that's transfer volume, a different quantity,
 * and summing it made "Files Size" read as tens of terabytes) — it's a
 * ~180 KB average across 18.4K files.
 *
 * @param {string} period selected range key (e.g. '24h').
 */
export const buildPreviewCdnStatisticsCore = ( period ) => ( {
	activeStorages: 6,
	totalFiles: 18_412,
	totalBytes: 3_435_973_836,
	needsRefresh: 23,
	activitySeries: previewMultiSeries( period, {
		uploads: { min: 40, max: 320 },
		refresh: { min: 12, max: 140 },
		deletes: { min: 4, max: 60 },
	} ),
	bandwidth: previewSeries( period, {
		min: 620_000_000,
		max: 4_100_000_000,
		seed: 7,
	} ),
} );
