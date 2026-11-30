import {
	ChartSplineIcon,
	ActivityIcon,
	GlobeLockIcon,
	ServerIcon,
} from 'assets/icons';
import { KpiCard, KpiLayouts } from 'components/KpiCard';
import { TrendBadge } from 'components/TrendBadge';
import { PageContainer } from 'components/PageContainer';
import { useDnsKeyMetrics } from './hooks/useDnsKeyMetrics';

import styles from './styles.module.css';

// Figma 11025:270215: lucide glyphs at 18px with a 1.3px stroke.
const ICONS = {
	chart: ChartSplineIcon,
	activity: ActivityIcon,
	globe: GlobeLockIcon,
	server: ServerIcon,
};

/**
 * The four KPIs of the Queries tab: the shared KpiCard in its stacked layout,
 * the change against the previous period at the end of the label row and the
 * sparkline under the value (the Dashboard's design).
 *
 * @param {Object}  props
 * @param {string}  props.period        selected range key
 * @param {boolean} props.isInitialized whether the page may fetch yet
 */
const DnsKeyMetrics = ( { period, isInitialized } ) => {
	const metrics = useDnsKeyMetrics( { period, isInitialized } );

	return (
		<PageContainer direction="row" className={ styles.kpiCards }>
			{ metrics.map(
				( {
					key,
					icon,
					label,
					value,
					series,
					trend,
					placeholderVariant,
				} ) => (
					<KpiCard
						key={ key }
						Icon={ ICONS[ icon ] ?? ChartSplineIcon }
						label={ label }
						value={ value }
						series={ series }
						period={ period }
						delta={
							trend && <TrendBadge trend={ trend } size="lg" />
						}
						layout={ KpiLayouts.STACKED }
						className={ styles.kpi }
						emptyPlaceholder
						placeholderVariant={ placeholderVariant }
						basis="250px"
					/>
				)
			) }
		</PageContainer>
	);
};

export default DnsKeyMetrics;
