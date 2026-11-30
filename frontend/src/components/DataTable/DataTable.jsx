import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { CheckboxCheckIcon, ChevronDownIcon } from 'assets/icons';
import { NoData } from 'components/NoData';
import { TablePagination } from 'components/TablePagination';
import { PageCard } from 'components/PageCard';
import { TruncatedLabel } from '../TruncatedLabel';

import { isRowClick, keepWordsUnselected } from '../../lib/rowClick';
import s from './styles.module.css';

// The pager draws its own full-width rule (see `.pager`), so the last row drops
// its separator under it (`.bodyPaged`). A custom `footer` has no rule of its
// own: there the last row's separator is the line above it. With neither below
// the table, that separator would hang under the last row — so the body drops
// it (see `.bodyFlush`).
const showsPager = ( pagination ) =>
	Boolean( pagination && pagination.show !== false );

// A `truncate` column's plain value (a string or a number) is cut by a label
// that fills the cell, so the full value opens on hover once the ellipsis cuts
// it. The label, not the cell, is what clips: the hover test reads the
// element it sits on. A node is the column's own to wrap.
const truncatedContent = ( content ) =>
	'string' === typeof content || 'number' === typeof content ? (
		<TruncatedLabel bare text={ content } className={ s.cellLabel } />
	) : (
		content
	);

// The newer designs' tables, laid out as one grid (see `.grid` in the styles).
const GRID_VARIANTS = [ 'plain', 'compact', 'ruled', 'framed' ];

// A grid table's column tracks, shared by every row through `subgrid`.
// The selection track hugs its cell: the 20px box alone, or the box and the
// 16px a `framed` cell pads it with on each side (52px).
const gridTracks = ( columns, selection ) =>
	[
		...( selection ? [ 'max-content' ] : [] ),
		...columns.map( ( col ) => col.track ?? 'minmax( 0, 1fr )' ),
	].join( ' ' );

// Rounded-square checkbox used by the optional selection column (matches the
// Crawlers table design: 20px, blue when checked).
const SelectBox = ( { checked, onClick, label } ) => (
	<button
		type="button"
		className={ classNames( s.checkbox, {
			[ s.checkboxActive ]: checked,
		} ) }
		aria-pressed={ checked }
		aria-label={ label }
		onClick={ onClick }
	>
		{ checked && <CheckboxCheckIcon /> }
	</button>
);

// Sort-aware header cell content: a plain label, or, when the column is
// sortable, a sort button whose label carries the newer designs' chevron
// (Figma 12776:217517), pointing up on the column sorted ascending. A string
// label is cut like a `truncate` cell's value, so a narrow column still shows
// it whole on hover.
const HeadCellContent = ( { col, sort, onSort } ) => {
	const label =
		'string' === typeof col.header ? (
			<TruncatedLabel
				bare
				text={ col.header }
				className={ col.sortable ? s.sortLabel : s.cellLabel }
			/>
		) : (
			col.header
		);
	if ( ! col.sortable ) {
		return label;
	}
	const active = sort?.by === col.key;
	return (
		<button
			type="button"
			className={ s.sortBtn }
			onClick={ () => onSort?.( col.key ) }
		>
			{ label }
			<ChevronDownIcon
				size={ 14 }
				aria-hidden="true"
				className={ classNames(
					s.sortChevron,
					active && 'asc' === sort.dir && s.sortChevronUp
				) }
			/>
		</button>
	);
};

// The sorted column's order, for assistive technology.
const ariaSort = ( col, sort ) => {
	if ( ! col.sortable || sort?.by !== col.key ) {
		return undefined;
	}
	return 'asc' === sort.dir ? 'ascending' : 'descending';
};

