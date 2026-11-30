import { PremiumBadge } from 'components/PremiumBadge';
import styles from '../../../scan.module.css';

/**
 * The value of a detail row the server withheld (a signature's matched text and
 * description need Deep File Inspection): the shared Premium pill and nothing else,
 * as on every other locked surface. What it stands for is the wrapper's accessible
 * name and tooltip, not text on the row.
 *
 * @param {Object} root0
 * @param {string} root0.text What the pill stands for, for assistive technology and the tooltip.
 */
export const LockedDetailsValue = ( { text } ) => (
	<span
		className={ styles.srLockedDetails }
		role="img"
		title={ text }
		aria-label={ text }
	>
		<PremiumBadge />
	</span>
);
