import { KpiCard, KpiLayouts } from 'components/KpiCard';
import { TrendBadge } from 'components/TrendBadge';
import { PageContainer } from 'components/PageContainer';
import { useHttpTrafficKpis } from './hooks/useHttpTrafficKpis';

import styles from './styles.module.css';

/**
 * Real-time HTTP KPI row: the stacked KPI card of the HTTP Traffic tabs (Figma
 * 2399:4840) — the change against the previous window at the end of the label
 * row, the value, the sparkline under it. Each card selects the metric charted
 * below.
 *
 * @param {Object}   props
 * @param {string}   props.period
 * @param {boolean}  [props.isInitialized]
 * @param {string}   props.activeMetric
 * @param {Function} props.onSelectMetric
 */
export const HttpTrafficKpis = ( {
	period,
	isInitialized = false,
	activeMetric,
	onSelectMetric,
} ) => {
	const { cards } = useHttpTrafficKpis( { period, isInitialized } );

	return (
		<PageContainer className={ styles.row }>
			{ cards.map( ( { key, trend, ...card } ) => (
				<KpiCard
					key={ key }
					basis="250px"
					layout={ KpiLayouts.STACKED }
					{ ...card }
					delta={ trend && <TrendBadge trend={ trend } size="lg" /> }
					emptyPlaceholder
					active={ key === activeMetric }
					onClick={ () => onSelectMetric( key ) }
				/>
			) ) }
		</PageContainer>
	);
};
