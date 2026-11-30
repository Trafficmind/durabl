import { __ } from 'lib/i18n';
import { LockClosedIcon } from 'assets/icons';
import styles from './styles.module.css';

/**
 * "Premium" pill (Figma 10406:63649) — lock glyph + label, marking a surface whose
 * data is a paid add-on.
 *
 * It is also the affordance that makes a locked surface's *sample* data honest:
 * gated blocks render preview fixtures (see `lib/premiumPreview`), and on a
 * surface whose lock overlay only appears on hover those figures would
 * otherwise read as the site's own. Started life as the scan page's
 * `ScanPremiumBadge`; promoted here once the dashboard's CDN block needed the
 * same marker.
 */
export const PremiumBadge = () => (
	<span className={ styles.tmPremiumBadge }>
		<LockClosedIcon size={ 16 } strokeWidth={ 0.75 } />
		<span>{ __( 'Premium' ) }</span>
	</span>
);
