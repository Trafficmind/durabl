import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { token } from 'lib/colors';

import { UsersRoundIcon } from 'assets/icons';
import { KpiCard, KpiLayouts, KpiTones } from 'components/KpiCard';
import { TrendBadge } from 'components/TrendBadge';
import { SimpleColumnGraphic } from 'components/graphics/SimpleColumnGraphic';
import { useKpiCards } from './hooks/useKpiCards';
import { PageContainer } from 'components/PageContainer';

import styles from './styles.module.css';

// Figma 10356:97251: the bars fill the card's height inside its 12px padding.
const ONLINE_CHART_HEIGHT = 118;

export const KpiCards = ( { period } ) => {
	const { onlineNow, cards } = useKpiCards( { period } );

	return (
		<PageContainer direction="row" className={ styles.kpiCards }>
			<KpiCard
				tone={ KpiTones.ACCENT }
				Icon={ UsersRoundIcon }
				label={ __( 'Online now' ) }
				className={ classNames( styles.kpi, styles.online ) }
				value={ onlineNow.value }
				basis="320px"
				// No requests in the window draws no bars at all; an empty
				// slot keeps KpiCard from falling back to its sparkline.
				chart={
					onlineNow.hasActivity ? (
						<SimpleColumnGraphic
							data={ onlineNow.bars }
							height={ ONLINE_CHART_HEIGHT }
							barSize={ 10 }
							customColor={ token( 'bg-chart-white' ) }
							radius={ [ 2, 2, 2, 2 ] }
							tooltipLabel={ __( 'Requests' ) }
							margin={ { top: 0, right: 0, bottom: 0, left: 0 } }
						/>
					) : (
						<span />
					)
				}
			/>

			{ cards.map(
				( {
					key,
					label,
					Icon,
					value,
					series,
					seriesFormat,
					trend,
					placeholderVariant,
				} ) => (
					<KpiCard
						key={ key }
						Icon={ Icon }
						label={ label }
						value={ value }
						series={ series }
						seriesFormat={ seriesFormat }
						period={ period }
						delta={
							trend && <TrendBadge trend={ trend } size="lg" />
						}
						layout={ KpiLayouts.STACKED }
						className={ styles.kpi }
						emptyPlaceholder
						placeholderVariant={ placeholderVariant }
						basis="320px"
					/>
				)
			) }
		</PageContainer>
	);
};
