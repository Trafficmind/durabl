import classNames from 'classnames';
import { NoData } from 'components/NoData';
import { ProgressBar } from 'components/ProgressBar';
import { TruncatedLabel } from '../TruncatedLabel';
import styles from './styles.module.css';

/**
 * Ranked list of `[icon? + label + value]` rows, each over a proportional bar
 * (fill = value / max of the set). The reusable core of BreakdownCard and the
 * browser-share cards. Renders `emptyState` (defaults to <NoData/>) when empty.
 *
 * @param {Object}  props
 * @param {Array}   props.items        `{ label, value, valueText?, secondaryText?, icon?, key? }[]`
 * @param {boolean} [props.spread]     stretch + space-between rows to fill height
 * @param {Node}    [props.emptyState] replaces the default no-data block
 * @param {number}  [props.max]        bar denominator; defaults to the top value
 *                                     (pass 100 when values are already shares)
 * @param           props.className
 * @param           props.unavailable
 */
export const RankedBarList = ( {
	items = [],
	spread = false,
	emptyState,
	unavailable,
	max,
	className,
} ) => {
	if ( items.length === 0 ) {
		return (
			<div className={ classNames( styles.empty, className ) }>
				{ /* A caller-supplied `emptyState` still wins: it is a whole
				     node, not a label, so this cannot swap its wording. */ }
				{ emptyState ?? <NoData unavailable={ unavailable } /> }
			</div>
		);
	}

	const barMax =
		max ?? Math.max( ...items.map( ( item ) => item.value || 0 ), 1 );

	return (
		<div
			className={ classNames(
				styles.list,
				spread && styles.spread,
				className
			) }
		>
			{ items.map( ( item, i ) => (
				<div key={ item.key ?? i } className={ styles.row }>
					<div className={ styles.rowTop }>
						<div className={ styles.labelWrap }>
							{ item.icon && (
								<span className={ styles.icon }>
									{ item.icon }
								</span>
							) }
							<TruncatedLabel
								bare
								text={ item.label }
								className={ styles.label }
							/>
						</div>
						<span className={ styles.value }>
							{ item.valueText ?? item.value }
							{ item.secondaryText && (
								<span className={ styles.secondaryValue }>
									{ ` · ${ item.secondaryText }` }
								</span>
							) }
						</span>
					</div>
					<ProgressBar value={ item.value || 0 } max={ barMax } />
				</div>
			) ) }
		</div>
	);
};
