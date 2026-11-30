import { __ } from 'lib/i18n';
import { SearchInput } from 'components/SearchInput';
import { HeaderSelect } from 'components/HeaderSelect';
import { Button } from 'components/Button';
import { Toggle } from 'components/Toggle';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { DataTable } from 'components/DataTable';
import { PlusIcon, SquarePenIcon, Trash2Icon } from 'assets/icons';
import { ActionBadge } from '../../../common/ActionBadge';
import { EventsCell } from '../../../common/EventsCell';
import {
	LIMIT_RULE_ACTIONS,
	LIMIT_RULE_ACTION_LABELS,
	RATE_LIMIT_WAF_TYPE_LABELS,
} from '../../../constants';
import styles from '../../../common/ruleTable.module.css';

const ACTION_OPTIONS = [
	{ value: '', label: __( 'All actions' ) },
	...Object.values( LIMIT_RULE_ACTIONS ).map( ( a ) => ( {
		value: a,
		label: LIMIT_RULE_ACTION_LABELS[ a ],
	} ) ),
];

/**
 * Rate Limiting table (Figma 10595:223015, the Custom Rules table's layout) —
 * Name / Action / Type / Events (24h) / Enabled / a ⋮ menu (Edit, Delete),
 * with a search + action filter + Create Rule header and a results pager with
 * its page-size picker. A click on a row outside its controls opens the rule's
 * editor, as the menu's Edit does. Pure render on the shared DataTable; state
 * lives in useRateLimits.
 * @param {Object} props                 hook return from useRateLimits
 * @param          props.rules
 * @param          props.stats
 * @param          props.isLoading
 * @param          props.search
 * @param          props.setSearch
 * @param          props.actionFilter
 * @param          props.setActionFilter
 * @param          props.savingIds
 * @param          props.handleEdit
 * @param          props.handleToggle
 * @param          props.handleDelete
 * @param          props.handleCreate
 * @param          props.rangeStart
 * @param          props.rangeEnd
 * @param          props.totalItems
 * @param          props.showPagination
 * @param          props.perPage
 * @param          props.setPerPage
 * @param          props.canGoPrev
 * @param          props.canGoNext
 * @param          props.onPrev
 * @param          props.onNext
 * @param          props.unavailable
 */
const RateLimitsTable = ( {
	rules,
	stats,
	isLoading,
	search,
	setSearch,
	actionFilter,
	setActionFilter,
	savingIds,
	handleEdit,
	handleToggle,
	handleDelete,
	handleCreate,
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
			key: 'name',
			header: __( 'Name' ),
			className: styles.colName,
			truncate: true,
			render: ( rule ) => rule.name,
		},
		{
			key: 'action',
			header: __( 'Action' ),
			className: styles.colAction,
			render: ( rule ) => (
				<ActionBadge action={ rule.threshold_action } />
			),
		},
		{
			key: 'type',
			header: __( 'Type' ),
			className: styles.colType,
			truncate: true,
			render: ( rule ) =>
				RATE_LIMIT_WAF_TYPE_LABELS[ rule.scope_type ] ||
				rule.scope_type,
		},
		{
			key: 'events',
			header: __( 'Events (24h)' ),
			className: styles.colEvents,
			cellClassName: styles.colEventsCell,
			render: ( rule ) => (
				<EventsCell
					stats={ stats }
					ruleId={ rule.id }
					tooltipLabel={ __( 'Requests' ) }
					fill
				/>
			),
		},
		{
			key: 'enabled',
			header: __( 'Enabled' ),
			className: styles.colEnabled,
			render: ( rule ) => (
				<Toggle
					active={ !! rule.enabled }
					// An unsupported rule cannot be switched on until its expression
					// is edited (the backend refuses it); switching one off stays open.
					disabled={
						savingIds.has( rule.id ) ||
						( rule.unsupported === true && ! rule.enabled )
					}
					onClick={ () => handleToggle( rule, ! rule.enabled ) }
					label={ __( 'Enabled' ) }
				/>
			),
		},
		{
			key: 'actions',
			header: '',
			className: styles.colActions,
			render: ( rule ) => (
				<RowActionsMenu
					label={ __( 'Rule actions' ) }
					menuClassName={ styles.rowMenu }
					items={ [
						{
							key: 'edit',
							label: __( 'Edit' ),
							icon: <SquarePenIcon size={ 20 } />,
							onClick: () => handleEdit( rule ),
						},
						{
							key: 'delete',
							label: __( 'Delete' ),
							icon: <Trash2Icon size={ 20 } />,
							onClick: () => handleDelete( rule ),
						},
					] }
				/>
			),
		},
	];

	return (
		<DataTable
			unavailable={ unavailable }
			className={ styles.card }
			cardClassName={ styles.ruleCard }
			variant="relaxed"
			boxed
			rowsDivided
			rulesToEdges
			toolbar={
				<>
					<div className={ styles.filters }>
						<SearchInput
							className={ styles.search }
							iconPosition="leading"
							value={ search }
							onChange={ setSearch }
							placeholder={ __( 'Search…' ) }
						/>
						<HeaderSelect
							className={ styles.actionSelect }
							compact
							options={ ACTION_OPTIONS }
							value={ actionFilter }
							onChange={ setActionFilter }
						/>
					</div>
					<Button
						className={ styles.create }
						icon={ <PlusIcon /> }
						onClick={ handleCreate }
					>
						{ __( 'Create rule' ) }
					</Button>
				</>
			}
			columns={ columns }
			rows={ rules }
			// The width below which the rows scroll sideways is set beside the
			// column layout it follows (ruleTable.module.css).
			scrollMinWidth="var( --rule-table-floor )"
			getRowKey={ ( rule ) => rule.id }
			onRowClick={ handleEdit }
			// No rows: one row's height (Figma), not a block of white.
			emptyHeight={ 72 }
			isLoading={ isLoading }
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

export default RateLimitsTable;
