import { __ } from 'lib/i18n';
import { getCountryName } from 'lib/countries';
import { SearchInput } from 'components/SearchInput';
import { HeaderSelect } from 'components/HeaderSelect';
import { Button } from 'components/Button';
import { Badge, BadgeTones } from 'components/Badge';
import { IconButton } from 'components/IconButton';
import { Flag } from 'components/Flag';
import { DataTable } from 'components/DataTable';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { ExpandToggle } from 'components/ExpandToggle';
import { PlusIcon, Trash2Icon } from 'assets/icons';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { ActionBadge } from '../../../common/ActionBadge';
import {
	RULE_TYPES,
	RULE_TYPE_LABELS,
	ruleSourceLabel,
} from '../../../constants';
import { useRuleHistory } from '../../hooks/useRuleHistory';
import table from '../../../common/ruleTable.module.css';
import s from './styles.module.css';

// A cloud rule the local firewall cannot apply (`edge_only` on the row — an action
// outside the plugin's vocabulary, such as an IP-tables ban) runs only at the edge: it is not
// copied to this server, so while the local pipeline enforces it protects nothing
// yet. The status line counts such rules; the badge marks which rows.
const EdgeOnlyBadge = ( { rule } ) =>
	rule.edge_only === true ? (
		<Badge tone={ BadgeTones.ACCENT }>{ __( 'Edge only' ) }</Badge>
	) : null;

// Value cell (Figma 10595:225593) — a 22px flag 12px before the value on one
// line: a Country rule's flag and resolved name, an IP rule's address after the
// flag of its country (`country_code`, filled in by the backend) or Flag's globe
// when it has none.
const ValueCell = ( { rule } ) => {
	const isCountry = rule.configuration_type === RULE_TYPES.COUNTRY;
	return (
		<span className={ s.value }>
			<Flag
				code={
					isCountry ? rule.configuration_value : rule.country_code
				}
				size={ 22 }
			/>
			<TruncatedLabel
				bare
				className={ s.valueText }
				text={
					isCountry
						? getCountryName( rule.configuration_value )
						: rule.configuration_value
				}
			/>
			<EdgeOnlyBadge rule={ rule } />
		</span>
	);
};

// The history columns (Figma 10595:228087): an empty lead column under the
// chevron, a date wide enough for its timestamp, then IP, Action, Period and
// Released.
const HISTORY_COLUMNS = [
	{ key: 'lead', header: '', className: s.colChevron, render: () => null },
	{
		key: 'date',
		header: __( 'Date' ),
		className: s.colDate,
		truncate: true,
		render: ( row ) => row.date,
	},
	{
		key: 'ip',
		header: __( 'IP' ),
		className: s.colIp,
		cellClassName: s.historyIp,
		truncate: true,
		render: ( row ) => row.ip,
	},
	{
		key: 'action',
		header: __( 'Action' ),
		className: s.colHistoryAction,
		render: ( row ) =>
			row.isUnlock ? (
				<Badge tone={ BadgeTones.SILVER }>
					{ __( 'Unlock (Manually)' ) }
				</Badge>
			) : (
				<ActionBadge action={ row.action } />
			),
	},
	{
		key: 'period',
		header: __( 'Period' ),
		className: s.colPeriod,
		truncate: true,
		render: ( row ) => row.period,
	},
	{
		key: 'released',
		header: __( 'Released' ),
		className: s.colReleased,
		truncate: true,
		render: ( row ) => row.released,
	},
];

// Expanded change-history table (Figma 10595:228087) — Date / IP / Action /
// Period / Released on the shared DataTable, on a grey band across the box
// under the row. Pure
// render; the data + formatting live in useRuleHistory.
const RuleHistoryTable = ( { ruleId } ) => {
	const { rows, isLoading, unavailable } = useRuleHistory( ruleId );

	return (
		<DataTable
			bare
			frameless
			variant="relaxed"
			rowsDivided
			rulesToEdges
			cardClassName={ s.history }
			columns={ HISTORY_COLUMNS }
			rows={ rows }
			getRowKey={ ( row ) => row.key }
			isLoading={ isLoading }
			unavailable={ unavailable }
			emptyLabel={ __( 'No actions found' ) }
			emptyHeight={ 48 }
			hideHeadWhenEmpty
		/>
	);
};