/**
 * Config-driven card table shared by the WAF/analytics tables. Owns the shell
 * (card, header toolbar, flex-grid head + rows), the empty state, and the
 * pager; consumers describe columns + supply the toolbar, so the layout lives
 * in exactly one place.
 *
 * A column is:
 *   {
 *     key,               unique key
 *     header,            head-cell content (node/string)
 *     render(row, i),    body-cell content
 *     className,         width/layout class (consumer module) — head AND body
 *     headClassName,     extra class on the head cell only
 *     cellClassName,     extra class on the body cell only
 *     truncate,          add the shared ellipsis util to the body cell; a
 *                        string or number it renders is cut by a
 *                        `TruncatedLabel`, which shows it whole on hover
 *     sortable,          render the header as a sort button (see `sort`/`onSort`)
 *     track,             `plain`/`ruled`, or a `relaxed` table that sets one: the
 *                        column's grid track (default `minmax( 0, 1fr )`;
 *                        `max-content` hugs the widest value)
 *   }
 * Head cells always get the ellipsis util (labels are single-line; a string one
 * shows itself whole on hover when cut); body cells opt in via `truncate` so
 * component cells (badges, toggles) aren't clipped.
 *
 * Most tables carry a title/subtitle header inside the card — pass `title`
 * (+ optional `subtitle`, `headerActions`) and DataTable renders a shared
 * `SectionHeader` for you.
 *
 * @param {Object}        props
 * @param {string}        [props.title]             card title → renders a SectionHeader
 * @param {string}        [props.ariaLabel]         the table's accessible name; defaults to
 *                                                  `title` when that is a string
 * @param {string}        [props.subtitle]          card subtitle (with `title`)
 * @param {Node}          [props.headerActions]     right-aligned header controls (with `title`)
 * @param {Node}          [props.persistentActions] header controls kept while the table
 *                                                  is unavailable — ones that pick the read
 *                                                  (Paths/Patterns) and settings toggles;
 *                                                  see PageCard
 * @param {Node}          [props.toolbar]           header slot (search + selects + button)
 * @param {Node}          [props.headContent]       content under the card's title row, above
 *                                                  its line (PageCard's `headContent`), kept
 *                                                  however the table reads (Robots.txt's
 *                                                  managed-switch note)
 * @param {boolean}       [props.toolbarInHeader]   draw `toolbar` in the card header, above
 *                                                  its line, where a design makes it part of
 *                                                  the heading; below the line by default,
 *                                                  and there too when the table has no
 *                                                  `title` (no header to put it in)
 * @param {Array}         props.columns             column config (see above)
 * @param {Array}         props.rows                row data
 * @param {Function}      [props.getRowKey]         `(row, i) => key` (defaults to index)
 * @param {boolean}       [props.isLoading]         shows "Loading…" in the empty state
 * @param {string}        [props.emptyLabel]        empty-state message when not loading
 * @param {number}        [props.emptyHeight]       empty-state floor height (default 250); the
 *                                                  empty state grows past it to fill the card
 * @param {boolean}       [props.emptyGrows]        false: the empty state keeps `emptyHeight`
 *                                                  in a card stretched taller (WAF → OWASP
 *                                                  rules, one row tall beside the group list)
 * @param {boolean}       [props.unavailable]       this table's own read failed; shows the
 *                                                  "could not be fetched" empty state
 * @param {boolean}       [props.keepControls]      with `unavailable`: the setup stage withheld
 *                                                  the read (no linked domain), so the toolbar,
 *                                                  header actions and column headers stay
 * @param {Function}      [props.renderExpanded]    `(row) => node` rendered under a row
 * @param {Function}      [props.isRowExpanded]     `(row) => boolean` (with renderExpanded)
 * @param {Function}      [props.onRowClick]        `(row) => void` — a click anywhere on the row
 *                                                  outside its controls (expanding it, with
 *                                                  `renderExpanded`)
 * @param {Function}      [props.isRowClickable]    with `onRowClick`: `(row) => boolean`, the
 *                                                  rows the click acts on, which alone take its
 *                                                  pointer and hover (Performance's run
 *                                                  history: the runs with a report to open);
 *                                                  every row without it
 * @param {boolean}       [props.switchRows]        with `onRowClick`: the row click flips the
 *                                                  row's switch, which keeps its pointer and
 *                                                  hover look while a save disables it
 * @param {Function}      [props.isRowActive]       `(row) => boolean` — the row being worked on
 *                                                  (an inline edit) takes the accent tint
 * @param {Object}        [props.selection]         row-selection: `{ isSelected(row), onToggle(row),
 *                                                  allSelected, onToggleAll, rowLabel, allLabel }`
 *                                                  → renders a leading checkbox column
 * @param {Object}        [props.sort]              `{ by, dir }` current sort (with sortable columns)
 * @param {Function}      [props.onSort]            `(columnKey) => void` sort-header click handler
 * @param {Object}        [props.pagination]        `{ rangeStart, rangeEnd, total, canGoPrev,
 *                                                  canGoNext, onPrev, onNext, show, leading,
 *                                                  perPageOptions?, perPage?,
 *                                                  onPerPageChange? }` — the footer
 *                                                  renders unless `show === false`;
 *                                                  `leading` is a node at its left, or
 *                                                  the per-page trio adds the built-in
 *                                                  picker (see TablePagination)
 * @param {Node}          [props.footer]            custom footer node (e.g. a "View all" link or a
 *                                                  bespoke pager) rendered below the table
 * @param {boolean}       [props.hideHeadWhenEmpty] no column headers over an empty
 *                                                  table — only the empty message (kept
 *                                                  while loading, so rows arriving do not
 *                                                  push the table down)
 * @param {boolean}       [props.boxed]             head + rows in a bordered box of their
 *                                                  own inside the card, the pager below it
 *                                                  (Crawl Control's Crawlers table)
 * @param {boolean}       [props.rounded]           the card's 16px corners
 *                                                  (`--tmc-radius-x4`, PageCard's
 *                                                  `rounded`) and, with `boxed`, the box's
 *                                                  in place of 12px — Login Security's
 *                                                  tables
 * @param {number|string} [props.scrollMinWidth]    floor width for the grid; below it the
 *                                                  table scrolls horizontally instead of squishing
 *                                                  (for wide, many-column tables on small screens)
 * @param {string}        [props.className]         extra class on the card's CONTENT
 *                                                  wrapper (layout/width of the rows)
 * @param {string}        [props.cardClassName]     extra class on the card element
 *                                                  itself — for the card's own box
 *                                                  (height, surface), which
 *                                                  `className` cannot reach
 * @param {boolean}       [props.bare]              drop the inner box's own chrome; the
 *                                                  card itself stays (Dashboard's Firewall
 *                                                  Events)
 * @param {boolean}       [props.frameless]         drop the card frame too — shadow,
 *                                                  ground, padding — for a table nested in
 *                                                  a caller's own card or dialog. A plain
 *                                                  `cardClassName` override can't reliably do
 *                                                  this: it and PageCard's `.card` are
 *                                                  equal-specificity classes from different
 *                                                  CSS modules, so which one wins depends on
 *                                                  unrelated build/import order.
 * @param {string}        [props.headingClassName]  extra class on the title + subtitle
 *                                                  block (PageCard's
 *                                                  `titleContainerClassName`)
 * @param {string}        [props.subtitleClassName] extra class on the card subtitle
 *                                                  (PageCard's `subtitleClassName`)
 * @param {string}        [props.headClassName]     extra class on the header row that
 *                                                  holds the title block and the header
 *                                                  actions (PageCard's `headClassName`),
 *                                                  e.g. to let it wrap on phones
 * @param {boolean}       [props.divided]           the line between the card's title and
 *                                                  the table (default true); false for a
 *                                                  design without it (Crawl Control →
 *                                                  Crawlers, Visitor Analytics' LCP
 *                                                  Elements), see PageCard
 * @param {string}        [props.headRowClassName]  on the column-head row, loading
 *                                                  and empty alike — a page restyling
 *                                                  that row does it here, never through
 *                                                  `[role='row']`, which an empty table
 *                                                  drops
 * @param {boolean}       [props.headDivided]       the rule under the column-head row
 *                                                  (default true); false for a design
 *                                                  without it (Crawl Control → Metrics'
 *                                                  Most crawled paths)
 * @param {boolean}       [props.rowsDivided]       a `relaxed` table's rule under every row
 *                                                  but the last (default false), for a
 *                                                  design that keeps them (Performance's
 *                                                  tables, WAF's); other variants ignore it
 * @param {boolean}       [props.rulesToEdges]      a table in a `boxed` one (or nested in one):
 *                                                  the head's rule, and the rows' where it draws
 *                                                  them, run to the box's sides (WAF's, Crawl
 *                                                  Control's, AI Bot Detection's, Performance's
 *                                                  and Login Security's tables, Caching → Cache
 *                                                  headers, DNS → Records); `framed` ignores it
 * @param {number}        [props.columnGap]         px between a grid table's columns where a
 *                                                  design spaces them otherwise than the
 *                                                  variant does — Login Security's users
 *                                                  tables (32: each Figma cell padded 16px)
 * @param {boolean}       [props.pagerInset]        the pager's rule in the medium border — a
 *                                                  table with no rule between its rows (Tools →
 *                                                  Audit Log and Live Traffic); with no pager
 *                                                  the last row keeps its bottom padding, so
 *                                                  its hover fill is as tall as the others'
 *                                                  (`.bodyInset`); a `boxed` or `framed`
 *                                                  table ignores it
 * @param {string}        [props.variant]           'card' (default) | 'plain' | 'compact' |
 *                                                  'ruled' | 'relaxed' | 'framed' — the newer designs'
 *                                                  tables, all with a 14px/500 head: `plain`
 *                                                  has no rules and 48px rows (Visitor
 *                                                  Analytics' LCP Elements), `compact` no rules
 *                                                  and 16px lines
 *                                                  12px apart (Security Events' Threat Sources
 *                                                  by Country), `ruled` has a 12px
 *                                                  secondary head and ruled 14px rows
 *                                                  (DNS). Those three are laid out
 *                                                  as one grid, so a column sized by its content
 *                                                  (`track`) is as wide on every row; no
 *                                                  `renderExpanded` there. 'relaxed' keeps
 *                                                  the card table's flex rows with 16px above
 *                                                  and below the head and each row, a rule
 *                                                  under the head only and a 14px/500 head
 *                                                  (Crawl Control → Crawlers); a column
 *                                                  `track` lays it out as one grid too
 *                                                  (Crawl Control → Most crawled paths).
 *                                                  'framed' draws the head and rows in an
 *                                                  outlined box of their own, 16px corners,
 *                                                  16px around every cell and a rule under
 *                                                  the head and each row (CDN → Tracked
 *                                                  files, Tools → Database); a column
 *                                                  widens its sides with `--cell-pad-x`,
 *                                                  or one side with `--cell-pad-start` /
 *                                                  `--cell-pad-end`, from its `className`
 * @param                 props.basis
 */
