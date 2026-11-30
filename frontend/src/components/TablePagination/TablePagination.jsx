import { __, _n, sprintf } from 'lib/i18n';
import { ChevronLeftIcon, ChevronRightIcon } from 'assets/icons';
import { Select } from 'components/Select';
import s from './styles.module.css';

// The footer page-size picker's choices (Figma "10 items"), shared by every
// table that offers one.
export const PER_PAGE_OPTIONS = [ 10, 25, 50 ].map( ( value ) => ( {
	value,
	label: sprintf(
		/* translators: %d: rows per page */
		_n( '%d item', '%d items', value ),
		value
	),
} ) );

/**
 * Shared table pager: an optional control on the left (a page-size select),
 * then the "X–Y of Z" range and the prev/next buttons on the right. Used by
 * every paginated table in the plugin — either directly, or via
 * `components/DataTable`'s own `pagination` prop, which renders this component.
 * The caller decides whether to render it at all (e.g. hide on a single/empty
 * page). Once rendered, the range and the arrows show only while the current
 * page does not already hold every row: a page-size picker set larger than the row count
 * (50 per page, 47 rows) leaves one page, where they would say nothing — the
 * picker itself stays, so the size can be set back. The left control is either
 * a caller's own `leading` node or the built-in page-size picker
 * (`perPageOptions`, normally `PER_PAGE_OPTIONS`).
 *
 * @param {Object}   root0
 * @param {number}   root0.rangeStart        first row index of the current page (1-based)
 * @param {number}   root0.rangeEnd          last row index of the current page
 * @param {number}   [root0.total]           total row count across all pages;
 *                                           left out by a table paged by cursor,
 *                                           which shows the range alone
 * @param {boolean}  root0.canGoPrev
 * @param {boolean}  root0.canGoNext
 * @param {Function} root0.onPrev
 * @param {Function} root0.onNext
 * @param {Node}     [root0.leading]         control rendered at the left of the row
 *                                           (e.g. a page-size select); wins over
 *                                           `perPageOptions`
 * @param {Array}    [root0.perPageOptions]  `{ value, label }[]` — renders the
 *                                           built-in page-size picker (with
 *                                           `perPage` and `onPerPageChange`)
 * @param {*}        [root0.perPage]         selected page size
 * @param {Function} [root0.onPerPageChange] `(value) => void`
 * @param {string}   [root0.className]       extra class on the root (e.g. margin-top: auto
 *                                           to pin it to the bottom of a stretched container)
 */
export const TablePagination = ( {
	rangeStart,
	rangeEnd,
	total,
	canGoPrev,
	canGoNext,
	onPrev,
	onNext,
	leading,
	perPageOptions,
	perPage,
	onPerPageChange,
	className = '',
} ) => (
	<div className={ `${ s.pagination } ${ className }` }>
		{ leading ??
			( perPageOptions && (
				<Select
					className={ s.perPage }
					options={ perPageOptions }
					value={ perPage }
					onChange={ onPerPageChange }
					menuWidth="max-content"
					compact
					ariaLabel={ __( 'Rows per page' ) }
				/>
			) ) }
		{ /* Not the arrows' state: a caller may show the range as a readout
		     with both arrows off (Core Web Vitals' LCP table). */ }
		{ ( rangeStart > 1 ||
			( total === undefined ? canGoNext : rangeEnd < total ) ) && (
			<div className={ s.pager }>
				<span className={ s.rangeText }>
					{ total === undefined
						? sprintf(
								/* translators: 1: first row, 2: last row */
								__( '%1$s-%2$s' ),
								rangeStart,
								rangeEnd
						  )
						: sprintf(
								/* translators: 1: first row, 2: last row, 3: total */
								__( '%1$s-%2$s of %3$s' ),
								rangeStart,
								rangeEnd,
								total
						  ) }
				</span>
				<div className={ s.pagerButtons }>
					<button
						type="button"
						className={ s.pagerBtn }
						disabled={ ! canGoPrev }
						onClick={ onPrev }
						aria-label={ __( 'Previous page' ) }
					>
						{ /* Figma's 16px chevrons with a 1.3px stroke: 1.95 in
						     the glyph's 24-unit box. */ }
						<ChevronLeftIcon size={ 16 } strokeWidth={ 1.95 } />
					</button>
					<button
						type="button"
						className={ s.pagerBtn }
						disabled={ ! canGoNext }
						onClick={ onNext }
						aria-label={ __( 'Next page' ) }
					>
						<ChevronRightIcon size={ 16 } strokeWidth={ 1.95 } />
					</button>
				</div>
			</div>
		) }
	</div>
);
