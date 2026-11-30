import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { useLicenseQuery } from 'hooks/useLicense';
import { isConnected } from 'lib/installationState';

// Cached reads only: the certificate offer and the page gate own the requests.
const PASSIVE_STATUS = { enabled: false };
const PASSIVE_LICENSE = { refetchOnMount: false };

// Nothing to buy yet: the gate reason is withheld, so the Upgrade button
// renders nothing, and the money-back line that goes with a purchase goes too.
const NO_PURCHASE = { reason: null, capability: null, guarantee: null };

/**
 * The purchase the locked page's upsell offers. Without an account the
 * certificate offer above it already names "Connect account" as the first
 * step, and no plan can be bought before it, so the upsell keeps its checklist
 * and drops the Upgrade button rather than offer a second, contradicting first
 * step.
 *
 * @param {Object}      root0
 * @param {string|null} root0.reason     the page gate's reason.
 * @param {string|null} root0.capability the page gate's capability.
 * @return {Object} `PremiumUpsellModal`'s `reason`, `capability` and, without
 *                  an account, `guarantee`.
 */
export const useSslTlsUpsell = ( { reason, capability } ) => {
	const { data: status } = useInstallationStatusQuery( PASSIVE_STATUS );
	const { data: license } = useLicenseQuery( PASSIVE_LICENSE );

	return isConnected( { status, license } )
		? { reason, capability }
		: NO_PURCHASE;
};