/**
 * IP Access List table (Figma 10595:225573) — Type / Value / Action / Source with
 * a search + action/source filters + Create Rule header and a results pager.
 * A leading chevron on every row expands its change-history sub-table; the
 * trash deletes. Pure render on the shared DataTable; all state lives in
 * useIPAccessRulesList.
 * @param {Object} props                     hook return from useIPAccessRulesList
 * @param          props.rules
 * @param          props.isLoading
 * @param          props.search
 * @param          props.setSearch
 * @param          props.actionFilter
 * @param          props.setActionFilter
 * @param          props.actionOptions
 * @param          props.sourceFilter
 * @param          props.setSourceFilter
 * @param          props.sourceOptions
 * @param          props.expandedId
 * @param          props.handleToggleActions
 * @param          props.handleCreate
 * @param          props.handleDelete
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
export const AccessRulesTable = ( {
	rules,
	unavailable,
	isLoading,
	search,
	setSearch,
	actionFilter,
	setActionFilter,
	actionOptions,
	sourceFilter,
	setSourceFilter,
	sourceOptions,
	expandedId,
	handleToggleActions,
	handleCreate,
	handleDelete,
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
} ) => {
	const columns = [
		{
			key: 'chevron',
			header: '',
			className: s.colChevron,
			cellClassName: s.colChevronCell,
			render: ( rule ) => (
				<ExpandToggle
					expanded={ expandedId === rule.id }
					onClick={ () => handleToggleActions( rule ) }
					label={ __( 'Toggle history' ) }
				/>
			),
		},
		{
			key: 'type',
			header: __( 'Type' ),
			className: s.colType,
			truncate: true,
			render: ( rule ) =>
				RULE_TYPE_LABELS[ rule.configuration_type ] ??
				rule.configuration_type,
		},
		{
			key: 'value',
			header: __( 'Value' ),
			className: s.colValue,
			render: ( rule ) => <ValueCell rule={ rule } />,
		},
		{
			key: 'action',
			header: __( 'Action' ),
			className: s.colAction,
			render: ( rule ) => <ActionBadge action={ rule.action } />,
		},
		{
			key: 'source',
			header: __( 'Source' ),
			className: s.colSource,
			render: ( rule ) => (
				<Badge tone={ BadgeTones.SILVER }>
					{ ruleSourceLabel( rule.source ) }
				</Badge>
			),
		},
		{
			key: 'actions',
			header: '',
			className: s.colActions,
			render: ( rule ) => (
				<IconButton
					danger
					label={ __( 'Delete rule' ) }
					onClick={ () => handleDelete( rule ) }
				>
					<Trash2Icon />
				</IconButton>
			),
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
			toolbar={
				<>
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
						/>
						<HeaderSelect
							className={ table.actionSelect }
							compact
							options={ sourceOptions }
							value={ sourceFilter }
							onChange={ setSourceFilter }
						/>
					</div>
					<Button
						className={ table.create }
						icon={ <PlusIcon /> }
						onClick={ handleCreate }
					>
						{ __( 'Create rule' ) }
					</Button>
				</>
			}
			columns={ columns }
			rows={ rules }
			// Below this the percentage columns squeeze an address to "192…" and
			// the trash over the Source pill; a phone scrolls the rows instead.
			scrollMinWidth={ 720 }
			getRowKey={ ( rule ) => rule.id }
			// No rows: one row's height (Figma), not a block of white.
			emptyHeight={ 72 }
			isLoading={ isLoading }
			renderExpanded={ ( rule ) => (
				<RuleHistoryTable ruleId={ rule.id } />
			) }
			isRowExpanded={ ( rule ) => expandedId === rule.id }
			onRowClick={ handleToggleActions }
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
