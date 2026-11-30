import { GlobeIcon } from 'assets/icons';

import styles from './styles.module.css';

/**
 * The icon of a list's "Others" row — every country or browser not listed by
 * name: a white globe on an accent disc, the size of a row's flag or logo
 * (Figma 8788:98460).
 */
export const OthersIcon = () => (
	<span className={ styles.globe } aria-hidden="true">
		<GlobeIcon size={ 20 } strokeWidth={ 1.17 } />
	</span>
);
