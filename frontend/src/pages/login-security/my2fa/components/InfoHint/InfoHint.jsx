import { CircleInfoIcon } from 'assets/icons';
import styles from './styles.module.css';

/**
 * The backup codes dialogs' note (Figma 11525:324168, 11639:104635): an info glyph
 * 8px before its lines of B 16/reg, all in Text/Secondary. Each line starts its own
 * row, as the design breaks them, and wraps on its own when the dialog is narrower.
 *
 * @param {Object}   props
 * @param {string[]} props.lines
 */
export const InfoHint = ( { lines } ) => (
	<p className={ styles.hint }>
		{ /* Figma draws the lucide glyph at 1.3 on a 20px grid: 1.56 on its own 24. */ }
		<CircleInfoIcon size={ 20 } strokeWidth={ 1.56 } aria-hidden="true" />
		<span className={ styles.lines }>
			{ lines.map( ( line ) => (
				<span key={ line }>{ line }</span>
			) ) }
		</span>
	</p>
);
