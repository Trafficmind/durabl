import classNames from 'classnames';
import { KpiCard } from 'components/KpiCard';
import MiniChart from 'components/MiniChart';
import { PageContainer } from 'components/PageContainer';
import { AnalyticsSourceNote } from 'components/AnalyticsSourceNote';
import { ArrowUpRightIcon, ArrowDownRightIcon } from 'assets/icons';
import { token } from 'lib/colors';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useEventsTotals } from './hooks/useEventsTotals';

import styles from './styles.module.css';

// Each tone's sparkline colour; its icon tile is the module's tone class.
const LINE = {
	accent: token( 'bg-accent' ),
	caution: token( 'bg-caution' ),
	critical: token( 'bg-critical' ),
};

/**
 * Allowed, Challenged and Blocked requests of the period, counted by the
 * action applied — the row above the Activity Report (Figma 10994:264516): the
 * tinted icon, the label and the change at the top, the count under them and
 * the period's sparkline filling the rest of the card.
 *
 * @param {Object} props
 * @param {string} props.period
 */
const EventsTotals = ( { period } ) => {
	const { cards, allowedUnknown } = useEventsTotals( { period } );

	return (
		<>
			<PageContainer className={ styles.row }>
				{ cards.map(
					( {
						key,
						label,
						Icon,
						tone,
						value,
						change,
						rising,
						series,
					} ) => {
						const Trend = rising
							? ArrowUpRightIcon
							: ArrowDownRightIcon;
						return (
							<KpiCard
								key={ key }
								basis="250px"
								className={ styles.card }
							>
								<div className={ styles.body }>
									<div className={ styles.head }>
										<span
											className={ classNames(
												styles.iconBox,
												styles[ tone ]
											) }
										>
											<Icon size={ 18 } />
										</span>
										<TruncatedLabel
											bare
											className={ styles.label }
											text={ label }
										/>
										{ change && (
											<span
												className={ classNames(
													styles.change,
													rising === false &&
														styles.falling
												) }
											>
												{ null !== rising && (
													<Trend size={ 20 } />
												) }
												{ change }
											</span>
										) }
									</div>
									<div className={ styles.value }>
										{ value }
									</div>
									<div className={ styles.chart }>
										<MiniChart
											data={ series }
											period={ period }
											width="100%"
											height={ 52 }
											tooltipLabel={ label }
											color={ LINE[ tone ] }
										/>
									</div>
								</div>
							</KpiCard>
						);
					}
				) }
			</PageContainer>
			{ allowedUnknown && <AnalyticsSourceNote withLocal /> }
		</>
	);
};

export default EventsTotals;
