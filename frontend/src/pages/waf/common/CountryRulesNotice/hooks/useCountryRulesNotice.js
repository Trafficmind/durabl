import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import {
	countryRulesNotice,
	countryRulesUnenforced,
} from 'lib/countryDetection';
import { canManageNetwork } from 'lib/networkScope';
import { useWafEnforcementQuery } from 'hooks/useWafEnforcement';

const { adminUrls = {} } = window.durabl ?? {};
const SETTINGS_URL = adminUrls.settings ?? 'admin.php?page=durabl-settings';

/**
 * The country-rule warning for the WAF page, or null while country rules on
 * screen are enforced — see `countryRulesUnenforced` for when they are not.
 *
 * @return {?{message: string, hint: ?string, actionLabel: ?string, href: ?string}} Notice copy.
 */
export const useCountryRulesNotice = () => {
	const { data: status } = useInstallationStatusQuery();
	const { data: enforcement } = useWafEnforcementQuery();

	return countryRulesUnenforced( status, enforcement )
		? countryRulesNotice( canManageNetwork(), SETTINGS_URL )
		: null;
};
