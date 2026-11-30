import { useState } from '@wordpress/element';
import { token } from 'lib/colors';
import { providerLogo } from '../providerLogo';
import { providerInitials } from '../providerInitials';

/**
 * What `ProviderMark` draws: the provider's logo while it has one that has not
 * failed to load, otherwise its initials and their colours.
 *
 * @param {*}      id   The row's provider id (Domain Reputation rows).
 * @param {string} name Provider name.
 * @return {Object} `{ logo, onLogoError, initials, background, color }`.
 */
export const useProviderMark = ( id, name ) => {
	// The logo that failed, not a flag: a row that gets another logo draws it.
	const [ failedSrc, setFailedSrc ] = useState( null );
	const found = providerLogo( id, name );
	const logo = found && found.src !== failedSrc ? found : null;
	const { initials, color, dark } = providerInitials( name );
	return {
		logo,
		onLogoError: () => setFailedSrc( logo.src ),
		initials,
		background: color,
		color: dark ? token( 'text-primary' ) : undefined,
	};
};
