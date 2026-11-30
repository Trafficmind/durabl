import { buildPreviewCdnStatisticsCore } from 'lib/previewCdnCore';

/**
 * Sample payload for a locked CDN Statistics tab — four KPI tiles, the
 * activity column chart and the bandwidth area chart.
 *
 * Only ever rendered behind the blurred upsell overlay; see `lib/premiumPreview`.
 *
 * @param {string} period selected range key (e.g. '24h').
 */
export const buildPreviewCdnStatistics = ( period ) => {
	const {
		activeStorages,
		totalFiles,
		totalBytes,
		needsRefresh,
		activitySeries,
		bandwidth,
	} = buildPreviewCdnStatisticsCore( period );

	return {
		data: {
			summary: {
				total_files: totalFiles,
				total_bytes: totalBytes,
				needs_refresh: needsRefresh,
				active_storages: activeStorages,
			},
			activity_series: activitySeries,
			bandwidth,
		},
	};
};
