import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { PageCard } from 'components/PageCard';

import { useManageSettings } from '../../../hooks/useManageSettings';

/**
 * What the tab shows in place of the method choice while the account's roles
 * withdraw 2FA and no factor is on file: the setup route would refuse, so no setup
 * control is offered. An account that already has a factor keeps `ProtectedCard`.
 * A viewer who may change the policy is offered the settings.
 */
export const UnavailableCard = () => {
	const onManageSettings = useManageSettings();

	return (
		<PageCard
			basis="100%"
			size="lg"
			title={ __(
				'Two-factor authentication is not available for your account'
			) }
			subtitle={ __(
				'Your role does not offer two-factor authentication. Ask a site administrator if you need it.'
			) }
			persistentActions={
				// No frame draws it: the set's m, as every card action on the
				// tab is.
				onManageSettings && (
					<Button size="lg" onClick={ onManageSettings }>
						{ __( 'Manage Login Security settings' ) }
					</Button>
				)
			}
		/>
	);
};
