import { __ } from 'lib/i18n';

import { KpiCard, KpiLayouts } from 'components/KpiCard';
import { Flag } from 'components/Flag';
import { getBrowserIconUrl } from 'lib/browserIcons';
import { ShieldHalfIcon, ShieldAlertIcon } from 'assets/icons';
import { useSecurityKpis } from './hooks/useSecurityKpis';
import { PageContainer } from 'components/PageContainer';

import styles from 'assets/kpiGrid.module.css';
/**
 * Security Events KPI row: Threats, top Country, top Browser and Blocked, each
 * the stacked KPI card of the HTTP Traffic tabs (Figma 2399:4840) with its
 * change against the previous period at the end of the label row. Fewer threats
 * and fewer blocked requests are the gain (green); the arrow follows the change.
 * @param root0
 * @param root0.period
 * @param root0.isInitialized
 */
export const SecurityKpis = ( { period, isInitialized = false } ) => {
	const { threats, country, browser, blocked } = useSecurityKpis( {
		period,
		isInitialized,
	} );

	return (
		<PageContainer wrap="wrap" className={ styles.content }>
			<KpiCard
				Icon={ ShieldHalfIcon }
				label={ __( 'Threats' ) }
				value={ threats.value }
				positive={ threats.positive }
				positiveGain={ threats.positiveGain }
				rising={ threats.rising }
				trendArrow
				series={ threats.series }
				period={ period }
				emptyPlaceholder
				placeholderVariant="rise"
				layout={ KpiLayouts.STACKED }
			/>
			<KpiCard
				// Flag when a country is known; otherwise Flag renders its
				// default placeholder icon (not a globe — that reads as valid).
				iconNode={ <Flag code={ country.code } size={ 18 } /> }
				label={ __( 'Country' ) }
				value={ country.value }
				positive={ country.positive }
				positiveGain={ country.positiveGain }
				trendArrow
				series={ country.series }
				period={ period }
				emptyPlaceholder
				placeholderVariant="hump"
				layout={ KpiLayouts.STACKED }
			/>
			<KpiCard
				// Brand logo for the top browser; unknown browsers fall back to
				// a globe inside getBrowserIconUrl.
				iconNode={
					<img
						src={ getBrowserIconUrl( browser.iconKey ) }
						alt=""
						width={ 18 }
						height={ 18 }
					/>
				}
				label={ __( 'Browser' ) }
				value={ browser.value }
				positive={ browser.positive }
				positiveGain={ browser.positiveGain }
				trendArrow
				series={ browser.series }
				period={ period }
				emptyPlaceholder
				placeholderVariant="ripple"
				layout={ KpiLayouts.STACKED }
			/>
			<KpiCard
				Icon={ ShieldAlertIcon }
				critical
				label={ __( 'Blocked' ) }
				value={ blocked.value }
				positive={ blocked.positive }
				positiveGain={ blocked.positiveGain }
				rising={ blocked.rising }
				trendArrow
				series={ blocked.series }
				period={ period }
				emptyPlaceholder
				placeholderVariant="spike"
				layout={ KpiLayouts.STACKED }
			/>
		</PageContainer>
	);
};