export const DataTable = ( {
	title,
	ariaLabel,
	subtitle,
	headerActions,
	persistentActions,
	toolbar,
	toolbarInHeader = false,
	columns,
	rows,
	getRowKey,
	isLoading = false,
	hideHeadWhenEmpty = false,
	emptyLabel,
	emptyHeight = 250,
	emptyGrows = true,
	unavailable,
	keepControls = false,
	renderExpanded,
	isRowExpanded,
	onRowClick,
	isRowClickable,
	switchRows = false,
	isRowActive,
	selection,
	sort,
	onSort,
	pagination,
	footer,
	basis,
	scrollMinWidth,
	boxed = false,
	rounded = false,
	className,
	cardClassName,
	bare = false,
	frameless = false,
	headingClassName,
	subtitleClassName,
	headClassName,
	headContent,
	divided = true,
	headDivided = true,
	headRowClassName,
	rowsDivided = false,
	rulesToEdges = false,
	columnGap,
	pagerInset = false,
	variant = 'card',
} ) => {
	// One answer for the three places the empty layout is applied below.
	const isEmpty = rows.length === 0;
	const grows = isEmpty && emptyGrows;
	// Filters, search, pagination, selection, the column headers and a "view all"
	// link all act on rows that could not be read, so they go while the table is
	// unavailable — and only then. What must survive a failed read (a control
	// that picks the read, a settings toggle) goes in `persistentActions`.
	//
	// Emptiness is the other half of the condition, not a redundant one:
	// `keepPreviousData` leaves the last good page on screen when a refetch
	// fails, so a table can be errored *and* full of real rows. Stripping the
	// chrome there leaves the operator reading values with no column names, no
	// way to page back and no way to search them.
	//
	// `keepControls` is the exception: a read the setup stage withholds is not
	// a broken one, and the table keeps its shape under the page's notice.
	const hideControls = !! unavailable && isEmpty && ! keepControls;
	// A `relaxed` table whose columns declare a `track` is one grid as well, so
	// a column sized by its content is as wide on every row.
	const grid =
		GRID_VARIANTS.includes( variant ) ||
		( 'relaxed' === variant && columns.some( ( col ) => col.track ) );
	// The rows are drawn as a flex or grid layout of spans, so the table
	// semantics are given as ARIA roles. They are left out while the table is
	// empty: the empty state is a message, not a row, and a table of column
	// headers with no rows would be a grid with nothing in it.
	const role = ( name ) => ( isEmpty ? undefined : name );
	// PageCard draws a header only around a title, so without one the toolbar
	// stays in its own slot rather than vanishing.
	const inHeader = toolbarInHeader && !! title;
	const headToolbar =
		inHeader && toolbar && ! hideControls ? (
			<div className={ s.header }>{ toolbar }</div>
		) : null;
	const label =
		ariaLabel ?? ( typeof title === 'string' ? title : undefined );

	return (
		<PageCard
			// `frameless` drops the card frame itself — no shadow, ground or
			// padding — for a table inside a caller's own card or dialog.
			className={ classNames( frameless && s.bareShell, cardClassName ) }
			padding={ frameless ? 'none' : undefined }
			rounded={ rounded }
			contentClassName={ classNames(
				bare ? s.bareCard : s.card,
				className
			) }
			title={ title }
			subtitle={ subtitle }
			titleContainerClassName={ headingClassName }
			subtitleClassName={ subtitleClassName }
			headClassName={ headClassName }
			divided={ divided }
			actions={ headerActions }
			unavailable={ unavailable }
			hasData={ ! isEmpty || keepControls }
			persistentActions={ persistentActions }
			basis={ basis }
			headContent={
				headContent || headToolbar ? (
					<>
						{ headContent }
						{ headToolbar }
					</>
				) : undefined
			}
		>
			{ ! inHeader && toolbar && ! hideControls && (
				<div className={ s.header }>{ toolbar }</div>
			) }

			{ /* `isEmpty` grows the scroll wrapper, the table and the body so the
		     empty state fills the room the card actually has, instead of sitting
		     at `emptyHeight` with the footer stranded above a stretch of white —
		     a card with a Figma `min-height` (the Dashboard's Crawl Control once
		     had an 832px one) left ~400px of it blank. Applied only while there are no rows,
		     so every populated table lays out exactly as before. */ }
			<div
				className={ classNames( {
					[ s.tableScroll ]: scrollMinWidth,
					[ s.tableScrollBleed ]: scrollMinWidth && isRowActive,
					[ s.grow ]: grows,
					[ s.boxed ]: boxed || 'framed' === variant,
					[ s.rounded ]: boxed && rounded,
					[ s.boxFramed ]: 'framed' === variant,
				} ) }
			>
				<div
					role={ role( 'table' ) }
					aria-label={ isEmpty ? undefined : label }
					className={ classNames( s.table, {
						[ s.grid ]: grid,
						[ s.plain ]: 'plain' === variant,
						[ s.compact ]: 'compact' === variant,
						[ s.ruled ]: 'ruled' === variant,
						[ s.relaxed ]: 'relaxed' === variant,
						[ s.framed ]: 'framed' === variant,
						[ s.rowsDivided ]: rowsDivided && 'relaxed' === variant,
						// A `framed` box has no side padding to reach into.
						[ s.rulesToEdges ]:
							rulesToEdges && 'framed' !== variant,
						[ s.grow ]: grows,
					} ) }
					style={ {
						minWidth: scrollMinWidth,
						gridTemplateColumns: grid
							? gridTracks( columns, selection )
							: undefined,
						columnGap: grid ? columnGap : undefined,
					} }
				>
					{ /* No column headers over an unavailable state: they label columns
				     that have nothing to describe. */ }
					{ ! hideControls &&
						! ( hideHeadWhenEmpty && isEmpty && ! isLoading ) && (
							<div
								className={ classNames(
									s.headRow,
									! headDivided && s.headUndivided,
									headRowClassName
								) }
								role={ role( 'row' ) }
							>
								{ selection && ! hideControls && (
									<span
										role={ role( 'columnheader' ) }
										className={ classNames(
											s.cell,
											s.colSelect
										) }
									>
										<SelectBox
											checked={ selection.allSelected }
											onClick={ selection.onToggleAll }
											label={
												selection.allLabel ??
												__( 'Select all rows' )
											}
										/>
									</span>
								) }
								{ columns.map( ( col ) => (
									<span
										key={ col.key }
										role={ role( 'columnheader' ) }
										aria-sort={
											isEmpty
												? undefined
												: ariaSort( col, sort )
										}
										className={ classNames(
											s.cell,
											col.className,
											col.headClassName
										) }
									>
										<HeadCellContent
											col={ col }
											sort={ sort }
											onSort={ onSort }
										/>
									</span>
								) ) }
							</div>
						) }

					<div
						role={ role( 'rowgroup' ) }
						className={ classNames( s.body, {
							[ s.bodyFlush ]:
								hideControls ||
								! ( showsPager( pagination ) || footer ),
							[ s.bodyPaged ]: showsPager( pagination ),
							[ s.bodyInset ]:
								pagerInset && ! boxed && 'framed' !== variant,
							[ s.grow ]: grows,
						} ) }
						// `emptyHeight` becomes the floor rather than the height, so
						// a card with no spare room still reserves the same box it
						// always did. Without `emptyGrows` it is the height, which
						// `NoData` centres in.
						style={
							isEmpty
								? {
										[ grows ? 'minHeight' : 'height' ]:
											emptyHeight,
								  }
								: undefined
						}
					>
						{ rows.length > 0 ? (
							rows.map( ( row, i ) => {
								const cells = columns.map( ( col ) => (
									<span
										key={ col.key }
										role="cell"
										className={ classNames(
											col.truncate && s.cell,
											col.className,
											col.cellClassName
										) }
									>
										{ col.truncate
											? truncatedContent(
													col.render( row, i )
											  )
											: col.render( row, i ) }
									</span>
								) );
								const key = getRowKey ? getRowKey( row, i ) : i;
								// `isRowClickable` keeps the click, its pointer and
								// its hover to the rows that act on it.
								const clickable =
									!! onRowClick &&
									( ! isRowClickable ||
										isRowClickable( row ) );
								const handleClick = clickable
									? ( e ) =>
											isRowClick( e ) && onRowClick( row )
									: undefined;
								const switchRow =
									clickable && switchRows ? '' : undefined;
								const selectCell = selection &&
									! hideControls && (
										<span
											role="cell"
											className={ s.colSelect }
										>
											<SelectBox
												checked={ selection.isSelected(
													row
												) }
												onClick={ () =>
													selection.onToggle( row )
												}
												label={
													selection.rowLabel ??
													__( 'Select row' )
												}
											/>
										</span>
									);

								if ( renderExpanded ) {
									// The expanded region is a row of its own, one
									// cell across every column, since a row group
									// holds rows only.
									return (
										<div key={ key }>
											{ /* eslint-disable-next-line jsx-a11y/interactive-supports-focus -- see isRowClick */ }
											<div
												role="row"
												className={ classNames(
													s.row,
													isRowActive?.( row ) &&
														s.rowActive,
													clickable && s.rowClickable,
													clickable &&
														isRowExpanded?.(
															row
														) &&
														s.rowOpen
												) }
												onClick={ handleClick }
												data-switch-row={ switchRow }
												onMouseDown={
													clickable
														? keepWordsUnselected
														: undefined
												}
											>
												{ selectCell }
												{ cells }
											</div>
											{ isRowExpanded?.( row ) && (
												<div role="row">
													<div
														role="cell"
														aria-colspan={
															columns.length +
															( selection
																? 1
																: 0 )
														}
													>
														{ renderExpanded(
															row
														) }
													</div>
												</div>
											) }
										</div>
									);
								}
								return (
									// eslint-disable-next-line jsx-a11y/interactive-supports-focus -- see isRowClick
									<div
										key={ key }
										role="row"
										className={ classNames(
											s.row,
											isRowActive?.( row ) && s.rowActive,
											clickable && s.rowClickable
										) }
										onClick={ handleClick }
										data-switch-row={ switchRow }
										onMouseDown={
											clickable
												? keepWordsUnselected
												: undefined
										}
									>
										{ selectCell }
										{ cells }
									</div>
								);
							} )
						) : (
							/* No `height` — `NoData` fills the box above, which is
						   what lets it centre in a tall card. */
							<NoData
								label={
									isLoading ? __( 'Loading…' ) : emptyLabel
								}
								unavailable={ unavailable }
								isLoading={ isLoading }
							/>
						) }
					</div>
				</div>
			</div>

			{ showsPager( pagination ) && ! hideControls && (
				<div
					className={ classNames(
						s.pager,
						! bare &&
							! boxed &&
							'framed' !== variant &&
							s.pagerBleed,
						pagerInset &&
							! boxed &&
							'framed' !== variant &&
							s.pagerInset,
						( boxed || 'framed' === variant ) && s.pagerBoxed
					) }
				>
					<TablePagination
						rangeStart={ pagination.rangeStart }
						rangeEnd={ pagination.rangeEnd }
						total={ pagination.total }
						canGoPrev={ pagination.canGoPrev }
						canGoNext={ pagination.canGoNext }
						onPrev={ pagination.onPrev }
						onNext={ pagination.onNext }
						leading={ pagination.leading }
						perPageOptions={ pagination.perPageOptions }
						perPage={ pagination.perPage }
						onPerPageChange={ pagination.onPerPageChange }
					/>
				</div>
			) }
			{ ! hideControls && footer }
		</PageCard>
	);
};
