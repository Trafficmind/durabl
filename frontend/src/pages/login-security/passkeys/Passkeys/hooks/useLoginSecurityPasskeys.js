import { useManageSettings } from '../../../hooks/useManageSettings';
import { TABS } from '../../../constants';
import { useLoginSecurityTabs } from '../../../tabs';
import { usePasskeysQuery } from '../../../hooks/usePasskeysApi';
import {
	passkeyAccountFrom,
	passkeyRequirementPanel,
	showsFeatureOffNotice,
	showsSignInPreference,
} from '../../passkeyView';

/**
 * The Passkeys tab's composition: the list is always there, the notice only while
 * the installation offers no passkeys, the requirement panel only while the account's
 * roles demand a passkey it does not have, the sign-in preference only once it has
 * something to choose between (see `showsSignInPreference`). Each card owns the rest
 * of its own state.
 */
export const useLoginSecurityPasskeys = () => {
	const { data, isLoading, isError } = usePasskeysQuery();
	const account = passkeyAccountFrom( data, { isLoading, isError } );
	const onManageSettings = useManageSettings();
	const { hasTab } = useLoginSecurityTabs();

	return {
		showFeatureOff: showsFeatureOffNotice( account ),
		requirementPanel: passkeyRequirementPanel( account ),
		showSignInPreference: showsSignInPreference( account ),
		onManageSettings,
		// The users table is the site's administration: where Settings is.
		showUsers: hasTab( TABS.SETTINGS ),
	};
};
