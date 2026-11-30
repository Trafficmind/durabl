import { __ } from 'lib/i18n';
import { getCountryOptions } from 'lib/countries';
import { SearchInput } from 'components/SearchInput';
import { HeaderSelect } from 'components/HeaderSelect';
import { SearchableSelect } from 'components/SearchableSelect';
import { Flag } from 'components/Flag';
import { DataTable } from 'components/DataTable';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { ExpandToggle } from 'components/ExpandToggle';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { SecurityEventActionBadge } from '../../../common/ActionBadge';
import { LogSnapshotDetail } from './LogSnapshotDetail';
import { useLogSnapshots } from './hooks/useLogSnapshots';
import table from '../../../common/ruleTable.module.css';
import styles from './styles.module.css';

// Country filter options — a searchable list with flag icons (same shape as the
// Create Rule country picker), led by an "All countries" reset option.
const COUNTRY_OPTIONS = [
	{ value: '', label: __( 'All countries' ) },
	...getCountryOptions().map( ( c ) => ( {
		value: c.value,
		label: c.label,
		icon: <Flag code={ c.value } size={ 20 } round />,
	} ) ),
];

/**
 * Event log table (Figma 10595:231564) — Date / Action / Country / IP address /
 * Service, with a search + action/country/service filters and a results pager
 * with its page-size picker.
 * Built on the shared DataTable; all state + row mapping lives in
 * useLogSnapshots.
 * @param {Object} props
 * @param {string} props.period page-level selected period.
 */
const LogSnapshotsTable = ( { period } ) => {
	const {
		unavailable,
		rows,
		isLoading,
		search,
		setSearch,
		actionFilter,
		setActionFilter,
		actionOptions,
		countryFilter,
		setCountryFilter,
		serviceFilter,
		setServiceFilter,
		serviceOptions,
		expandedId,
		toggleExpanded,
		rangeStart,
		rangeEnd,
		totalItems,
		showPagination,
		perPage,
		setPerPage,
		canGoPrev,
		canGoNext,
		onPrev,
		onNext,
	} = useLogSnapshots( { period } );

	const columns = [
		{
			key: 'chevron',
			header: '',
			className: styles.colChevron,
			render: ( row ) => (
				<ExpandToggle
					expanded={ expandedId === row.id }
					onClick={ () => toggleExpanded( row ) }
				/>
			),
		},
		{
			key: 'date',
			header: __( 'Date' ),
			className: styles.colDate,
			truncate: true,
			render: ( row ) => row.date,
		},
		{
			key: 'action',
			header: __( 'Action' ),
			className: styles.colAction,
			render: ( row ) => (
				<SecurityEventActionBadge action={ row.actionKey } />
			),
		},
		{
			key: 'country',
			header: __( 'Country' ),
			className: styles.colCountry,
			// No country (a private or unresolved address): Flag draws its globe.
			render: ( row ) => (
				<span className={ styles.country }>
					<Flag code={ row.country } size={ 22 } />
					<TruncatedLabel
						bare
						className={ styles.countryName }
						text={ row.country ? row.countryName : __( 'Unknown' ) }
					/>
				</span>
			),
		},
		{
			key: 'ip',
			header: __( 'IP address' ),
			className: styles.colIp,
			truncate: true,
			render: ( row ) => row.ip,
		},
		{
			key: 'service',
			header: __( 'Service' ),
			className: styles.colService,
			truncate: true,
			render: ( row ) => row.service,
		},
	];

	return (
		<DataTable
			unavailable={ unavailable }
			className={ table.card }
			variant="relaxed"
			boxed
			rowsDivided
			rulesToEdges
			divided={ false }
			title={ __( 'Event log' ) }
			subtitle={ __( 'Review requests and the actions applied to them' ) }
			toolbar={
				<div className={ table.filters }>
					<SearchInput
						className={ table.search }
						iconPosition="leading"
						value={ search }
						onChange={ setSearch }
						placeholder={ __( 'Search…' ) }
					/>
					<HeaderSelect
						className={ table.actionSelect }
						compact
						options={ actionOptions }
						value={ actionFilter }
						onChange={ setActionFilter }
						menuWidth="max-content"
					/>
					<SearchableSelect
						className={ styles.filterSelect }
						options={ COUNTRY_OPTIONS }
						value={ countryFilter }
						onChange={ setCountryFilter }
						placeholder={ __( 'All countries' ) }
						menuWidth="260px"
					/>
					<HeaderSelect
						className={ table.actionSelect }
						compact
						options={ serviceOptions }
						value={ serviceFilter }
						onChange={ setServiceFilter }
						menuWidth="max-content"
					/>
				</div>
			}
			columns={ columns }
			rows={ rows }
			// Below this the date, the badge, the country and the service run
			// into each other; a phone scrolls the rows instead.
			scrollMinWidth={ 900 }
			getRowKey={ ( row ) => row.id }
			// No rows: one row's height (Figma), not a block of white.
			emptyHeight={ 60 }
			isLoading={ isLoading }
			renderExpanded={ ( row ) => <LogSnapshotDetail row={ row } /> }
			isRowExpanded={ ( row ) => expandedId === row.id }
			onRowClick={ toggleExpanded }
			pagination={ {
				rangeStart,
				rangeEnd,
				total: totalItems,
				canGoPrev,
				canGoNext,
				onPrev,
				onNext,
				show: showPagination,
				perPageOptions: PER_PAGE_OPTIONS,
				perPage,
				onPerPageChange: setPerPage,
			} }
		/>
	);
};

export default LogSnapshotsTable;
