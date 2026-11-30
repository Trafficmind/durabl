import { __, sprintf } from 'lib/i18n';
import classNames from 'classnames';
import { formatDateTimeStamp } from 'lib/dates';
import { formatBytes } from 'lib/format';
import { SearchInput } from 'components/SearchInput';
import { HeaderSelect } from 'components/HeaderSelect';
import { Badge, BadgeTones } from 'components/Badge';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { DataTable } from 'components/DataTable';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';

import cdnStyles from '../../../cdn.module.css';
import styles from './styles.module.css';

const STATUS_FILTERS = [
	{ value: '', label: __( 'All statuses' ) },
	{ value: 'pending', label: __( 'Pending' ) },
	{ value: 'uploaded', label: __( 'Awaiting edge' ) },
	{ value: 'synced', label: __( 'Active' ) },
	{ value: 'modified', label: __( 'Modified' ) },
	{ value: 'failed', label: __( 'Failed' ) },
	{ value: 'deleted', label: __( 'Deleted' ) },
	{ value: 'origin', label: __( 'Kept on site' ) },
];

const TYPE_FILTERS = [
	{ value: '', label: __( 'All file types' ) },
	{ value: 'css', label: __( 'CSS' ) },
	{ value: 'js', label: __( 'JavaScript' ) },
	{ value: 'fonts', label: __( 'Fonts' ) },
	{ value: 'images', label: __( 'Images' ) },
	{ value: 'documents', label: __( 'Documents' ) },
];

const SOURCE_LABELS = {
	uploads: __( 'Uploads' ),
	theme: __( 'Themes' ),
	plugin: __( 'Plugins' ),
	core: __( 'WordPress core' ),
	content: __( 'Content' ),
};

const sourceLabel = ( source ) => SOURCE_LABELS[ source ] ?? source;

const STATUS_BADGES = {
	pending: { label: __( 'Pending' ), tone: BadgeTones.ACCENT },
	uploaded: { label: __( 'Awaiting edge' ), tone: BadgeTones.TEAL },
	synced: {
		label: __( 'Active' ),
		tone: BadgeTones.SUCCESS,
		className: cdnStyles.badgeSuccess,
	},
	modified: { label: __( 'Modified' ), tone: BadgeTones.CAUTION },
	failed: {
		label: __( 'Failed' ),
		tone: BadgeTones.CRITICAL,
		className: cdnStyles.badgeCritical,
	},
	deleted: { label: __( 'Deleted' ), tone: BadgeTones.SILVER },
	// A script the push serves from the site on purpose (`origin`): it loads files
	// relative to its own address, which the CDN copies do not keep.
	origin: { label: __( 'Kept on site' ), tone: BadgeTones.SILVER },
};

const StatusBadge = ( { status } ) => {
	const badge = STATUS_BADGES[ status ];
	if ( ! badge ) {
		return <span className={ styles.cellText }>—</span>;
	}
	return (
		<Badge
			tone={ badge.tone }
			className={ classNames( cdnStyles.badge, badge.className ) }
		>
			{ badge.label }
		</Badge>
	);
};

const formatSyncedAt = ( value ) => formatDateTimeStamp( value );

// Clickable per-origin breakdown: one tab per tracked source (plus "All"),
// each carrying its file count so every tracked location is visible without
// paging. Selecting a tab filters the table to that source.
const SourceTabs = ( { bySource, scopeTotal, active, onSelect } ) => {
	if ( ! bySource.length ) {
		return null;
	}

	const tabs = [
		{ key: '', label: __( 'All' ), count: scopeTotal },
		...bySource.map( ( item ) => ( {
			key: item.source,
			label: sourceLabel( item.source ),
			count: item.files,
		} ) ),
	].map( ( { key, label, count } ) => ( {
		key,
		label: sprintf(
			/* translators: 1: file source (e.g. Uploads), 2: number of tracked files from it */
			__( '%1$s (%2$s)' ),
			label,
			count
		),
	} ) );

	return (
		<SegmentedTabs
			tabs={ tabs }
			activeKey={ active }
			onSelect={ onSelect }
			label={ __( 'File sources' ) }
			size="sm"
			fit
			className={ styles.sourceTabs }
		/>
	);
};

