import { __ } from 'lib/i18n';
import { SearchInput } from 'components/SearchInput';
import { Select } from 'components/Select';
import { Button } from 'components/Button';
import { PageModal } from 'components/PageModal';
import { ConfirmModal } from 'components/ConfirmModal';
import DatePicker from 'components/DatePicker';
import { Flag } from 'components/Flag';
import { DataTable } from 'components/DataTable';
import { FiltersToggle } from 'components/FiltersToggle';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { ExpandToggle } from 'components/ExpandToggle';
import { CheckLucideIcon, PlusIcon, RemoveIcon } from 'assets/icons';
import ActionBadge from '../components/ActionBadge';
import StatusBadge from '../components/StatusBadge';
import ScoreBar from '../components/ScoreBar';
import ManualActionForm from '../components/ManualActionForm';
import ScoreDetails from '../components/ScoreDetails';
import DecisionEvidence from '../components/DecisionEvidence';
import {
	ACTION_FILTER_OPTIONS,
	LIST_MODE_OPTIONS,
	STATUS_FILTER_OPTIONS,
} from '../constants';
import { useBotDetectionLogs } from './hooks/useBotDetectionLogs';
import s from './styles.module.css';

// Columns only a rule can fill: a log row has no applied action, no expiry and
// nothing to unlock, so in the logs mode they would be four permanently empty
// cells.
const RULE_ONLY_COLUMNS = [ 'action', 'ended', 'status', 'remove' ];

const TABLE_MIN_WIDTH = 900;

