import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';
import { formatBytes } from 'lib/format';
import {
	ActionMetricsIcon,
	CircleCheckFilledIcon,
	FilesIcon,
	ListFilterIcon,
} from 'assets/icons';
import { Toggle } from 'components/Toggle';
import { Checkbox } from 'components/Checkbox';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { Badge, BadgeTones } from 'components/Badge';
import { ConfirmModal } from 'components/ConfirmModal';
import { DataTable } from 'components/DataTable';
import { FiltersToggle } from 'components/FiltersToggle';
import MiniChart from 'components/MiniChart';
import { canManageNetwork } from 'lib/networkScope';
import { token } from 'lib/colors';
import { HeaderFilters } from '../../common/HeaderFilters';
import radius from '../../common/cardRadius.module.css';
import {
	crawlerCategory,
	crawlerCompany,
	crawlerName,
	isGroupRow,
} from 'lib/crawlerCatalogue';
import { useCrawlerBlockConfirmation } from 'hooks/useCrawlerBlockConfirmation';
import { TruncatedLabel } from 'components/TruncatedLabel';
// What the reserved row covers is said in the confirmation below, not on the
// row: `InfoTooltip` is absolutely positioned with no portal, and DataTable's
// scroller is `overflow-x: auto`, which clips the other axis with it — inside
// this table the tooltip would be cut off or scroll away.
import { useAICrawlers } from './hooks/useAICrawlers';
import s from './styles.module.css';

