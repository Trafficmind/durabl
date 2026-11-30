import { __ } from 'lib/i18n';
import { isAccountSurface } from 'lib/accountSurface';
import { isMultisite } from 'lib/networkScope';

/**
 * Who can turn the method back on, for a viewer the notice offers no button to.
 *
 * On a network the switch is the network administrator's, so a subsite screen names
 * them. On a single site it is the site administrator's, and the viewer without the
 * button is an account that administers nothing — naming a network there would point
 * at something that does not exist. A front-end page says neither: the account holder
 * reading it administers nothing.
 *
 * @return {string|null} the sentence, or null where none is shown
 */
export const featureOffHint = () => {
	if ( isAccountSurface() ) {
		return null;
	}

	return isMultisite()
		? __( 'Only a network administrator can change this for the network' )
		: __( 'Only a site administrator can change this' );
};
