import { canManageNetwork } from 'lib/networkScope';
import { DisabledFieldset } from 'components/DisabledFieldset';

/**
 * Makes a page inert for a user who may not change what the network shares.
 * Renders its children untouched for anyone who may — which is always the case
 * on single-site.
 *
 * The REST routes are what refuse the write; this keeps the page from offering a
 * control that would only come back 403.
 *
 * @param root0          Props.
 * @param root0.children The page content to gate.
 */
export const NetworkReadOnly = ( { children } ) => {
	if ( canManageNetwork() ) {
		return children;
	}

	return <DisabledFieldset disabled>{ children }</DisabledFieldset>;
};
