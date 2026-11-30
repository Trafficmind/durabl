import { StatusDot } from 'components/StatusDot';
import { Dropdown } from 'components/Dropdown';
import { _n, __, sprintf } from 'lib/i18n';
import { formatShortCount } from 'lib/format';
import { naturalWidth } from 'lib/rowFit';
import { useRowFit } from 'hooks/useRowFit';
import { TruncatedLabel } from '../TruncatedLabel';
import { entryMinWidth, stackedOverflow } from './stackedOverflow';
import { emptyEntryName } from './emptyEntryName';
import styles from './styles.module.css';

const px = ( value ) => parseFloat( value ) || 0;

// Every entry after the first is inset and ruled (`.stackedItem +
// .stackedItem`); the second drawn one (an entry or "+N More") says by how
// much. With one drawn there is none to read, and the count needs none.
const entryInset = ( row ) => {
	const second = row.children[ 1 ];
	if ( ! second ) {
		return 0;
	}
	const style = window.getComputedStyle( second );
	return px( style.paddingLeft ) + px( style.borderLeftWidth );
};

const entrySeparator = ( row ) =>
	px( window.getComputedStyle( row ).columnGap ) + entryInset( row );

// The figure whole, the name whole up to its cap.
const measuredEntryMinWidth = ( entry ) =>
	entryMinWidth( {
		labelLine: naturalWidth( entry.querySelector( '[data-fit-line]' ) ),
		labelText: naturalWidth( entry.querySelector( '[data-fit-name]' ) ),
		value: naturalWidth( entry.querySelector( '[data-fit-value]' ) ),
	} );

/**
 * The "+N More" trigger's face: the underlined muted count, with no dot.
 * Drawn by `LegendMore`, and by a measuring copy that needs its width.
 *
 * @param {Object} props
 * @param {number} props.count entries behind it
 */
export const LegendMoreLabel = ( { count } ) => (
	<span className={ styles.more }>
		<span className={ styles.moreLabel }>
			{ sprintf(
				/* translators: %d: number of legend items not shown */
				_n( '+%d More', '+%d More', count ),
				count
			) }
		</span>
	</span>
);

/**
 * "+N More" (Figma: Traffic Activity): the entries a one-row legend has no
 * room for, opened as a 280px list — each row its marker, its name and its
 * figure. Shared by every chart legend drawn as a row, so the hidden entries
 * read the same everywhere.
 *
 * @param {Object} props
 * @param {Array}  props.items `{ key, marker, text, value }[]`; `marker` is the
 *                             entry's own dot
 */
export const LegendMore = ( { items } ) => (
	// fixedMenu: `align` only applies to a fixed menu, and right-aligned the
	// list stays inside the card instead of running past its edge.
	<Dropdown
		fixedMenu
		align="right"
		menuClassName={ styles.moreMenu }
		trigger={
			<button type="button" className={ styles.moreButton }>
				<LegendMoreLabel count={ items.length } />
			</button>
		}
	>
		{ () => (
			<ul className={ styles.moreList }>
				{ items.map( ( item ) => (
					<li key={ item.key } className={ styles.moreRow }>
						{ item.marker }
						<TruncatedLabel
							bare
							className={ styles.moreName }
							text={ item.text }
						/>
						<span className={ styles.moreValue }>
							{ item.value }
						</span>
					</li>
				) ) }
			</ul>
		) }
	</Dropdown>
);

/**
 * Single legend entry: dot + text. Exported for layouts that arrange their
 * own entries (e.g. the Cache status two-column legend). Pass `label`/`value`
 * instead of children when the row must shrink gracefully — the label
 * truncates with an ellipsis while the value always stays intact.
 *
 * @param {Object} props
 * @param {string} props.color      dot colour
 * @param {string} [props.label]    truncatable name part
 * @param {string} [props.value]    never-truncated value part
 * @param {Node}   [props.children] plain entry text (no truncation)
 */
export const LegendItem = ( { color, label, value, children } ) => (
	<span className={ styles.item }>
		<StatusDot color={ color } />
		{ label != null ? (
			<>
				{ /* The full text on hover when the ellipsis cuts it. */ }
				<TruncatedLabel
					bare
					className={ styles.label }
					text={ label }
				/>
				{ value != null && (
					<span className={ styles.value }>{ value }</span>
				) }
			</>
		) : (
			children
		) }
	</span>
);

