import classNames from 'classnames';
import { LegendMore, LegendMoreLabel } from 'components/ChartLegend';
import { ChartTooltip } from 'components/ChartTooltip';
import { shareOf } from '../../databaseView';
import { useSizeBreakdown } from './hooks/useSizeBreakdown';
import styles from './styles.module.css';

/**
 * A total split into parts: one stacked bar, then a legend entry per part
 * with its size. The colours follow the parts' order unless a part names its
 * own (`series`) — the remainder keeps the grey however large it grows. The
 * legend stays on one row: the parts it has no room for go behind "+N More".
 * Pointing at the bar opens a tooltip with every part's share of the total.
 *
 * @param {Object}        props
 * @param {string}        props.label the bar's accessible name
 * @param {number}        props.total bytes
 * @param {Array<Object>} props.parts `{ key, label, size, series? }`
 */
export const SizeBreakdown = ( { label, total, parts } ) => {
	const {
		entries,
		shown,
		hidden,
		hiddenSize,
		measuring,
		rowRef,
		copyRef,
		copyMoreCount,
		copyMoreSizes,
		tip,
		tipRows,
		handleBarMove,
		handleBarLeave,
	} = useSizeBreakdown( parts, total );
	const dot = ( part ) => (
		<span className={ classNames( styles.dot, styles[ part.series ] ) } />
	);

	return (
		<div className={ styles.breakdown }>
			<div
				className={ styles.bar }
				role="img"
				aria-label={ label }
				onMouseMove={ handleBarMove }
				onMouseLeave={ handleBarLeave }
			>
				{ entries.map( ( part ) => (
					<span
						key={ part.key }
						className={ classNames(
							styles.segment,
							styles[ part.series ]
						) }
						style={ {
							width: `${ shareOf( part.size, total ) }%`,
						} }
					/>
				) ) }
			</div>
			{ /* The legend says the same to assistive technology. */ }
			{ tip && (
				<div
					ref={ tip.ref }
					className={ styles.tip }
					style={ tip.style }
					aria-hidden="true"
				>
					<ChartTooltip rows={ tipRows } />
				</div>
			) }
			<ul
				ref={ rowRef }
				className={ classNames( styles.legend, {
					[ styles.oneRow ]: measuring,
				} ) }
			>
				{ shown.map( ( part ) => (
					<li key={ part.key } className={ styles.item }>
						<span className={ styles.name }>
							{ dot( part ) }
							{ part.label }
						</span>
						<span className={ styles.size }>{ part.sizeText }</span>
					</li>
				) ) }
				{ hidden.length > 0 && (
					<li
						className={ classNames( styles.item, styles.moreFace ) }
					>
						<LegendMore
							items={ hidden.map( ( part ) => ( {
								key: part.key,
								marker: dot( part ),
								text: part.label,
								value: part.sizeText,
							} ) ) }
						/>
						<span className={ styles.size }>{ hiddenSize }</span>
					</li>
				) }
			</ul>
			{ /* Every part at its natural width, for `useRowFit` to measure:
			     laid out but never seen, and only where it can be measured.
			     Outside the list, so the last drawn part stays its last child. */ }
			{ measuring && (
				<span className={ styles.fitCopy } aria-hidden="true">
					<span ref={ copyRef } className={ styles.fitRow }>
						{ entries.map( ( part ) => (
							<span
								key={ part.key }
								className={ styles.fitEntry }
								data-fit-entry=""
							>
								<span className={ styles.name }>
									{ dot( part ) }
									{ part.label }
								</span>
								<span className={ styles.size }>
									{ part.sizeText }
								</span>
							</span>
						) ) }
						<span
							className={ classNames(
								styles.fitEntry,
								styles.moreFace
							) }
							data-fit-more=""
						>
							<LegendMoreLabel count={ copyMoreCount } />
							{ copyMoreSizes.map( ( size, index ) => (
								<span key={ index } className={ styles.size }>
									{ size }
								</span>
							) ) }
						</span>
					</span>
				</span>
			) }
		</div>
	);
};
