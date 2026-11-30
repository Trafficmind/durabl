import { __ } from 'lib/i18n';
import { KeyRoundIcon } from 'assets/icons';

import { FeatureOffNotice } from '../../components/FeatureOffNotice';
import { RequirementNotice } from '../../components/RequirementNotice';
import { PasskeyList } from '../components/PasskeyList';
import { SignInMethodCard } from '../components/SignInMethodCard';
import { PasskeyUsers } from '../components/PasskeyUsers';
import { useLoginSecurityPasskeys } from './hooks/useLoginSecurityPasskeys';

import styles from './styles.module.css';

/**
 * Login Security → Passkeys. Everything on it is the signed-in account's own.
 *
 * While the installation offers no passkeys the list stays — the credentials on file
 * are the account's and renaming or removing one is still open, exactly as the routes
 * have it — and only "Add passkey" goes inert, with the notice above saying why. A role
 * that withdraws passkeys gets the same list without "Add passkey"; a role that
 * requires one the account lacks gets the deadline or lock-out panel above it.
 */
export const LoginSecurityPasskeys = () => {
	const {
		showFeatureOff,
		requirementPanel,
		showSignInPreference,
		onManageSettings,
		showUsers,
	} = useLoginSecurityPasskeys();

	return (
		<div className={ styles.layout }>
			{ showFeatureOff && (
				<FeatureOffNotice
					icon={ <KeyRoundIcon size={ 28 } /> }
					title={ __( 'Passkeys are turned off for this site' ) }
					onManage={ onManageSettings }
				>
					{ __(
						'Nobody can register or sign in with a passkey right now. Passkeys already on file are kept and work again as soon as they are turned back on.'
					) }
				</FeatureOffNotice>
			) }
			<RequirementNotice panel={ requirementPanel } />
			<PasskeyList />
			{ showSignInPreference && <SignInMethodCard /> }
			{ showUsers && <PasskeyUsers /> }
		</div>
	);
};
