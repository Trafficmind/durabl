import { TruncatedLabel } from 'components/TruncatedLabel';
import styles from './styles.module.css';

/**
 * KPI tile (Figma 3337:14368): icon box + label over the headline value. A
 * bordered surface inside the Traffic source card, not a card of its own.
 *
 * @param {Object} props
 * @param {Node}   props.icon  rendered glyph (18px, currentColor)
 * @param {string} props.label metric name
 * @param {string} props.value formatted headline value
 */
export const CdnStatCard = ( { icon, label, value } ) => (
	<div className={ styles.tile }>
		<div className={ styles.head }>
			<span className={ styles.iconBox }>{ icon }</span>
			<TruncatedLabel bare className={ styles.label } text={ label } />
		</div>
		<span className={ styles.value }>{ value }</span>
	</div>
);
