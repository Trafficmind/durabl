import { __ } from 'lib/i18n';

import { PageHeader } from 'components/PageHeader';
import { AnalyticsSourceNote } from 'components/AnalyticsSourceNote';
import { PremiumLockSection } from 'components/PremiumLockSection';
import { KpiCards } from '../components/KpiCards';
import { TrafficOverview } from '../components/TrafficOverview';
import { canManageNetwork } from 'lib/networkScope';
import { SecurityScanRow } from '../components/SecurityScanRow';
import { SetupChecklistButton } from '../components/SetupChecklistButton';
import { CrawlControl } from '../components/CrawlControl';
import { FirewallEvents } from '../components/FirewallEvents';
import { TopAttacks } from '../components/TopAttacks';
import { RequestsTrend } from '../components/RequestsTrend';
import { CdnOverview } from '../components/CdnOverview';
import { CdnActivity } from '../components/CdnActivity';
import { useDashboard } from './hooks/useDashboard';
import { useDashboardBotAnalytics } from './hooks/useDashboardBotAnalytics';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';

import styles from './styles.module.css';

export const Dashboard = () => {
	const {
		period,
		setPeriod,
		cdnUnlocked,
		cdnUpgradeReason,
		cdnUpgradeCapability,
		cdnShowPreview,
		botsUnlocked,
		botsUpgradeReason,
		botsUpgradeCapability,
		botsShowPreview,
	} = useDashboard();
	const {
		requestsTrend,
		requestsTrendTotals,
		requestsTrendCounts,
		notProxied,
		unavailable,
	} = useDashboardBotAnalytics( { period } );
	const network = canManageNetwork();
	const botsLock = {
		locked: ! botsUnlocked,
		reason: botsUpgradeReason,
		capability: botsUpgradeCapability,
		title: __( 'AI Bot Analytics' ),
		description: __( 'Review bot traffic, blocks and detection scores' ),
	};

	return (
		<PageContainer direction="column" className={ styles.page }>
			<PageHeader
				title={ __( 'Dashboard' ) }
				subtitle={ __(
					'Monitor your site’s security, traffic and performance'
				) }
				period={ period }
				onPeriodChange={ setPeriod }
				actions={
					<>
						<AnalyticsSourceNote />
						{ network && <SetupChecklistButton /> }
					</>
				}
			/>
			{ /* The CDN and AI bot cards read the edge; one sentence covers both. */ }
			<PageErrorBanner
				domainText={ __( 'Link your domain to see edge statistics' ) }
			/>
			<KpiCards period={ period } />
			{ /* Scanning walks the whole WordPress install, so it is network-scoped;
			     mounting the row on a subsite would only fire queries that 403. */ }
			{ network && <SecurityScanRow /> }
			{ /* Network-only like the scan row: the WAF is one firewall for the
			     network, and the OWASP rule reads are network-scoped. */ }
			{ network && (
				<PageContainer wrap="wrap">
					<div className={ styles.attacksSection }>
						<TopAttacks />
					</div>
					<div className={ styles.eventsSection }>
						<FirewallEvents period={ period } />
					</div>
				</PageContainer>
			) }
			<PageContainer wrap="wrap">
				{ /* Free on every plan (TM-2942), so no lock: the wrapper is only
				     the row's flex item, sized like the Requests Trend lock beside it. */ }
				<div className={ styles.crawlSection }>
					{ /* `auto`, not PageCard's default `0`: inside the wrapper the
					     card is a column flex item, so a zero basis would size it
					     from nothing and the table's `overflow-x: auto` wrapper
					     would scroll the rows vertically instead of the card growing. */ }
					<CrawlControl period={ period } basis="auto" />
				</div>
				{ /* The lock covers Requests Trend alone — Crawl Control beside it
				     is free. */ }
				<PremiumLockSection
					className={ styles.trendSection }
					{ ...botsLock }
				>
					<RequestsTrend
						data={ requestsTrend }
						totals={ requestsTrendTotals }
						counts={ requestsTrendCounts }
						notProxied={ notProxied }
						unavailable={ unavailable }
						showPreview={ botsShowPreview }
					/>
				</PremiumLockSection>
			</PageContainer>
			<TrafficOverview period={ period } />
			<PremiumLockSection
				locked={ ! cdnUnlocked }
				reason={ cdnUpgradeReason }
				capability={ cdnUpgradeCapability }
				title={ __( 'CDN analytics' ) }
				description={ __(
					'Monitor CDN traffic, storage and bandwidth'
				) }
			>
				<PageContainer wrap="wrap">
					<CdnOverview
						period={ period }
						isInitialized={ cdnUnlocked }
						showPreview={ cdnShowPreview }
					/>
					<CdnActivity
						period={ period }
						isInitialized={ cdnUnlocked }
						showPreview={ cdnShowPreview }
					/>
				</PageContainer>
			</PremiumLockSection>
		</PageContainer>
	);
};