export const BotDetectionLogs = () => {
	const {
		unavailable,
		keepControls,
		showDomain,
		items,
		expandedKey,
		toggleExpanded,
		isLoading,
		emptyLabel,
		mode,
		isLogsMode,
		changeMode,
		sort,
		toggleSort,
		search,
		setSearch,
		draft,
		setDraftField,
		setDraftDate,
		draftDateFrom,
		draftDateTo,
		draftDateFromMax,
		today,
		applyFilters,
		resetFilters,
		seedDraft,
		rangeStart,
		rangeEnd,
		totalCount,
		showPagination,
		perPage,
		perPageOptions,
		setPerPage,
		canGoPrev,
		canGoNext,
		goPrev,
		goNext,
		showModal,
		setShowModal,
		manualAction,
		setManualAction,
		ipError,
		ipFieldRef,
		canSubmit,
		handleCreate,
		requestRemove,
		removeTarget,
		cancelRemove,
		confirmRemove,
		isRemoving,
		removingId,
	} = useBotDetectionLogs();

	const allColumns = [
		{
			// Only rows with a breakdown or evidence expand; the rest show no
			// affordance.
			key: 'expand',
			header: '',
			className: s.colExpand,
			render: ( item ) =>
				item.expandable ? (
					<ExpandToggle
						expanded={ expandedKey === item.key }
						onClick={ () => toggleExpanded( item ) }
						label={ __( 'Toggle score breakdown' ) }
						size="lg"
					/>
				) : null,
		},
		{
			key: 'ip',
			header: __( 'IP address' ),
			className: s.colIp,
			// The country's flag before the address, its name on hover; a
			// globe for an address that resolved to none.
			render: ( item ) => (
				<>
					<Flag
						code={ item.countryCode }
						label={ item.countryName || undefined }
						size={ 22 }
					/>
					<TruncatedLabel
						bare
						className={ s.ipAddress }
						text={ item.ip }
					/>
				</>
			),
		},
		...( showDomain
			? [
					{
						key: 'domain',
						header: __( 'Domain' ),
						className: s.colDomain,
						render: ( item ) => (
							<TruncatedLabel
								text={ item.host }
								className={ s.domainLabel }
							/>
						),
					},
			  ]
			: [] ),
		{
			key: 'action',
			header: __( 'Action' ),
			className: s.colAction,
			render: ( item ) => <ActionBadge action={ item.action } />,
		},
		{
			key: 'score',
			header: __( 'Score' ),
			className: s.colScore,
			sortable: true,
			render: ( item ) =>
				item.isManual ? (
					<span className={ s.scoreValue }>{ __( 'Manual' ) }</span>
				) : (
					<>
						<span className={ s.scoreValue }>{ item.score }</span>
						<ScoreBar score={ item.score } />
					</>
				),
		},
		{
			key: 'started',
			header: __( 'Detected' ),
			className: s.colStarted,
			render: ( item ) => (
				<TruncatedLabel
					text={ item.startedText }
					className={ s.startedLabel }
				/>
			),
		},
		{
			key: 'ended',
			header: __( 'Active until' ),
			className: s.colEnded,
			render: ( item ) => (
				<TruncatedLabel
					text={ item.endedText }
					className={ s.endedLabel }
				/>
			),
		},
		{
			key: 'status',
			header: __( 'Status' ),
			className: s.colStatus,
			render: ( item ) => <StatusBadge status={ item.status } />,
		},
		{
			key: 'remove',
			header: '',
			className: s.colRemove,
			render: ( item ) => {
				// Log rows are analytics only — there is no rule to unlock, so
				// they get no remove button.
				if ( ! item.id ) {
					return null;
				}

				// An already-deleted action has nothing left to unlock, and the
				// row mid-request must not be re-submitted.
				const disabled =
					item.status === 'deleted' || removingId === item.id;
				return (
					<button
						type="button"
						className={ s.removeBtn }
						onClick={ () => requestRemove( item.id ) }
						disabled={ disabled }
						aria-label={ __( 'Remove' ) }
					>
						<RemoveIcon size={ 26 } />
					</button>
				);
			},
		},
	];

	const columns = isLogsMode
		? allColumns
				.filter(
					( column ) => ! RULE_ONLY_COLUMNS.includes( column.key )
				)
				.map( ( column ) =>
					'started' === column.key
						? {
								...column,
								className: `${ column.className } ${ s.colEnd }`,
						  }
						: column
				)
		: allColumns;

	return (
		<>
			<DataTable
				unavailable={ unavailable }
				keepControls={ keepControls }
				title={ __( 'Mitigation actions' ) }
				subtitle={ __(
					'Review block, challenge and allow actions, including expiry times'
				) }
				headerActions={
					<div className={ s.actions }>
						<div className={ s.search }>
							<SearchInput
								iconPosition="leading"
								value={ search }
								onChange={ setSearch }
								placeholder={ __( 'Search…' ) }
							/>
						</div>

						<div className={ s.mode }>
							<Select
								options={ LIST_MODE_OPTIONS }
								value={ mode }
								onChange={ changeMode }
							/>
						</div>

						{ /* 610: a quarter of the row holds a picked date — "May
						   30, 2026" is 92px in Inter 14px — beside the field's
						   clear button. */ }
						<FiltersToggle
							panelWidth={ 610 }
							panelPadding="16px"
							onOpen={ seedDraft }
						>
							{ ( close ) => (
								<div className={ s.filtersPanelBody }>
									<div className={ s.filtersRow }>
										{ /* A log row has neither an applied
										     action nor a lifecycle, so neither
										     filter is offered in that mode. */ }
										{ ! isLogsMode && (
											<>
												<div
													className={ s.filterField }
												>
													<Select
														options={
															ACTION_FILTER_OPTIONS
														}
														value={
															draft.action_type
														}
														onChange={ ( v ) =>
															setDraftField(
																'action_type',
																v
															)
														}
													/>
												</div>
												<div
													className={ s.filterField }
												>
													<Select
														options={
															STATUS_FILTER_OPTIONS
														}
														value={ draft.status }
														onChange={ ( v ) =>
															setDraftField(
																'status',
																v
															)
														}
													/>
												</div>
											</>
										) }
										<div className={ s.filterField }>
											<div className={ s.scoreRange }>
												<input
													type="number"
													className={ s.scoreInput }
													min={ 0 }
													max={ 100 }
													value={ draft.score_from }
													onChange={ ( e ) =>
														setDraftField(
															'score_from',
															e.target.value
														)
													}
													placeholder={ __(
														'Score from'
													) }
													aria-label={ __(
														'Score from'
													) }
												/>
												<input
													type="number"
													className={ s.scoreInput }
													min={ 0 }
													max={ 100 }
													value={ draft.score_to }
													onChange={ ( e ) =>
														setDraftField(
															'score_to',
															e.target.value
														)
													}
													placeholder={ __(
														'Score to'
													) }
													aria-label={ __(
														'Score to'
													) }
												/>
											</div>
										</div>
										<div className={ s.dateField }>
											<DatePicker
												selected={ draftDateFrom }
												onChange={ ( date ) =>
													setDraftDate(
														'date_from',
														date
													)
												}
												maxDate={ draftDateFromMax }
												placeholderText={ __(
													'Start date'
												) }
											/>
										</div>
										<div className={ s.dateField }>
											<DatePicker
												selected={ draftDateTo }
												onChange={ ( date ) =>
													setDraftDate(
														'date_to',
														date
													)
												}
												minDate={ draftDateFrom }
												maxDate={ today }
												placeholderText={ __(
													'End date'
												) }
											/>
										</div>
									</div>
									<div className={ s.filtersActions }>
										<Button
											variant="secondary"
											onClick={ resetFilters }
										>
											{ __( 'Reset' ) }
										</Button>
										<Button
											icon={
												<CheckLucideIcon
													strokeWidth={ 1.95 }
												/>
											}
											onClick={ () => {
												applyFilters();
												close();
											} }
										>
											{ __( 'Apply' ) }
										</Button>
									</div>
								</div>
							) }
						</FiltersToggle>

						<Button
							icon={ <PlusIcon /> }
							onClick={ () => setShowModal( ( v ) => ! v ) }
						>
							{ __( 'Add action' ) }
						</Button>
					</div>
				}
				// No rule under the heading: the head and rows sit in a bordered
				// box of their own (Figma), their rules running to its sides.
				divided={ false }
				boxed
				rulesToEdges
				headRowClassName={ s.headRow }
				columns={ columns }
				rows={ items }
				scrollMinWidth={ TABLE_MIN_WIDTH }
				getRowKey={ ( item ) => item.key }
				isLoading={ isLoading }
				emptyLabel={ emptyLabel }
				sort={ sort }
				onSort={ toggleSort }
				isRowExpanded={ ( item ) => expandedKey === item.key }
				onRowClick={ toggleExpanded }
				renderExpanded={ ( item ) => (
					<div className={ s.detail }>
						<DecisionEvidence
							action={ item.action }
							isManual={ item.isManual }
							evidence={ item.evidence }
						/>
						<ScoreDetails details={ item.scoreDetails } />
					</div>
				) }
				pagination={ {
					rangeStart,
					rangeEnd,
					total: totalCount,
					canGoPrev,
					canGoNext,
					onPrev: goPrev,
					onNext: goNext,
					show: showPagination,
					perPageOptions,
					perPage,
					onPerPageChange: setPerPage,
				} }
			/>

			<PageModal
				open={ showModal }
				onClose={ () => setShowModal( false ) }
				title={ __( 'Add Manual Action' ) }
				subtitle={ __( 'Manually manage bot actions' ) }
				submitLabel={ __( 'Create Action' ) }
				submitDisabled={ ! canSubmit }
				onSubmit={ handleCreate }
				asForm
				width={ 420 }
				footerAlign="stretch"
				buttonSize="lg"
				closeButton
				divided
			>
				<ManualActionForm
					manualAction={ manualAction }
					setManualAction={ setManualAction }
					ipError={ ipError }
					ipFieldRef={ ipFieldRef }
				/>
			</PageModal>

			<ConfirmModal
				open={ !! removeTarget }
				title={ __( 'Remove action' ) }
				destructive
				confirmLabel={ __( 'Remove' ) }
				onConfirm={ confirmRemove }
				onCancel={ cancelRemove }
				busy={ isRemoving }
			>
				{ __(
					'This lifts the block or challenge applied to this IP address'
				) }
			</ConfirmModal>
		</>
	);
};