/**
 * Legend entry with its figure on a line of its own under the label, aligned
 * with the label text rather than the dot (Dashboard Requests Trend / CDN
 * Activity). The label shrinks with an ellipsis when the row runs out of
 * room. While `isEmpty` the entry keeps its name (a placeholder with none
 * reads "No data") and its figure goes: the value line is either dropped or,
 * with `reserveValue`, kept blank so the legend stays as tall as with data.
 *
 * @param {Object}  props
 * @param {string}  props.color          dot colour
 * @param {Node}    props.text           label
 * @param {Node}    [props.value]        figure shown under the label
 * @param {boolean} [props.reserveValue] keep a blank figure line when there is
 *                                       no value
 * @param {number}  [props.minWidth]     the one-row layout's measured minimum:
 *                                       the figure whole, the name up to its cap
 */
const StackedLegendItem = ( {
	color,
	text,
	value,
	reserveValue,
	minWidth,
} ) => (
	<span
		className={ styles.stackedItem }
		style={ minWidth ? { minWidth } : undefined }
	>
		{ /* `label`, not children: a long name (a referrer URL) truncates
		     instead of widening the row; the figure below never does. */ }
		<LegendItem color={ color } label={ text } />
		{ value != null && (
			<span className={ styles.stackedValue }>{ value }</span>
		) }
		{ /* Empty: hold the figure line's height so the card does not change
		     size when the data lands. */ }
		{ value == null && reserveValue && (
			<span className={ styles.stackedValue } aria-hidden="true">
				{ '\u00a0' }
			</span>
		) }
	</span>
);

/**
 * Horizontal wrapping chart legend. Renders nothing when both `items` and
 * `total` are empty, so the card's flex gap doesn't reserve space for an
 * absent row.
 *
 * Empty-state charts still show their dots (same colors, same count) so the
 * legend doesn't disappear alongside the chart placeholder. Pass `isEmpty`
 * and every item keeps its own name while its figure goes; an item with no
 * name of its own (`text`/`label` unset or '') reads `emptyText` instead
 * (`emptyEntryName()`). A `{ label, value }` total keeps its label and drops
 * its value; a bare string total has no label to keep, so it's replaced with
 * `emptyText`. Callers keep a fixed-shape `items` array (real names and
 * colors) for categories that always exist (e.g. Cached/Uncached), which
 * then read by name; a dynamic top-N breakdown has no known categories when
 * empty, so the caller supplies a fallback `items` array of `{ key, color }`
 * placeholders for that case, which read "No data". A figure belongs in
 * `value`, not in `text`: a `text` is the name and stays.
 *
 * @param {Object}        props
 * @param {Array}         props.items              `{ key, color, text }[]`, or
 *                                                 `{ key, color, label, value }[]`
 *                                                 when the name needs to truncate
 *                                                 independently of the value (e.g.
 *                                                 long dimension breakdowns — path,
 *                                                 IP, referrer).
 * @param {string|Object} [props.total]            optional "Total: …" prefix (no
 *                                                 dot) — a pre-formatted string,
 *                                                 or `{ label, value }`.
 * @param {boolean}       [props.isEmpty]          drop every figure; an item or
 *                                                 total with a name keeps it, one
 *                                                 without reads `emptyText`.
 * @param {string}        [props.emptyText]        what a nameless item reads while
 *                                                 empty (default "No data").
 * @param {boolean}       [props.stacked]          `{ key, color, text, value, count? }[]`
 *                                                 items with `value` on its own
 *                                                 line under the label; with a
 *                                                 numeric `count` on each, "+N More"
 *                                                 shows the hidden ones' sum.
 * @param {boolean}       [props.reserveValueLine] stacked + isEmpty: keep
 *                                                 the (blank) figure line, so the
 *                                                 legend is as tall empty as with data
 * @param {Function}      [props.formatCount]      formats the "+N More" sum of `count`s
 *                                                 (short numbers by default; bytes for a
 *                                                 bandwidth legend)
 * @param {number}        [props.maxItems]         stacked only: show this many, the
 *                                                 rest behind a "+N More" link that
 *                                                 lists them (Figma: Traffic Activity);
 *                                                 fewer on one row too narrow for them
 *                                                 (`hooks/useRowFit`)
 */
