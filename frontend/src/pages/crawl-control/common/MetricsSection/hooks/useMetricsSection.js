import {
	MetricsTotalIcon,
	MetricsAllowedIcon,
	MetricsBlockedIcon,
	MetricsReferralsIcon,
} from 'assets/icons';
import { __ } from 'lib/i18n';

const buildChartData = ( timeSeries = [] ) => ( {
	total: timeSeries.map( ( item ) => ( {
		period: item.period,
		value: item.total_request,
	} ) ),
	success: timeSeries.map( ( item ) => ( {
		period: item.period,
		value: item.success_requests,
	} ) ),
	blocked: timeSeries.map( ( item ) => ( {
		period: item.period,
		value: item.blocked_requests,
	} ) ),
} );

/**
 * Builds the four Crawl Control metric-card view-models (Total / Allowed /
 * Blocked requests + Total referrals) from the total-requests stats: each
 * carries its icon, title, headline number, trend and sparkline series.
 * @param {Object} root0
 * @param {Object} root0.totalRequestsStats
 */
export const useMetricsSection = ( { totalRequestsStats } ) => {
	const timeSeries = totalRequestsStats?.request_time_series ?? [];
	const { total, success, blocked } = buildChartData( timeSeries );
	const referrals = totalRequestsStats?.referral_time_series ?? [];

	const metrics = [
		{
			icon: MetricsTotalIcon,
			title: __( 'Total requests' ),
			totalNumber:
				totalRequestsStats?.total_requests?.total_requests || 0,
			trend: totalRequestsStats?.trend_total,
			chartData: total,
		},
		{
			icon: MetricsAllowedIcon,
			title: __( 'Allowed requests' ),
			totalNumber:
				totalRequestsStats?.total_requests?.success_requests || 0,
			trend: totalRequestsStats?.trend_success,
			chartData: success,
		},
		{
			icon: MetricsBlockedIcon,
			title: __( 'Blocked requests' ),
			totalNumber:
				totalRequestsStats?.total_requests?.blocked_requests || 0,
			trend: totalRequestsStats?.trend_blocked,
			chartData: blocked,
		},
		{
			icon: MetricsReferralsIcon,
			title: __( 'Total referrals' ),
			totalNumber: totalRequestsStats?.total_referrals || 0,
			trend: totalRequestsStats?.trend_referrals,
			chartData: referrals,
		},
	];

	return { metrics };
};
