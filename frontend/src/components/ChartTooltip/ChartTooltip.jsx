import styles from './styles.module.css';

/**
 * Shared chart tooltip (Figma): a small title line over one or more
 * `dot + text` rows. Pass `valueText`/`dotColor` for a single-value tooltip, or
 * `rows` for a multi-series tooltip (one row per series).
 *
 * @param {Object}  props
 * @param {string}  [props.title]      title line (time, country name, …)
 * @param {string}  [props.valueText]  single value row text (e.g. "6,842")
 * @param {string}  [props.dotColor]   single-row dot colour (defaults to accent)
 * @param {Array}   [props.rows]       multi-series rows: `{ color?, text }[]`
 * @param {boolean} [props.mutedTitle] render the title in the secondary colour
 */
export const ChartTooltip = ( {
	title,
	valueText,
	dotColor,
	rows,
	mutedTitle = false,
} ) => {
	const items =
		rows ??
		( valueText != null ? [ { color: dotColor, text: valueText } ] : [] );

	return (
		<div className={ styles.tooltip }>
			{ title != null && title !== '' && (
				<span
					className={ mutedTitle ? styles.titleMuted : styles.title }
				>
					{ title }
				</span>
			) }
			{ items.map( ( row, i ) => (
				<span key={ i } className={ styles.valueRow }>
					<span
						className={ styles.dot }
						style={
							row.color ? { background: row.color } : undefined
						}
					/>
					<span className={ styles.value }>{ row.text }</span>
				</span>
			) ) }
		</div>
	);
};
