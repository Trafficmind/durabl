import { previewMultiSeries } from 'lib/premiumPreview';

/**
 * Sample cached/uncached split for Analytics Overview's locked Bandwidth Saved
 * card. The totals are the sums of `values`.
 *
 * ⚠️ Read `lib/premiumPreview`'s rules first. The lock overlay is hover-only,
 * so the card carries a `PremiumBadge` to mark the numbers as a sample.
 *
 * @param {string} period selected range key (e.g. '24h').
 */
export const buildPreviewDataTransfer = ( period ) => {
	// Bytes per bucket — cached kept well above uncached so "Saved from cache"
	// lands at a believable share rather than a coin flip.
	const values = previewMultiSeries( period, {
		cached: { min: 420_000, max: 1_450_000 },
		uncached: { min: 90_000, max: 520_000 },
	} );

	return {
		values,
		total_cached: values.reduce( ( sum, row ) => sum + row.cached, 0 ),
		total_uncached: values.reduce( ( sum, row ) => sum + row.uncached, 0 ),
	};
};
