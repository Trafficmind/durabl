import { useState, useMemo } from '@wordpress/element';
import { useVisitorAnalyticsApi } from '../../hooks/useVisitorAnalyticsApi';
import { summarizeCounts, summarizePageLoad } from './kpiSummaries';

const DEFAULT_VITAL_METRICS = {
	LCP: { good: 0, needsImprovement: 0, poor: 0 },
	INP: { good: 0, needsImprovement: 0, poor: 0 },
	CLS: { good: 0, needsImprovement: 0, poor: 0 },
};

const calculateVitalPercentages = ( data ) => {
	const total = data.good + data.needsImprovement + data.poor;
	if ( total === 0 ) {
		return { good: 0, needsImprovement: 0, poor: 0 };
	}
	return {
		good: Math.round( ( data.good / total ) * 100 ),
		needsImprovement: Math.round( ( data.needsImprovement / total ) * 100 ),
		poor: Math.round( ( data.poor / total ) * 100 ),
	};
};

export const useVisitorAnalytics = ( { period } = {} ) => {
	const [ viewMode, setViewMode ] = useState( 'visits' );

	const { visitsData, viewsData, pageLoadData, vitalsData, isLoading } =
		useVisitorAnalyticsApi( { period } );

	const rawDataVisits = useMemo(
		() => visitsData?.items ?? [],
		[ visitsData ]
	);
	const rawDataViews = useMemo( () => viewsData?.items ?? [], [ viewsData ] );
	const dataLoadPage = useMemo( () => pageLoadData ?? [], [ pageLoadData ] );

	// `prev_total` is the same sum over the window before; null where none is kept.
	const visitsCount = useMemo(
		() => summarizeCounts( rawDataVisits, visitsData?.prev_total ?? null ),
		[ rawDataVisits, visitsData ]
	);
	const viewsCount = useMemo(
		() => summarizeCounts( rawDataViews, viewsData?.prev_total ?? null ),
		[ rawDataViews, viewsData ]
	);
	const pageLoadCount = useMemo(
		() => summarizePageLoad( dataLoadPage, rawDataVisits ),
		[ dataLoadPage, rawDataVisits ]
	);

	const metrics = useMemo( () => {
		const res = vitalsData;
		if ( ! res?.LCP ) {
			return DEFAULT_VITAL_METRICS;
		}
		return {
			LCP: calculateVitalPercentages( res.LCP ),
			INP: calculateVitalPercentages( res.INP ),
			CLS: calculateVitalPercentages( res.CLS ),
		};
	}, [ vitalsData ] );

	// Core Web Vitals KPI card: the good / needs-improvement / poor split per
	// metric (percentages), rendered as a segmented green/orange/red bar.
	const vitals = useMemo(
		() =>
			[ 'LCP', 'INP', 'CLS' ].map( ( label ) => ( {
				label,
				good: metrics[ label ].good,
				needsImprovement: metrics[ label ].needsImprovement,
				poor: metrics[ label ].poor,
			} ) ),
		[ metrics ]
	);

	return {
		period,
		viewMode,
		setViewMode,
		rawDataVisits,
		rawDataViews,
		dataLoadPage,
		isLoading,
		isInitialized: true,
		metrics,
		vitals,
		visitsCount,
		viewsCount,
		pageLoadCount,
	};
};