export const CdnFilesList = ( {
	files,
	unavailable,
	loading,
	total,
	scopeTotal,
	page,
	setPage,
	totalPages,
	perPage,
	onPerPageChange,
	statusFilter,
	onStatusFilterChange,
	typeFilter,
	onTypeFilterChange,
	bySource,
	sourceFilter,
	onSourceSelect,
	search,
	onSearchChange,
	sort,
	onSort,
} ) => {
	// `source` is not in the backend sort whitelist
	// (CdnFilesRepository::SORT_COLUMNS), so its header is a plain label.
	// The tracks are the mockup's at its width and follow the box's width, never
	// the rows (styles.module.css, `.dataTable`).
	const columns = [
		{
			key: 'rel_path',
			header: __( 'File' ),
			sortable: true,
			track: 'minmax( 150px, 1fr )',
			truncate: true,
			render: ( f ) => f.rel_path,
		},
		{
			key: 'source',
			header: __( 'Source' ),
			sortable: false,
			track: 'var( --track-source )',
			className: styles.colSource,
			render: ( f ) => sourceLabel( f.source ),
		},
		{
			key: 'file_size',
			header: __( 'Size' ),
			sortable: true,
			track: 'var( --track-size )',
			className: styles.colSize,
			render: ( f ) => formatBytes( f.file_size ),
		},
		{
			key: 'last_synced_at',
			header: __( 'Last synced' ),
			sortable: true,
			track: 'var( --track-synced )',
			className: styles.colSynced,
			truncate: true,
			render: ( f ) => formatSyncedAt( f.last_synced_at ),
		},
		{
			key: 'sync_status',
			header: __( 'Status' ),
			sortable: true,
			track: 'var( --track-status )',
			className: styles.colStatus,
			render: ( f ) => <StatusBadge status={ f.sync_status } />,
		},
	];

	const rangeStart = total === 0 ? 0 : ( page - 1 ) * perPage + 1;
	const rangeEnd = Math.min( page * perPage, total );

	return (
		<DataTable
			unavailable={ unavailable }
			title={ __( 'Tracked files' ) }
			subtitle={ __( 'Review file synchronization status' ) }
			subtitleClassName={ styles.subtitle }
			divided={ false }
			variant="framed"
			cardClassName={ styles.card }
			headClassName={ styles.head }
			headerActions={
				<div className={ styles.filters }>
					<SearchInput
						iconPosition="leading"
						className={ classNames(
							styles.search,
							cdnStyles.searchInput
						) }
						value={ search }
						onChange={ onSearchChange }
						placeholder={ __( 'Search' ) }
					/>
					<HeaderSelect
						options={ STATUS_FILTERS }
						value={ statusFilter }
						onChange={ onStatusFilterChange }
					/>
					<HeaderSelect
						options={ TYPE_FILTERS }
						value={ typeFilter }
						onChange={ onTypeFilterChange }
					/>
				</div>
			}
			toolbar={
				<SourceTabs
					bySource={ bySource }
					scopeTotal={ scopeTotal }
					active={ sourceFilter }
					onSelect={ onSourceSelect }
				/>
			}
			columns={ columns }
			rows={ files }
			getRowKey={ ( f ) => f.id ?? f.rel_path }
			isLoading={ loading }
			emptyLabel={ __( 'No files tracked yet' ) }
			sort={ sort }
			onSort={ onSort }
			pagination={ {
				rangeStart,
				rangeEnd,
				total,
				canGoPrev: page > 1,
				canGoNext: page < totalPages,
				onPrev: () => setPage( page - 1 ),
				onNext: () => setPage( page + 1 ),
				perPageOptions: PER_PAGE_OPTIONS,
				perPage,
				onPerPageChange,
				show: total > PER_PAGE_OPTIONS[ 0 ].value,
			} }
			className={ styles.dataTable }
			scrollMinWidth={ 900 }
		/>
	);
};
