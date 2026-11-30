import { useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatShortCount } from 'lib/utils';
import { useCoreWebVitalsSummaryApi } from '../../../../../hooks/useVisitorAnalyticsApi';
import { CWV_ITEMS_OPTIONS } from '../../../constants';

const AXIS_TICKS = 7;

/**
 * Core Web Vitals Summary (Figma 135:9739) — distribution across the Good /
 * Needs Improvement / Poor buckets, aggregated from the real all-metrics
 * endpoint (`/core-web-vitals-all`). Owns the top-N selector state and derives
 * the percentages + count axis.
 * @param {Object}  props
 * @param {string}  props.period
 * @param {boolean} props.isInitialized
 */
export const useCoreWebVitalsSummary = ( { period, isInitialized } ) => {
	const [ items, setItems ] = useState( '5' );

	const { data, isLoading, unavailable } = useCoreWebVitalsSummaryApi( {
		period,
		items,
		isInitialized,
	} );

	// Sum a bucket across whatever metric keys the endpoint returns (LCP / INP /
	// CLS — case varies between the local and remote shapes), so a URL's three
	// measurements roll up into one Good / Needs / Poor distribution.
	const sum = ( category ) =>
		Object.values( data ?? {} ).reduce(
			( acc, metric ) => acc + ( metric?.[ category ] ?? 0 ),
			0
		);

	const counts = {
		good: sum( 'good' ),
		needs: sum( 'needsImprovement' ),
		poor: sum( 'poor' ),
	};
	const total = counts.good + counts.needs + counts.poor;
	const percent = ( n ) => ( total ? Math.round( ( n / total ) * 100 ) : 0 );

	const buckets = [
		{
			key: 'good',
			label: __( 'Good' ),
			tone: 'good',
			count: counts.good,
			percent: percent( counts.good ),
		},
		{
			key: 'needs',
			label: __( 'Needs improvement' ),
			tone: 'needs',
			count: counts.needs,
			percent: percent( counts.needs ),
		},
		{
			key: 'poor',
			label: __( 'Poor' ),
			tone: 'poor',
			count: counts.poor,
			percent: percent( counts.poor ),
		},
	];

	// The ticks sit on even steps under a bar that is always full, so each is
	// its share of the total: a count, so whole, and short past a thousand
	// ("4.8K"), as the other count axes print it — never "4760.3".
	const axis = Array.from( { length: AXIS_TICKS }, ( _, i ) =>
		formatShortCount( Math.round( ( total * i ) / ( AXIS_TICKS - 1 ) ) )
	);

	return {
		unavailable,
		items,
		setItems,
		itemsOptions: CWV_ITEMS_OPTIONS,
		buckets,
		axis,
		total,
		isLoading,
	};
};