export const ChartLegend = ( {
	items = [],
	total,
	isEmpty = false,
	emptyText = __( 'No data' ),
	stacked = false,
	maxItems,
	reserveValueLine = false,
	formatCount = formatShortCount,
} ) => {
	const fitting = useRowFit( {
		// One entry always fits: nothing to measure, no copy to draw.
		enabled: stacked && items.length > 1,
		// What the measured copy shows: a new name or figure re-measures it.
		contentKey: [
			isEmpty,
			...items.map(
				( item ) =>
					`${ item.key }|${ item.text }|${ item.value }|${ item.count }`
			),
		].join( '\n' ),
		minWidth: measuredEntryMinWidth,
		separator: entrySeparator,
		inset: entryInset,
	} );

	if ( items.length === 0 && ! total ) {
		return null;
	}

	// isEmpty drops the value half of a { label, value } total and keeps its
	// label — a bare pre-formatted string total has no label to preserve, so
	// it's replaced outright.
	const totalText = isEmpty
		? total?.label || emptyText
		: typeof total === 'string'
		? total
		: total?.value != null
		? `${ total.label } ${ total.value }`
		: total?.label;

	if ( stacked ) {
		// One row narrower than the entries: as many as fit, the rest behind
		// "+N More" — never names cut to a letter or figures past the edge.
		const limit =
			null === fitting.fit
				? maxItems
				: Math.min( maxItems || items.length, fitting.fit );
		const { shown, overflow } = stackedOverflow( items, limit, isEmpty );
		// Under "+N More", the hidden items' figures summed — when every one
		// carries its raw `count` to add up (Figma: Traffic Activity).
		const overflowCounted =
			overflow.length > 0 &&
			overflow.every( ( item ) => Number.isFinite( item.count ) );
		const allCounted = items.every( ( item ) =>
			Number.isFinite( item.count )
		);
		// Every sum "+N More" may show, one per place the row can be cut: a
		// shorter tail can read wider than the whole ("398.93 KB" against
		// "3.07 MB"), so the measuring copy holds them all.
		const tailSums = [];
		if ( allCounted ) {
			for ( let index = items.length - 1, sum = 0; index > 0; index-- ) {
				sum += items[ index ].count;
				tailSums.push( sum );
			}
		}
		return (
			<div
				ref={ fitting.rowRef }
				className={ `${ styles.legend } ${ styles.stacked }` }
			>
				{ shown.map( ( item, index ) => (
					<StackedLegendItem
						key={ item.key }
						color={ item.color }
						text={
							isEmpty
								? emptyEntryName( item.text, emptyText )
								: item.text
						}
						value={ isEmpty ? null : item.value }
						reserveValue={ isEmpty && reserveValueLine }
						minWidth={ fitting.minWidths?.[ index ] }
					/>
				) ) }
				{ overflow.length > 0 && (
					<span
						className={ `${ styles.stackedItem } ${ styles.moreItem }` }
					>
						<LegendMore
							items={ overflow.map( ( item ) => ( {
								key: item.key,
								marker: <StatusDot color={ item.color } />,
								text: item.text,
								value: item.value,
							} ) ) }
						/>
						{ overflowCounted && (
							<span
								className={ `${ styles.stackedValue } ${ styles.moreSum }` }
							>
								{ formatCount(
									overflow.reduce(
										( sum, item ) => sum + item.count,
										0
									)
								) }
							</span>
						) }
					</span>
				) }
				{ /* Every entry at its natural width, for `useRowFit` to
				     measure: drawn but never seen, and only where it can be
				     measured. */ }
				{ fitting.measuring && (
					<span className={ styles.fitCopy } aria-hidden="true">
						<span
							ref={ fitting.copyRef }
							className={ styles.fitRow }
						>
							{ items.map( ( item ) => (
								<span
									key={ item.key }
									className={ styles.fitEntry }
									data-fit-entry=""
								>
									<span
										className={ styles.item }
										data-fit-line=""
									>
										<StatusDot color={ item.color } />
										<span
											className={ styles.label }
											data-fit-name=""
										>
											{ isEmpty
												? emptyEntryName(
														item.text,
														emptyText
												  )
												: item.text }
										</span>
									</span>
									{ ! isEmpty && item.value != null && (
										<span
											className={ styles.stackedValue }
											data-fit-value=""
										>
											{ item.value }
										</span>
									) }
								</span>
							) ) }
							{ /* "+N More" at its widest count, with every sum it
							     may show stacked under it where it would show
							     one: the entry measures as the widest of them. */ }
							<span
								className={ styles.fitEntry }
								data-fit-more=""
							>
								<LegendMoreLabel count={ items.length } />
								{ ! isEmpty &&
									tailSums.map( ( sum, index ) => (
										<span
											key={ index }
											className={ `${ styles.stackedValue } ${ styles.moreSum }` }
										>
											{ formatCount( sum ) }
										</span>
									) ) }
							</span>
						</span>
					</span>
				) }
			</div>
		);
	}

	return (
		<div className={ styles.legend }>
			{ total && <span className={ styles.total }>{ totalText }</span> }
			{ items.map( ( item ) =>
				item.label != null ? (
					<LegendItem
						key={ item.key }
						color={ item.color }
						label={
							isEmpty
								? emptyEntryName( item.label, emptyText )
								: item.label
						}
						value={ isEmpty ? null : item.value }
					/>
				) : (
					<LegendItem key={ item.key } color={ item.color }>
						{ isEmpty
							? emptyEntryName( item.text, emptyText )
							: item.text }
					</LegendItem>
				)
			) }
		</div>
	);
};
