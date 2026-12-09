import { isConnected } from 'lib/installationState';

/**
 * Whether the installation is known not to be connected to a Trafficmind
 * account: false while neither the status nor the licence bootstrap has
 * answered, so a row or a hint about the unconnected case never flashes on a
 * connected site.
 *
 * @param {Object} root0
 * @param {Object} [root0.status]  `installationStatus` payload.
 * @param {Object} [root0.license] `license` payload.
 * @return {boolean} Known to have no account.
 */
export const knownWithoutAccount = ( { status, license } ) =>
	( null !== ( status ?? null ) || null !== ( license ?? null ) ) &&
	! isConnected( { status, license } );

/**
 * Whether a check that a connected account covers waits for a consent: the
 * site is known to have no account and the consent read answered it is not
 * granted. A consent not read yet, or a failed read, claims nothing.
 *
 * @param {Object} root0
 * @param {Object} [root0.status]   `installationStatus` payload.
 * @param {Object} [root0.license]  `license` payload.
 * @param {Object} [root0.consents] `GET /consent` payload.
 * @param {string} root0.agreement  The consent's key.
 * @return {boolean} The check needs an account or the consent.
 */
export const waitsForConsentWithoutAccount = ( {
	status,
	license,
	consents,
	agreement,
} ) =>
	knownWithoutAccount( { status, license } ) &&
	undefined !== consents &&
	null !== consents &&
	true !== consents[ agreement ]?.granted;
