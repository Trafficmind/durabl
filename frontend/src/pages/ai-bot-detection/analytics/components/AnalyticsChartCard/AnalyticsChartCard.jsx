import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

/**
 * Analytics chart card shell — title/subtitle over a chart-filling body.
 * Used by ScoreDistribution; RequestsTrend beside it is an AreaChartCard.
 *
 * @param {Object}      props
 * @param {string}      props.title
 * @param {string}      props.subtitle
 * @param {JSX.Element} props.children the chart (or its NoData fallback)
 */
export const AnalyticsChartCard = ( { title, subtitle, children } ) => (
	<PageCard
		title={ title }
		subtitle={ subtitle }
		contentClassName={ styles.card }
	>
		<div className={ styles.chartWrap }>{ children }</div>
	</PageCard>
);
