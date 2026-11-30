import MetricsCards from '../components/MetricsCards';
import RequestsTrend from '../components/RequestsTrend';
import ScoreDistribution from '../components/ScoreDistribution';
import BlockedByCountry from '../components/BlockedByCountry';
import { useBotDetectionAnalytics } from './hooks/useBotDetectionAnalytics';
import { __ } from 'lib/i18n';
import { DomainLinkNotice } from 'components/DomainLinkNotice';
import { PageContainer } from 'components/PageContainer';

import styles from './styles.module.css';

/**
 * @param {Object} props
 * @param {string} props.period selected period — the pill lives in the
 *                              shared page header (AiBotDetection.jsx)
 */
export const BotDetectionAnalytics = ( { period } ) => {
	// While the edge serves none of the sites yet (TM-2909) the charts are
	// unavailable and the notice names the step left — the same layout as an
	// unlinked domain.
	const { analytics, notProxied, unavailable, hasData } =
		useBotDetectionAnalytics( {
			period,
		} );

	return (
		<>
			{ notProxied && (
				<DomainLinkNotice
					text={ __( 'Proxy your domain to use AI Bot Detection' ) }
					action={ __( 'Finish domain setup' ) }
				/>
			) }

			<MetricsCards analytics={ analytics } period={ period } />

			<PageContainer wrap="wrap">
				<div className={ styles.trendCol }>
					<RequestsTrend
						analytics={ analytics }
						period={ period }
						unavailable={ unavailable }
					/>
				</div>
				<div className={ styles.scoreCol }>
					<ScoreDistribution
						analytics={ analytics }
						unavailable={ unavailable }
					/>
				</div>
			</PageContainer>

			<BlockedByCountry
				analytics={ analytics }
				unavailable={ unavailable }
				hasData={ hasData }
			/>
		</>
	);
};
