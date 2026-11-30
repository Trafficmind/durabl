import { PageErrorBanner } from 'components/PageErrorBanner';

import { LoginSecurityPasskeys } from '../login-security/passkeys';
import { LoginSecurityMy2fa } from '../login-security/my2fa';
import { ACCOUNT_SECTIONS, accountSection } from './sections';

import styles from './styles.module.css';

const SECTIONS = {
	[ ACCOUNT_SECTIONS.PASSKEYS ]: LoginSecurityPasskeys,
	[ ACCOUNT_SECTIONS.TWO_FACTOR ]: LoginSecurityMy2fa,
};

/**
 * One of the account's own sections on a front-end page — the Login Security tab of the
 * same name, unchanged, with the reason a read failed above it.
 *
 * @param {Object} props
 * @param {string} props.section the container's `data-section`
 */
export const AccountSecurity = ( { section } ) => {
	const Section = SECTIONS[ accountSection( section ) ];

	if ( ! Section ) {
		return null;
	}

	return (
		<div className={ styles.layout }>
			<PageErrorBanner />
			<Section />
		</div>
	);
};
