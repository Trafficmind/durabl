import { __ } from 'lib/i18n';
import { SearchInput } from 'components/SearchInput';
import { HeaderSelect } from 'components/HeaderSelect';
import { DataTable } from 'components/DataTable';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import RuleStatePill from '../RuleStatePill';
import RuleDescription from './RuleDescription';
import styles from './styles.module.css';

const STATUS_OPTIONS = [
	{ value: '', label: __( 'All statuses' ) },
	{ value: 'enabled', label: __( 'Enabled' ) },
	{ value: 'disabled', label: __( 'Disabled' ) },
];

/**
 * OWASP Rules table (Figma 111:6394). "Rule State" is the interactive
 * enable/disable control (boolean, the panel model). Pure render on the shared
 * DataTable; state lives in the business hook.
 * @param root0
 * @param root0.rules
 * @param root0.isLoading
 * @param root0.search
 * @param root0.setSearch
 * @param root0.statusFilter
 * @param root0.setStatusFilter
 * @param root0.savingIds
 * @param root0.handleToggle
 * @param root0.handleRowToggle
 * @param root0.rangeStart
 * @param root0.rangeEnd
 * @param root0.totalItems
 * @param root0.showPagination
 * @param root0.perPage
 * @param root0.setPerPage
 * @param root0.canGoPrev
 * @param root0.canGoNext
 * @param root0.onPrev
 * @param root0.onNext
 * @param root0.unavailable
 */
const OWASPRulesTable = ( {
	rules,
	isLoading,
	search,
	setSearch,
	statusFilter,
	setStatusFilter,
	savingIds,
	handleToggle,
	handleRowToggle,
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
	unavailable,
} ) => {
	const columns = [
		{
			key: 'id',
			header: __( 'Rule ID' ),
			className: styles.colId,
			truncate: true,
			render: ( rule ) => rule.rule_id,
		},
		{
			key: 'description',
			header: __( 'Description' ),
			className: styles.colDesc,
			render: ( rule ) => <RuleDescription rule={ rule } />,
		},
		{
			key: 'state',
			header: __( 'Status' ),
			className: styles.colState,
			render: ( rule ) => (
				<RuleStatePill
					enabled={ rule.enabled }
					disabled={ savingIds?.has( rule.rule_id ) }
					onChange={ ( enabled ) => handleToggle( rule, enabled ) }
				/>
			),
		},
		{
			key: 'events',
			header: __( 'Events (24h)' ),
			className: styles.colEvents,
			truncate: true,
			render: ( rule ) => rule.events_24h ?? 0,
		},
	];

	return (
		<DataTable
			unavailable={ unavailable }
			className={ styles.card }
			variant="relaxed"
			boxed
			rowsDivided
			rulesToEdges
			divided={ false }
			title={ __( 'OWASP rules' ) }
			subtitle={ __(
				'Enable or disable individual OWASP Core Rule Set rules'
			) }
			headerActions={
				<div className={ styles.filters }>
					<SearchInput
						className={ styles.search }
						iconPosition="leading"
						value={ search }
						onChange={ setSearch }
						placeholder={ __( 'Search…' ) }
					/>
					<HeaderSelect
						className={ styles.statusSelect }
						compact
						options={ STATUS_OPTIONS }
						value={ statusFilter }
						onChange={ setStatusFilter }
					/>
				</div>
			}
			columns={ columns }
			rows={ rules }
			getRowKey={ ( rule ) => rule.rule_id }
			onRowClick={ handleRowToggle }
			isLoading={ isLoading }
			// No rows: one row's height (Figma), however tall the group list
			// beside it stretches the card.
			emptyHeight={ 68 }
			emptyGrows={ false }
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

export default OWASPRulesTable;
