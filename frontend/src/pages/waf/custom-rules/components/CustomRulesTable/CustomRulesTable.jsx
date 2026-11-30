import { __ } from 'lib/i18n';
import { SearchInput } from 'components/SearchInput';
import { HeaderSelect } from 'components/HeaderSelect';
import { Button } from 'components/Button';
import { Toggle } from 'components/Toggle';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { DataTable } from 'components/DataTable';
import { PlusIcon, SquarePenIcon, Trash2Icon } from 'assets/icons';
import { parseExpression } from '../../../common/utils';
import { ActionBadge } from '../../../common/ActionBadge';
import { EventsCell } from '../../../common/EventsCell';
import {
	CUSTOM_RULE_ACTIONS,
	CUSTOM_RULE_ACTION_LABELS,
	CUSTOM_WAF_RULE_TYPES_LABELS,
} from '../../../constants';
import styles from '../../../common/ruleTable.module.css';

const ACTION_OPTIONS = [
	{ value: '', label: __( 'All actions' ) },
	...Object.values( CUSTOM_RULE_ACTIONS ).map( ( a ) => ( {
		value: a,
		label: CUSTOM_RULE_ACTION_LABELS[ a ],
	} ) ),
];

// Distinct field labels referenced by a rule's expression, joined for display
// (e.g. "Country", "IP Address"). Falls back to the raw field when unmapped.
const ruleTypeLabel = ( expression ) => {
	const fields = new Set(
		parseExpression( expression || '' ).flatMap( ( g ) =>
			g.conditions.map( ( c ) => c.field )
		)
	);
	return [ ...fields ]
		.map( ( field ) => CUSTOM_WAF_RULE_TYPES_LABELS[ field ] || field )
		.join( ', ' );
};

/**
 * Custom Rules table (Figma 10595:219670) — Name / Action / Type / Events (24h)
 * / Enabled / a ⋮ menu (Edit, Delete), with a search + action filter + Create
 * rule header and a results pager with its page-size picker. A click on a row
 * outside its controls opens the rule's editor, as the menu's Edit does. Pure
 * render on the shared DataTable; state lives in useCustomRulesList.
 * @param {Object} props                 hook return from useCustomRulesList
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
const CustomRulesTable = ( {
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
			render: ( rule ) => <ActionBadge action={ rule.action } />,
		},
		{
			key: 'type',
			header: __( 'Type' ),
			className: styles.colType,
			truncate: true,
			render: ( rule ) => ruleTypeLabel( rule.expression ),
		},
		{
			key: 'events',
			header: __( 'Events (24h)' ),
			className: styles.colEvents,
			cellClassName: styles.colEventsCell,
			render: ( rule ) => (
				<EventsCell stats={ stats } ruleId={ rule.id } fill />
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

export default CustomRulesTable;
