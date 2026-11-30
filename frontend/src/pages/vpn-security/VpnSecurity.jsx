import { __ } from 'lib/i18n';
import { PageContainer } from 'components/PageContainer';
import { PageHeader } from 'components/PageHeader';

import { CouponOffer } from './components/CouponOffer';
import { AboutVpn } from './components/AboutVpn';
import { RedeemGuide } from './components/RedeemGuide';
import { Benefits } from './components/Benefits';
import { Certifications } from './components/Certifications';
import { DeviceDownloads } from './components/DeviceDownloads';
import { ClaimBanner } from './components/ClaimBanner';

import styles from './styles.module.css';

/**
 * VPN Security — the ApexGuard offer that comes with the plan (design canvas
 * "VPN Security").
 *
 * The coupons are the installation's ApexGuard promo codes, read from the panel
 * (`GET /vpn/promo-codes`) and revealed through it one at a time. The device
 * tiles link to ApexGuard's own pages, opened in a new tab; the closing call to
 * action leads back up to the coupons.
 */
export const VpnSecurity = () => (
	<PageContainer direction="column" className={ styles.page }>
		<PageHeader
			title={ __( 'VPN Security' ) }
			subtitle={ __( 'Protect team connections with ApexGuard VPN' ) }
			showPeriod={ false }
		/>
		<CouponOffer />
		<AboutVpn />
		<RedeemGuide />
		<Benefits />
		<Certifications />
		<DeviceDownloads />
		<ClaimBanner />
	</PageContainer>
);
