import { useLicenseQuery } from 'hooks/useLicense';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import {
	hasDomainConflict,
	connectionRecoveryUrl,
	isCopy,
	needsReconnect,
} from 'lib/installationState';
import { AccountKeys, accountView } from 'lib/statusStrip';

const { adminUrls = {} } = window.durabl ?? {};

// The account is read the way the status strip reads it: from the bootstrap
// seed, with no request of its own.
const PASSIVE = { enabled: false };

// What the block says about the connection.
export const HeaderAccountStates = {
	CONNECTED: 'connected',
	// Connected, but the token was rejected or the panel flagged suspicious
	// activity: connecting again is the fix.
	RECONNECT: 'reconnect',
	// Connected, but the panel flagged a domain conflict: reconnecting changes
	// nothing there, so disconnecting is the way out.
	DISCONNECT: 'disconnect',
	// Possibly connected from a copy of the connected site (`isCopy()`): the
	// connection recovery form tells a copy from the connected site.
	COPY: 'copy',
	DISCONNECTED: 'disconnected',
};

/**
 * Which state the account block shows, pure so it is tested without a render.
 *
 * @param {Object} root0
 * @param {Object} root0.status  `installationStatus` payload.
 * @param {Object} root0.license `license` payload.
 * @return {string} One of {@link HeaderAccountStates}.
 */
export const headerAccountState = ( { status, license } ) => {
	if ( AccountKeys.DISCONNECTED === accountView( { status, license } ).key ) {
		return HeaderAccountStates.DISCONNECTED;
	}

	if ( isCopy( { status } ) ) {
		return HeaderAccountStates.COPY;
	}

	if ( hasDomainConflict( { status } ) ) {
		return HeaderAccountStates.DISCONNECT;
	}

	return needsReconnect( { status, license } )
		? HeaderAccountStates.RECONNECT
		: HeaderAccountStates.CONNECTED;
};

/**
 * The Trafficmind account block beside every page title (Figma 9749:120648).
 */
export const useHeaderAccount = () => {
	const { data: status } = useInstallationStatusQuery( PASSIVE );
	const { data: license } = useLicenseQuery( PASSIVE );

	const state =
		status && license ? headerAccountState( { status, license } ) : null;

	return {
		state,
		// Sent to a network administrator only; a reconnect or a disconnect keeps
		// its label.
		email:
			HeaderAccountStates.CONNECTED === state
				? status.account_email ?? ''
				: '',
		// A copy is led to the recovery form, never to the account controls.
		accountUrl:
			HeaderAccountStates.COPY === state
				? connectionRecoveryUrl()
				: adminUrls.settings,
	};
};
