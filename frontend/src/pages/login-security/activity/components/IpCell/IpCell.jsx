import { getCountryName } from 'lib/countries';
import { Flag } from 'components/Flag';
import { GlobeIcon } from 'assets/icons';
import { TruncatedLabel } from 'components/TruncatedLabel';

import styles from './styles.module.css';

// GlobeIcon's frame cropped to its circle plus the stroke, so a 22px globe
// is 22px edge to edge like the flags beside it.
const GLOBE_FLAG_BOX = '4.75 4.75 16.5 16.5';

/**
 * An IP address of the Login activity table: the country's 22px flag 12px
 * before the address (Figma 11314:260922), or the globe Live Traffic shows where
 * there is no country — a private or unresolved address.
 *
 * @param {Object} props
 * @param {string} [props.ip]      the address; the dash without one
 * @param {string} [props.country] ISO 3166-1 alpha-2, or empty for the globe
 */
export const IpCell = ( { ip, country } ) => (
	<span className={ styles.ip }>
		{ country ? (
			<Flag
				code={ country }
				size={ 22 }
				label={ getCountryName( country ) }
			/>
		) : (
			<GlobeIcon
				size={ 22 }
				viewBox={ GLOBE_FLAG_BOX }
				className={ styles.globe }
			/>
		) }
		<TruncatedLabel bare className={ styles.text } text={ ip || '—' } />
	</span>
);
