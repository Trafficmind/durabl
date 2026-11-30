import { __ } from 'lib/i18n';
import { ShieldAlertIcon } from 'assets/icons';
import { useExpiredSubscriptionNotice } from './hooks/useExpiredSubscriptionNotice';
import styles from './styles.module.css';

/**
 * Names the `complementary` landmark, so the banner is reachable by landmark
 * navigation instead of just sitting in reading order. A constant is enough: one
 * notice mounts per root by construction (Settings opts out of it entirely).
 */
const TITLE_ID = 'tm-expired-subscription-notice-title';

/**
 * Persistent global notice for a confirmed expired subscription on this site.
 * State and data loading live in the business hook; this component only renders.
 *
 * Deliberately **not** `role="alert"`. That is an assertive live region, which
 * would interrupt a screen reader on every admin page load with the same
 * sentence — and would do it unreliably, since live regions announce changes
 * made *after* the region exists, not content present at first render. It also
 * overrode the `<aside>` landmark. This is a standing state, not an event: the
 * banner is visible, first in reading order, and now a named landmark.
 */
export const ExpiredSubscriptionNotice = () => {
	const { visible, settingsUrl, zoneStillDelegated } =
		useExpiredSubscriptionNotice();

	if ( ! visible ) {
		return null;
	}

	return (
		<aside className={ styles.notice } aria-labelledby={ TITLE_ID }>
			<span className={ styles.icon } aria-hidden="true">
				<ShieldAlertIcon size={ 24 } />
			</span>
			<div className={ styles.copy }>
				<p className={ styles.title } id={ TITLE_ID }>
					{ __( 'Subscription has expired' ) }
				</p>
				<p className={ styles.description }>
					{ __(
						'Your subscription has ended. The local Durabl firewall keeps protecting this site; edge protection, CDN and caching are off.'
					) }
				</p>
				{ zoneStillDelegated && (
					<p className={ styles.description }>
						{ __(
							'Your domain is still linked to Trafficmind, and unlinking it does not move its DNS. If its nameservers point to Trafficmind, export a copy of its DNS records from the DNS page before you change them or unlink the domain — once unlinked, the records can no longer be viewed or exported without an active subscription.'
						) }
					</p>
				) }
			</div>
			{ settingsUrl && (
				<a className={ styles.action } href={ settingsUrl }>
					{ __( 'Manage subscription' ) }
				</a>
			) }
		</aside>
	);
};
