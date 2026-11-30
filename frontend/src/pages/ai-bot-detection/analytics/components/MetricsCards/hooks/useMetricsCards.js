import { __ } from 'lib/i18n';
import {
	SquareTextIcon,
	PuzzleIcon,
	BanIcon,
	CircleGaugeIcon,
} from 'assets/icons';
import { KpiIconTones } from 'components/KpiCard';

/**
 * Builds the Bot Detection Analytics metric-card view-models from the analytics
 * payload, in Figma 10914:85008's order and tones: Logged requests (accent),
 * Challenged (caution) and Blocked (critical). Rate limited follows them; the
 * design leaves it out, and it takes the pink of its series on the Request
 * activity chart and the Rate limit icon of the page's diagram. Each card
 * carries its icon, tile tone, title, headline number, trend and sparkline
 * series.
 *
 * @param {Object} root0
 * @param {Object} root0.analytics `useBotDetectionAnalyticsApi`'s normalized payload
 */
export const useMetricsCards = ( { analytics } ) => {
	const metrics = [
		{
			key: 'processed',
			Icon: SquareTextIcon,
			iconTone: KpiIconTones.ACCENT,
			placeholderVariant: 'rise',
			// The scored-and-recorded requests — the same quantity the log calls
			// "Log", not the sum of the other cards.
			title: __( 'Logged requests' ),
			totalNumber: analytics.processed_requests || 0,
			trend: analytics.trend_processed,
			chartData: analytics.processed_series,
		},
		{
			key: 'challenged',
			Icon: PuzzleIcon,
			iconTone: KpiIconTones.CAUTION,
			placeholderVariant: 'ripple',
			title: __( 'Challenged' ),
			totalNumber: analytics.challenged || 0,
			trend: analytics.trend_challenged,
			chartData: analytics.challenged_series,
		},
		{
			key: 'blocked',
			Icon: BanIcon,
			iconTone: KpiIconTones.CRITICAL,
			placeholderVariant: 'hump',
			title: __( 'Blocked' ),
			totalNumber: analytics.blocked || 0,
			trend: analytics.trend_blocked,
			chartData: analytics.blocked_series,
		},
		{
			key: 'rate_limited',
			Icon: CircleGaugeIcon,
			iconTone: KpiIconTones.PINK,
			placeholderVariant: 'valley',
			title: __( 'Rate limited' ),
			totalNumber: analytics.rate_limited || 0,
			trend: analytics.trend_rate_limited,
			chartData: analytics.rate_limited_series,
		},
	];

	return { metrics };
};
