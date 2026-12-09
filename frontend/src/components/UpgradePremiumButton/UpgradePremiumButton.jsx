import { __, sprintf } from 'lib/i18n';
import { canManageNetwork } from 'lib/networkScope';
import { useAddonFor } from 'hooks/useAddonCatalog';
import {
	useHeldByAnotherAccount,
	useReconnectRequired,
} from 'hooks/useLicense';
import { reconnectUrl } from 'lib/installationState';
import { ZapRoundedIcon } from 'assets/icons';
import styles from './styles.module.css';

const { adminUrls = {} } = window.durabl ?? {};

// CTA target: the Plans page, where every paywall leads.
const plansUrl = adminUrls.plans ?? 'admin.php?page=durabl-plans';
const RECONNECT_LABEL = __( 'Reconnect account' );

/**
 * Gradient premium CTA pill (Figma 108:6237) — a distinct style from the shared
 * `Button` component, so it isn't built on top of it. Driven by the gate
 * `reason` and `capability` (see `hooks/useFeatureGate`):
 *   - the add-on granting `capability` is in the panel's catalog → "Get {name}";
 *   - otherwise the two backend entitlement states: `needsSubscription` (no paid
 *     add-on) → "Upgrade to Premium", `needsFeature` (another add-on is held) →
 *     "Add to Subscription";
 *   - whatever the reason, "Reconnect account" to Settings while the panel
 *     rejects the token (`useReconnectRequired()`): the licence then reads free
 *     although the subscription may be paid, and a purchase could not complete;
 *   - nothing while the plan is another account's (`useHeldByAnotherAccount()`):
 *     that account changes it, and the checkout would refuse a purchase.
 *
 * Renders nothing when `reason` is `null` (the page is unlocked), and nothing for
 * a user who cannot manage the network — the subscription is bought once for
 * every site, so the CTA would lead them to a page they cannot open. Every label
 * but the reconnect leads to the Plans page.
 *
 * @param {Object}                                  root0
 * @param {'needsSubscription'|'needsFeature'|null} root0.reason       gate reason.
 * @param {string|null}                             [root0.capability] the capability the gate asked for.
 */
export const UpgradePremiumButton = ( { reason, capability = null } ) => {
	const reconnect = useReconnectRequired();
	// Another account's key: that account changes the plan, and a purchase here
	// would be refused, so nothing is sold (the surface around says why).
	const elsewhere = useHeldByAnotherAccount();
	const addon = useAddonFor(
		reason && ! reconnect && ! elsewhere ? capability : null
	);

	if ( ! reason || ! canManageNetwork() || elsewhere ) {
		return null;
	}

	let label = __( 'Upgrade to Premium' );
	if ( reconnect ) {
		label = RECONNECT_LABEL;
	} else if ( addon ) {
		/* translators: %s: add-on name, e.g. "Edge Protection". */
		label = sprintf( __( 'Get %s' ), addon.name );
	} else if ( reason === 'needsFeature' ) {
		label = __( 'Add to Subscription' );
	}

	return (
		<a
			className={ styles.button }
			href={ reconnect ? reconnectUrl() : plansUrl }
		>
			<ZapRoundedIcon size={ 20 } />
			<span>{ label }</span>
		</a>
	);
};
