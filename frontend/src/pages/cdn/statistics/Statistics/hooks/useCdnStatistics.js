import { __ } from 'lib/i18n';
import dayjs from 'lib/dayjs';
import { chartTimeZone } from 'lib/dates';
import { formatBytes, formatShortCount } from 'lib/format';
import { DEFAULT_PERIOD } from 'constants/periods';
import { useCdnStatisticsQuery } from '../../hooks/useCdnStatisticsApi';

const CHART_FORMATS = {
	'7d': 'DD.MM HH:mm',
	'30d': 'DD.MM',
	default: 'HH:mm',
};

export const useCdnStatistics = ( period = DEFAULT_PERIOD ) => {
	const { data, isLoading, isError, error } = useCdnStatisticsQuery( {
		period,
	} );
	const stats = data?.data ?? null;
	const summary = stats?.summary ?? {};

	const kpis = [
		{
			key: 'files',
			label: __( 'Total files' ),
			value: formatShortCount( summary.total_files || 0 ),
		},
		{
			// The zone's CDN storages (Figma 3337:14546 "Volumes").
			key: 'volumes',
			label: __( 'Volumes' ),
			value: formatShortCount( summary.active_storages || 0 ),
		},
		{
			key: 'size',
			label: __( 'Total size' ),
			value: formatBytes( summary.total_bytes || 0 ),
		},
		{
			key: 'refresh',
			label: __( 'Refresh required' ),
			value: formatShortCount( summary.needs_refresh || 0 ),
		},
	];

	// formatChartTime()'s buckets on the 24-hour clock the CDN mockups draw; the
	// axis shortens it to the date on multi-day ranges (formatAxisTickLabel), the
	// tooltip keeps the time.
	const label = ( iso ) =>
		dayjs( iso )
			.tz( chartTimeZone() )
			.format( CHART_FORMATS[ period ] ?? CHART_FORMATS.default );

	const activityData = ( stats?.activity_series ?? [] ).map( ( point ) => ( {
		name: label( point.period ),
		uploads: Number( point.uploads ) || 0,
		refresh: Number( point.refresh ) || 0,
		deletes: Number( point.deletes ) || 0,
	} ) );

	const bandwidthData = (
		Array.isArray( stats?.bandwidth ) ? stats.bandwidth : []
	).map( ( point ) => ( {
		name: label( point.period ),
		value: Number( point.value ) || 0,
	} ) );

	return {
		loading: isLoading,
		isError,
		error,
		kpis,
		activityData,
		bandwidthData,
	};
};
