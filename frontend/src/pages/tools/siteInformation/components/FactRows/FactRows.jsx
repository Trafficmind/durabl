import classNames from 'classnames';
import styles from './styles.module.css';

/**
 * The Compact board's label/value rows: a bordered box, a faint rule between
 * the rows, the label on the left and the value beside it.
 *
 * @param {Object}        props
 * @param {Array<Object>} props.rows `{ key, label, text, note?, muted? }`
 */
export const FactRows = ( { rows } ) => (
	<dl className={ styles.rows }>
		{ rows.map( ( row ) => (
			<div key={ row.key } className={ styles.row }>
				<dt className={ styles.label }>{ row.label }</dt>
				<dd
					className={ classNames(
						styles.value,
						row.muted && styles.muted
					) }
				>
					{ row.text }
					{ row.note && (
						<span className={ styles.note }>{ row.note }</span>
					) }
				</dd>
			</div>
		) ) }
	</dl>
);
