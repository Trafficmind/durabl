import classNames from 'classnames';
import { TruncatedLabel } from 'components/TruncatedLabel';
import styles from './styles.module.css';

/**
 * The Compact board's strip of facts: one bordered row of cells, each a label
 * over its value, the cells sharing the width (wrapping on a narrow screen).
 *
 * @param {Object}        props
 * @param {Array<Object>} props.facts `{ key, label, text, note?, tone? }`
 */
export const FactStrip = ( { facts } ) => (
	<dl className={ styles.strip }>
		{ facts.map( ( item ) => (
			<div key={ item.key } className={ styles.cell }>
				<TruncatedLabel
					as="dt"
					bare
					text={ item.label }
					className={ styles.label }
				/>
				{ /* The tone colours the note, or the value when there is none. */ }
				<dd
					className={ classNames(
						styles.value,
						! item.note && item.tone && styles[ item.tone ]
					) }
				>
					{ item.text }
					{ item.note && (
						<span
							className={ classNames(
								styles.note,
								item.tone && styles[ item.tone ]
							) }
						>
							{ item.note }
						</span>
					) }
				</dd>
			</div>
		) ) }
	</dl>
);