export const AICrawlers = ( { period, onTabSelect } ) => {
	const {
		unavailable,
		crawlers,
		isLoading,
		pagedCrawlers,
		total,
		rangeStart,
		rangeEnd,
		showPagination,
		canPrevPage,
		canNextPage,
		goPrevPage,
		goNextPage,
		perPage,
		setPerPage,
		perPageOptions,
		filters,
		setFilters,
		showInactive,
		setShowInactive,
		handleStatusChange,
		isCrawlerUpdating,
		isSelected,
		allSelected,
		selectedCount,
		toggleSelect,
		toggleSelectAll,
		bulkActive,
		isBulkUpdating,
		handleBulkToggle,
		handleViewMetrics,
		handleCopyAgent,
		isAgentCopied,
		isDirectiveCopied,
		handleCopyDirective,
		pendingBlock,
		confirmPendingBlock,
		cancelPendingBlock,
	} = useAICrawlers( { period, onTabSelect } );
	// Worded for the rows parked and the layer that will enforce the block.
	const confirmation = useCrawlerBlockConfirmation( pendingBlock?.crawlers );

	// Presentation only — `PUT /ai-crawlers/status` and its batch sibling refuse
	// the write for anyone this is false for.
	const network = canManageNetwork();

	const columns = [
		{
			key: 'crawler',
			header: __( 'Crawler' ),
			className: s.colCrawler,
			render: ( crawler ) => (
				<>
					<TruncatedLabel
						bare
						className={ s.crawlerName }
						text={ crawlerName( crawler ) }
					/>
					<TruncatedLabel
						bare
						className={ s.crawlerCompany }
						text={ crawlerCompany( crawler ) }
					/>
				</>
			),
		},
		{
			key: 'category',
			header: __( 'Category' ),
			className: s.colCategory,
			render: ( crawler ) => (
				<Badge tone={ BadgeTones.SILVER }>
					{ crawlerCategory( crawler ) }
				</Badge>
			),
		},
		{
			key: 'bytes',
			header: __( 'Bytes transferred' ),
			className: s.colBytes,
			render: ( crawler ) => (
				<span className={ s.bytesValue }>
					{ formatBytes( crawler.bytes_sent || 0 ) }
				</span>
			),
		},
		{
			key: 'traffic',
			header: __( 'Traffic' ),
			className: s.colTraffic,
			render: ( crawler ) => {
				const history = Array.isArray( crawler.requests_history )
					? crawler.requests_history
					: [];
				return (
					<>
						{ /* 108px (Figma): with the 12px gap it leaves the
						     counts 88px of the 208px column, so they start on
						     one line in every row. */ }
						<MiniChart
							data={ history }
							period={ period }
							width={ 108 }
						/>
						<div className={ s.trafficStats }>
							<span className={ s.trafficAllowed }>
								{ sprintf(
									/* translators: %d: number of allowed requests */
									__( 'Allowed %d' ),
									crawler.success_requests || 0
								) }
							</span>
							<span className={ s.trafficBlocked }>
								{ sprintf(
									/* translators: %d: number of blocked requests */
									__( 'Blocked %d' ),
									crawler.blocked_requests || 0
								) }
							</span>
						</div>
					</>
				);
			},
		},
		{
			key: 'block',
			header: __( 'Block' ),
			className: s.colBlock,
			render: ( crawler ) => {
				const isBlocked = crawler.status === 'blocked';
				return (
					<>
						<Toggle
							active={ isBlocked }
							disabled={ isCrawlerUpdating( crawler ) }
							onClick={ () =>
								handleStatusChange(
									crawler,
									isBlocked ? 'allowed' : 'blocked'
								)
							}
							label={ sprintf(
								/* translators: %s: crawler name, such as "GPTBot" */
								__( 'Block %s' ),
								crawlerName( crawler )
							) }
						/>
						<RowActionsMenu
							label={ __( 'Crawler actions' ) }
							items={ [
								{
									key: 'metrics',
									label: __( 'View Metrics' ),
									// Every item's icon fills a 20px slot,
									// so the labels line up (Figma).
									icon: <ActionMetricsIcon size={ 20 } />,
									onClick: () =>
										handleViewMetrics?.( crawler ),
								},
								// The reserved row stands for many agents and matches
								// by no pattern, so there is no string to copy and no
								// robots.txt directive that would address it.
								...( isGroupRow( crawler )
									? []
									: [
											// Both stay open: the copied state is
											// shown in the menu (Figma).
											{
												key: 'agent',
												label: __( 'Copy Agent' ),
												icon: isAgentCopied(
													crawler
												) ? (
													<CircleCheckFilledIcon
														size={ 18 }
														className={ s.copied }
													/>
												) : (
													<FilesIcon />
												),
												keepOpen: true,
												onClick: () =>
													handleCopyAgent?.(
														crawler
													),
											},
											{
												key: 'directive',
												label: __( 'Copy Directive' ),
												icon: isDirectiveCopied(
													crawler
												) ? (
													<CircleCheckFilledIcon
														size={ 18 }
														className={ s.copied }
													/>
												) : (
													<FilesIcon />
												),
												keepOpen: true,
												onClick: () =>
													handleCopyDirective?.(
														crawler
													),
											},
									  ] ),
							] }
						/>
					</>
				);
			},
		},
	];

	// The last column goes whole on a subsite, not just its switch: blocking a
	// crawler rewrites the shared zone, so the write is network-scoped, and the
	// row actions left behind do not earn a column of their own — "View Metrics"
	// is the Metrics tab this page already offers, and the agent string is in the
	// crawler row. Everything above it is reporting this blog may read.
	const visibleColumns = network
		? columns
		: columns.filter( ( column ) => 'block' !== column.key );

	return (
		<>
			<DataTable
				unavailable={ unavailable }
				title={ __( 'Crawl Control' ) }
				subtitle={ __( 'Manage how crawlers access your site' ) }
				headingClassName={ s.titleBlock }
				headClassName={ s.head }
				// No rule under the title (Figma).
				divided={ false }
				headerActions={
					<div className={ s.headerActions }>
						{ network && selectedCount > 0 && (
							<>
								<div className={ s.blockControl }>
									<span className={ s.blockLabel }>
										{ __( 'Block' ) }
									</span>
									<Toggle
										active={ bulkActive }
										disabled={ isBulkUpdating }
										onClick={ handleBulkToggle }
										label={ __(
											'Block selected crawlers'
										) }
									/>
								</div>
								<span className={ s.divider } />
							</>
						) }

						{ /* Not gated on `network`: showing blocked crawlers is a
						     read every administrator of this screen may make. */ }
						{ /* eslint-disable-next-line jsx-a11y/label-has-associated-control -- the Checkbox renders the input inside the label */ }
						<label className={ s.showInactive }>
							<Checkbox
								// The drawn box, filled with the accent when
								// ticked: the table's own row boxes below.
								color={ token( 'bg-accent' ) }
								checked={ showInactive }
								onChange={ ( event ) =>
									setShowInactive( event.target.checked )
								}
							/>
							{ __( 'Show inactive' ) }
						</label>

						<span className={ s.divider } />

						<FiltersToggle
							// Figma's Filters field: a 16px list-filter glyph,
							// 10px in from the edge.
							icon={ <ListFilterIcon /> }
							className={ s.filters }
						>
							{ ( close ) => (
								<HeaderFilters
									period={ period }
									applied={ filters }
									onApply={ setFilters }
									onClose={ close }
								/>
							) }
						</FiltersToggle>
					</div>
				}
				// The head and rows sit in a bordered box of their own (Figma).
				boxed
				// 16px corners on the card and its table box (Figma).
				cardClassName={ radius.card }
				className={ classNames( radius.boxedContent, s.rows ) }
				// 68px rows with no rule between them, a 500-weight head (Figma).
				variant="relaxed"
				// The head's rule runs to the box's sides.
				rulesToEdges
				columns={ visibleColumns }
				rows={ pagedCrawlers }
				getRowKey={ ( c ) => c.id ?? c.code ?? c.name }
				// The width below which the table scrolls sideways is set beside
				// the column widths it follows (styles.module.css).
				scrollMinWidth="var( --crawlers-table-floor )"
				isLoading={ isLoading }
				emptyLabel={
					crawlers.length === 0
						? __( 'No AI crawlers configured' )
						: __( 'No crawlers match the selected filters' )
				}
				emptyHeight={ 620 }
				selection={
					// The checkbox column exists to drive the bulk Block toggle
					// above; with no switch to drive it selects nothing.
					network
						? {
								isSelected: ( crawler ) =>
									isSelected( crawler ),
								onToggle: ( crawler ) =>
									toggleSelect( crawler ),
								allSelected,
								onToggleAll: toggleSelectAll,
								rowLabel: __( 'Select crawler' ),
								allLabel: __( 'Select all crawlers' ),
						  }
						: undefined
				}
				onRowClick={
					network ? ( crawler ) => toggleSelect( crawler ) : undefined
				}
				pagination={ {
					rangeStart,
					rangeEnd,
					total,
					canGoPrev: canPrevPage,
					canGoNext: canNextPage,
					onPrev: goPrevPage,
					onNext: goNextPage,
					show: showPagination,
					perPageOptions,
					perPage,
					onPerPageChange: setPerPage,
				} }
			/>

			{ /* Not `destructive`: the block is one toggle away from being
			     undone, so the red confirm must not claim permanence. What it
			     does claim is the reach — the reserved rows (Unknown Bots, Other
			     Crawlers) stand for clients the operator never sees listed. */ }
			<ConfirmModal
				open={ null !== pendingBlock }
				title={ confirmation.title }
				confirmLabel={ __( 'Block' ) }
				confirmVariant="danger"
				confirmIcon={ null }
				onConfirm={ confirmPendingBlock }
				onCancel={ cancelPendingBlock }
			>
				{ confirmation.body.map( ( text ) => (
					<span key={ text }>{ text }</span>
				) ) }
			</ConfirmModal>
		</>
	);
};
