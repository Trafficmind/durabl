import { __ } from 'lib/i18n';

import { DisabledFieldset } from 'components/DisabledFieldset';
import { useGate } from 'hooks/useFeatureGate';
import { useGatedPageLicenseSync } from 'lib/licenseSync';
import { PAGE_GATES } from 'lib/pageGates';
import { EncryptionModeSettings } from './overview/components/EncryptionModeSettings';
import { SslLabsSection } from './overview/components/SslLabsSection';
import { CertificateChainCard } from './overview/components/CertificateChainCard';
import { SslCertificateOffer } from './overview/components/SslCertificateOffer';
import { ForceHttpsCard } from './certificates/components/ForceHttpsCard';
import { HttpsTlsConnectionsCard } from './certificates/components/HttpsTlsConnectionsCard';
import { useCertificatePendingNotice } from './certificates/hooks/useCertificatePendingNotice';
import { useSslTlsUpsell } from './hooks/useSslTlsUpsell';
import { PageHeader } from 'components/PageHeader';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';
import {
	EdgePendingNotice,
	showsEdgePendingNotice,
} from 'components/EdgePendingNotice';
import { PremiumUpsellModal } from 'components/PremiumUpsellModal';

import styles from './SslTls.module.css';

// The SSL Health section needs no subscription. While the page is locked it
// renders above the gated block, clear of the upsell.
export const SslTls = () => {
	const { unlocked, reason, capability, loading } = useGate(
		PAGE_GATES.sslTls.requires
	);
	// A gated screen always re-reads the license, so a just-bought (or
	// cancelled) add-on shows here without the page-load sync's 60s window.
	useGatedPageLicenseSync();
	useCertificatePendingNotice();
	const purchase = useSslTlsUpsell( { reason, capability } );

	if ( loading ) {
		return null;
	}

	return (
		<PageContainer direction="column">
			<PageHeader
				title={ __( 'SSL/TLS' ) }
				subtitle={ __(
					'Manage SSL certificates, TLS settings and HTTPS behavior'
				) }
				headClassName={ styles.head }
				showPeriod={ false }
				actions={
					<DisabledFieldset disabled={ ! unlocked }>
						<ForceHttpsCard />
					</DisabledFieldset>
				}
			/>

			<PageErrorBanner feature={ __( 'SSL/TLS' ) } />

			{ /* Every setting on this page is the edge zone's (TM-2909). */ }
			{ showsEdgePendingNotice( 'sslTls', { unlocked } ) && (
				<EdgePendingNotice />
			) }

			<SslCertificateOffer />

			{ /* SSL Labs' report and the certificate chain read from it are
			     this plugin's own checks, so a missing subscription locks
			     neither: both show this site's own report, or empty values
			     before its first check, never a sample. */ }
			{ reason && <SslLabsSection /> }
			{ reason && (
				<PageContainer wrap="wrap">
					<CertificateChainCard />
				</PageContainer>
			) }

			{ /* A plain block, not a flex column: the locked `min-height` must
			     only reserve room below the sections. On a flex column it became
			     the container's size and was shared out between the sections'
			     `flex: 1 1 0` rows, pushing the traffic cards down. */ }
			<div
				className={ `${ styles.gateWrap }${
					reason ? ` ${ styles.gateWrapGated }` : ''
				}` }
			>
				<PageContainer direction="column">
					<DisabledFieldset disabled={ ! unlocked }>
						{ ! reason && <SslLabsSection /> }

						<HttpsTlsConnectionsCard />

						<PageContainer wrap="wrap">
							{ ! reason && <CertificateChainCard /> }
							<EncryptionModeSettings />
						</PageContainer>
					</DisabledFieldset>
				</PageContainer>
				{ reason && (
					<PremiumUpsellModal
						{ ...purchase }
						title={ __( 'Unlock SSL/TLS' ) }
						subtitle={ __( 'Protect your site with HTTPS' ) }
						features={ [
							__( 'Encryption mode control' ),
							__( 'Minimum TLS version and TLS 1.3' ),
							__( 'Automatic HTTPS rewrites' ),
							__( 'SSL traffic analytics' ),
						] }
					/>
				) }
			</div>
		</PageContainer>
	);
};
