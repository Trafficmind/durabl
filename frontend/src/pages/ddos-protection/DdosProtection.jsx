import { __ } from 'lib/i18n';

import { ArrowRightIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { PageContainer } from 'components/PageContainer';
import { PageHeader } from 'components/PageHeader';

import { StopAttacks } from './components/StopAttacks';
import { HowItWorks } from './components/HowItWorks';
import { ProtectionLayers } from './components/ProtectionLayers';
import { GlobalNetwork } from './components/GlobalNetwork';
import { InfrastructurePartners } from './components/InfrastructurePartners';
import { useDdosProtection } from './hooks/useDdosProtection';

import styles from './ddos-protection.module.css';

/**
 * DDoS Protection (design canvas "DDoS Protection · New layout"): what the
 * Trafficmind edge does against attacks, and the way to turn it on — or, once
 * the edge serves the site, that it is on. A plan that already includes the
 * edge is led to finish the domain setup instead of to a purchase.
 */
export const DdosProtection = () => {
	const { enableUrl, active, offer, finishUrl, reconnectHref } =
		useDdosProtection();
	// Both labels are translated unconditionally and only the result is
	// chosen, so the minifier cannot fold the two calls into one.
	const enableLabel = __( 'Enable DDoS Protection' );
	const finishLabel = __( 'Finish domain setup' );
	const reconnectLabel = __( 'Reconnect account' );
	const cta =
		( reconnectHref && { href: reconnectHref, label: reconnectLabel } ) ||
		( offer && { href: enableUrl, label: enableLabel } ) ||
		( finishUrl && { href: finishUrl, label: finishLabel } ) ||
		null;

	return (
		<PageContainer
			direction="column"
			align="stretch"
			className={ styles.page }
		>
			<PageHeader
				title={
					<span className={ styles.titleRow }>
						{ __( 'DDoS Protection' ) }
						{ active && (
							<span className={ styles.active }>
								{ __( 'Active' ) }
							</span>
						) }
					</span>
				}
				subtitle={ __(
					'Mitigate network and application-layer attacks before they reach your site'
				) }
				showPeriod={ false }
				headClassName={ styles.head }
				actionsClassName={ styles.actionsSlot }
				actions={
					// The button set's m accent main with a trailing arrow
					// (Figma 11418:310161).
					cta && (
						<Button
							size="lg"
							className={ styles.cta }
							href={ cta.href }
							trailingIcon={
								<ArrowRightIcon
									width={ 20 }
									height={ 20 }
									strokeWidth="1.56"
								/>
							}
						>
							{ cta.label }
						</Button>
					)
				}
			/>
			<StopAttacks />
			<HowItWorks />
			<ProtectionLayers />
			<GlobalNetwork />
			<InfrastructurePartners />
		</PageContainer>
	);
};
