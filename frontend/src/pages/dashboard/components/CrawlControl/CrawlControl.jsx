import { __ } from 'lib/i18n';

import { Toggle } from 'components/Toggle';
import { Badge, BadgeTones } from 'components/Badge';
import { ConfirmModal } from 'components/ConfirmModal';
import { DataTable } from 'components/DataTable';
import MiniChart from 'components/MiniChart';
import {
	crawlerCategory,
	crawlerCompany,
	crawlerName,
} from 'lib/crawlerCatalogue';
import { useCrawlerBlockConfirmation } from 'hooks/useCrawlerBlockConfirmation';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { CardFooterLink } from '../CardFooterLink';
import { useCrawlControl } from './hooks/useCrawlControl';

import styles from './styles.module.css';

// Looked up, never chosen by a ternary between two `__()` calls, which the
// minifier folds into one call the extractor cannot read.
const EMPTY_LABEL = {
	filtered: __( 'No crawlers match the selected filters' ),
	none: __( 'No crawlers found' ),
};

export const CrawlControl = ( { period, basis } ) => {
	const {
		rows,
		period: resolvedPeriod,
		isLoading,
		isError,
		isFiltered,
		viewAllUrl,
		showControls,
		pendingId,
		handleToggleActive,
		pendingBlock,
		confirmPendingBlock,
		cancelPendingBlock,
	} = useCrawlControl( { period } );
	// Worded for the row parked and the layer that will enforce the block.
	const confirmation = useCrawlerBlockConfirmation( pendingBlock?.crawlers );

	const baseColumns = [
		{
			key: 'crawler',
			header: __( 'Crawler' ),
			className: styles.colCrawler,
			headClassName: styles.headCell,
			render: ( row ) => (
				<>
					<TruncatedLabel
						bare
						className={ styles.crawlerName }
						text={ crawlerName( row ) }
					/>
					<TruncatedLabel
						bare
						className={ styles.crawlerCompany }
						text={ crawlerCompany( row ) }
					/>
				</>
			),
		},
		{
			key: 'category',
			header: __( 'Category' ),
			className: styles.colCategory,
			headClassName: styles.headCell,
			render: ( row ) => (
				<Badge tone={ BadgeTones.SILVER }>
					{ crawlerCategory( row ) }
				</Badge>
			),
		},
		{
			key: 'traffic',
			header: __( 'Traffic' ),
			className: styles.colTraffic,
			headClassName: styles.headCell,
			render: ( row ) => (
				<>
					<MiniChart
						data={ row.history }
						period={ resolvedPeriod }
						width={ 84 }
					/>
					<div className={ styles.trafficStats }>
						<span className={ styles.trafficAllowed }>
							{ `${ __( 'Allowed' ) } ${ row.allowed }` }
						</span>
						<span className={ styles.trafficBlocked }>
							{ `${ __( 'Blocked' ) } ${ row.blocked }` }
						</span>
					</div>
				</>
			),
		},
	];

	// Action (Toggle) is only meaningful when the caller allows control from
	// this widget — omit the whole column rather than rendering an empty cell.
	const columns = showControls
		? [
				...baseColumns,
				{
					key: 'action',
					header: __( 'Action' ),
					className: styles.colAction,
					headClassName: styles.headCell,
					render: ( row ) => (
						<Toggle
							active={ row.active }
							disabled={ pendingId === ( row.id ?? row.code ) }
							onClick={ () =>
								handleToggleActive( row, row.active )
							}
						/>
					),
				},
		  ]
		: baseColumns;

	return (
		<>
			<DataTable
				basis={ basis }
				title={ __( 'Crawl Control' ) }
				subtitle={ __( 'Manage how crawlers access your site' ) }
				bare
				cardClassName={ styles.card }
				className={ styles.dataTable }
				headRowClassName={ styles.headRow }
				columns={ columns }
				rows={ rows }
				getRowKey={ ( row ) => row.id ?? row.code }
				onRowClick={
					showControls
						? ( row ) =>
								pendingId !== ( row.id ?? row.code ) &&
								handleToggleActive( row, row.active )
						: undefined
				}
				switchRows
				isLoading={ isLoading }
				// Below the half-row width (the card never gets narrower than its
				// 600px basis beside Requests Trend) — scrolls on phones only.
				scrollMinWidth={ 540 }
				emptyLabel={ EMPTY_LABEL[ isFiltered ? 'filtered' : 'none' ] }
				// "View all" opens the full Crawl Control page, which reads the
				// same endpoint — offering it after that read failed sends the
				// operator to a second empty screen. This card knows its own
				// query's verdict, so it says so rather than asking the page.
				unavailable={ isError }
				footer={
					isError || ! viewAllUrl ? undefined : (
						// The last row's separator is the line above it.
						<CardFooterLink href={ viewAllUrl } ruled={ false }>
							{ __( 'View all' ) }
						</CardFooterLink>
					)
				}
			/>

			{ /* The same question the Crawl Control table asks: this card lists the
			     same catalogue and its switch writes the same status, so a block
			     armed from here must not skip the warning. Not `destructive` — one
			     click puts it back. */ }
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
