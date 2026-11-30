import classNames from 'classnames';
import styles from './styles.module.css';

/**
 * Thin proportional bar (8px track + blue fill). Pass either a ready `percent`
 * or a `value`/`max` pair. Shared by RankedBarList and the country share table.
 *
 * @param {Object} props
 * @param {number} [props.percent]       fill width 0–100 (takes precedence)
 * @param {number} [props.value]         numerator when deriving from value/max
 * @param {number} [props.max]           denominator when deriving from value/max
 * @param {string} [props.className]     extra class on the track (e.g. flex sizing)
 * @param {string} [props.fillClassName] extra class on the fill (e.g. another tone)
 */
export const ProgressBar = ( {
	percent,
	value = 0,
	max = 1,
	className,
	fillClassName,
} ) => {
	const raw = percent != null ? percent : ( value / ( max || 1 ) ) * 100;
	const width = Math.max( 0, Math.min( 100, Math.round( raw ) ) );

	return (
		<div className={ classNames( styles.track, className ) }>
			<div
				className={ classNames( styles.fill, fillClassName ) }
				style={ { width: `${ width }%` } }
			/>
		</div>
	);
};
