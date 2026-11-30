import { __ } from 'lib/i18n';

import { KpiCard, KpiLayouts } from 'components/KpiCard';
import { ChartColumnIcon, PageViewsIcon, GaugeIcon } from 'assets/icons';
import { formatShortCount, formatMillisecondsFixed } from 'lib/utils';
import { CoreWebVitals } from '../CoreWebVitals';
import { PageContainer } from 'components/PageContainer';

import styles from 'assets/kpiGrid.module.css';

// Fewer than 2 points can't draw a line — hand MiniChart an empty array so
// its own empty-data fallback (unique placeholder keys, not a real period)
// draws the flat baseline instead. Duplicating a single point with its own
// period, or padding with `period: null` twice, gives two identically
// "Invalid Date"-formatted x-axis categories, which breaks recharts' hover
// detection entirely (no tooltip at all — not just a wrong-looking one).
const sparkline = ( data ) =>
	Array.isArray( data ) && data.length >= 2 ? data : [];

/**
 * Visitor Analytics KPI row (Figma 64:3004): Visits, Page Views and Page load
 * time as the stacked KPI card of the HTTP Traffic tabs (Figma 2399:4840), the
 * change against the previous period at the end of the label row, plus the
 * Core Web Vitals card — four equal cards with 20px gaps (Figma 8807:104328). Every card is clickable and, when active, drives the content
 * rendered below (see VisitorAnalytics).
 *
 * @param {Object}   props
 * @param {Object}   props.visits       `{ value, data, positive, positiveGain }` visit totals,
 *                                      sparkline and the change against the previous period
 * @param {Object}   props.pageViews    the same shape
 * @param {Object}   props.pageLoadTime the same shape: avg load ms (a drop is the gain)
 * @param {Array}    props.vitals       CoreWebVitals `{ label, good, needsImprovement, poor }[]`
 * @param {string}   props.period       selected range key, for sparkline tooltips
 * @param {?string}  props.activeView   currently selected view key
 * @param {Function} props.onSelectView `( key ) => void`
 */
export const VisitorKpis = ( {
	visits,
	pageViews,
	pageLoadTime,
	vitals = [],
	period,
	activeView = null,
	onSelectView,
} ) => (
	<PageContainer wrap="wrap" className={ styles.content }>
		<KpiCard
			Icon={ ChartColumnIcon }
			label={ __( 'Visits' ) }
			value={ formatShortCount( visits.value ) }
			positive={ visits.positive }
			positiveGain={ visits.positiveGain }
			trendArrow
			series={ sparkline( visits.data ) }
			period={ period }
			active={ activeView === 'visits' }
			onClick={ () => onSelectView( 'visits' ) }
			emptyPlaceholder
			placeholderVariant="rise"
			layout={ KpiLayouts.STACKED }
		/>
		<KpiCard
			Icon={ PageViewsIcon }
			label={ __( 'Page views' ) }
			value={ formatShortCount( pageViews.value ) }
			positive={ pageViews.positive }
			positiveGain={ pageViews.positiveGain }
			trendArrow
			series={ sparkline( pageViews.data ) }
			period={ period }
			active={ activeView === 'page_views' }
			onClick={ () => onSelectView( 'page_views' ) }
			emptyPlaceholder
			placeholderVariant="hump"
			layout={ KpiLayouts.STACKED }
		/>
		<KpiCard
			Icon={ GaugeIcon }
			label={ __( 'Page load time' ) }
			value={ formatMillisecondsFixed( pageLoadTime.value ) }
			seriesFormat={ formatMillisecondsFixed }
			positive={ pageLoadTime.positive }
			positiveGain={ pageLoadTime.positiveGain }
			rising={ pageLoadTime.rising }
			trendArrow
			series={ sparkline( pageLoadTime.data ) }
			period={ period }
			active={ activeView === 'page_load_time' }
			onClick={ () => onSelectView( 'page_load_time' ) }
			emptyPlaceholder
			placeholderVariant="ripple"
			layout={ KpiLayouts.STACKED }
		/>
		<CoreWebVitals
			items={ vitals }
			active={ activeView === 'core_web_vitals' }
			onClick={ () => onSelectView( 'core_web_vitals' ) }
		/>
	</PageContainer>
);
