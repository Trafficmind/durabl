import { __, sprintf } from 'lib/i18n';
import { HeaderSwitcher } from 'components/HeaderSwitcher';
import { TablePagination, PER_PAGE_OPTIONS } from 'components/TablePagination';
import { Button } from 'components/Button';
import { HeaderSelect } from 'components/HeaderSelect';
import { DataUnavailable } from 'components/DataUnavailable';
import styles from '../../../scan.module.css';
import { ScanIssueRow } from '../IssueRow';
import { ScanAreas } from '../ScanAreas';
import { DeleteFileDialog } from '../DeleteFileDialog';
import { RepairFileDialog } from '../RepairFileDialog';
import { DeletedFiles } from '../DeletedFiles';
import { SEVERITY_META, SEVERITY_ORDER } from '../../../constants';
import { useScanResults } from './hooks/useScanResults';
import { LIST_STATE } from './hooks/scanResultsState';

// Severity filter options, derived from the single SEVERITY_META registry.
const SEVERITY_OPTIONS = [
	{ value: '', label: __( 'All severities' ) },
	...SEVERITY_ORDER.map( ( value ) => ( {
		value,
		label: SEVERITY_META[ value ].label,
	} ) ),
];

export const ScanResults = ( {
	resultsRef,
	currentRun,
	noRun,
	runUnavailable,
	onIssueDeleted,
	scanActive,
} ) => {
	const {
		active,
		setActive,
		issues,
		listState,
		showCount,
		newCount,
		showIgnoredCount,
		ignoredCount,
		showDeletedCount,
		deletedCount,
		page,
		setPage,
		perPage,
		setPerPage,
		severity,
		setSeverity,
		area,
		setArea,
		componentView,
		total,
		pendingDelete,
		setPendingDelete,
		pendingRepair,
		setPendingRepair,
		handleIgnore,
		handleUnignore,
		handleAction,
		handleDeleteSuccess,
		handleRepairSuccess,
		openFullLog,
	} = useScanResults( {
		currentRun,
		noRun,
		runUnavailable,
		onIssueDeleted,
		scanActive,
	} );

	const countedLabel = sprintf(
		/* translators: %d: number of results */
		__( 'Results Found (%d)' ),
		newCount
	);
	const plainLabel = __( 'Results Found' );
	const ignoredCountedLabel = sprintf(
		/* translators: %d: number of ignored results */
		__( 'Ignored Results (%d)' ),
		ignoredCount
	);
	const ignoredPlainLabel = __( 'Ignored Results' );
	const deletedCountedLabel = sprintf(
		/* translators: %d: number of deleted files that can be restored */
		__( 'Deleted Files (%d)' ),
		deletedCount
	);
	const deletedPlainLabel = __( 'Deleted Files' );
	const tabs = [
		{ key: 'results', label: showCount ? countedLabel : plainLabel },
		{
			key: 'ignored',
			label: showIgnoredCount ? ignoredCountedLabel : ignoredPlainLabel,
		},
		{
			key: 'deleted',
			label: showDeletedCount ? deletedCountedLabel : deletedPlainLabel,
		},
	];

	const stateText = {
		[ LIST_STATE.SCANNING ]: __( 'Scan in progress' ),
		[ LIST_STATE.NO_RUN ]: __( 'No scan has run yet' ),
		[ LIST_STATE.LOADING ]: __( 'Loading…' ),
	};
	const emptyText = {
		results: __( 'No new security findings detected' ),
		ignored: __( 'No ignored issues' ),
	};
	const ready = listState === LIST_STATE.READY;
	const tabSwitcher = (
		<HeaderSwitcher
			tabs={ tabs }
			activeKey={ active }
			onSelect={ setActive }
			label={ __( 'Scan results view' ) }
		/>
	);

	const rangeStart = total === 0 ? 0 : ( page - 1 ) * perPage + 1;
	const rangeEnd = Math.min( page * perPage, total );

	return (
		<>
			{ /* Mounted with the pending issue rather than merely hidden by
			     `open`: nothing below the fold is rendered for a finding nobody
			     opened. The state each dialog owns per opening (the busy flag,
			     the error notice, the repair dialog's "backup downloaded" gate)
			     is bounded by the dialogs themselves, which reset it when the
			     issue changes — so this stays a rendering choice, not the thing
			     TM-2572 hangs on. */ }
			{ pendingDelete && (
				<DeleteFileDialog
					issue={ pendingDelete }
					onSuccess={ handleDeleteSuccess }
					onClose={ () => setPendingDelete( null ) }
				/>
			) }
			{ pendingRepair && (
				<RepairFileDialog
					issue={ pendingRepair }
					onSuccess={ handleRepairSuccess }
					onClose={ () => setPendingRepair( null ) }
				/>
			) }

			<div className={ styles.srCard } ref={ resultsRef }>
				<div className={ styles.srHeader }>
					<div className={ styles.srTitleBlock }>
						<h2 className={ styles.srTitle }>
							{ __( 'Scan results' ) }
						</h2>
						<p className={ styles.srSubtitle }>
							{ __( 'Recent security findings' ) }
						</p>
					</div>
					<div className={ styles.srHeaderActions }>
						<HeaderSelect
							className={ styles.srSeverity }
							compact
							options={ SEVERITY_OPTIONS }
							value={ severity }
							onChange={ setSeverity }
						/>
						<Button variant="subtle" onClick={ openFullLog }>
							{ __( 'View full log' ) }
						</Button>
					</div>
				</div>

				{ active === 'results' ? (
					<ScanAreas
						currentRun={ currentRun }
						noRun={ noRun }
						area={ area }
						onSelect={ setArea }
						scanActive={ scanActive }
						showComponents={ componentView && ready }
						onAction={ handleAction }
						onIgnore={ handleIgnore }
					>
						{ tabSwitcher }
					</ScanAreas>
				) : (
					tabSwitcher
				) }
				{ active === 'deleted' && <DeletedFiles /> }
				{ componentView && ! ready && stateText[ listState ] && (
					<div className={ styles.srEmpty }>
						{ stateText[ listState ] }
					</div>
				) }

				{ ! componentView && active !== 'deleted' && (
					<div className={ styles.srTable }>
						<div className={ styles.srHeadRow }>
							<span className={ styles.srHeadSeverity }>
								{ __( 'Severity' ) }
							</span>
							<span className={ styles.srHeadFinding }>
								{ __( 'Finding' ) }
							</span>
							<span className={ styles.srHeadActions }>
								{ __( 'Actions' ) }
							</span>
						</div>

						{ listState === LIST_STATE.UNAVAILABLE && (
							<div className={ styles.srEmpty }>
								<DataUnavailable />
							</div>
						) }
						{ stateText[ listState ] && (
							<div className={ styles.srEmpty }>
								{ stateText[ listState ] }
							</div>
						) }
						{ ready && issues.length === 0 && (
							<div className={ styles.srEmpty }>
								{ emptyText[ active ] }
							</div>
						) }
						{ ready &&
							issues.map( ( issue ) => (
								<ScanIssueRow
									key={ issue.id }
									issue={ issue }
									onIgnore={
										active === 'results'
											? handleIgnore
											: null
									}
									onUnignore={
										active === 'ignored'
											? handleUnignore
											: null
									}
									onAction={ handleAction }
								/>
							) ) }
					</div>
				) }

				{ ! componentView &&
					active !== 'deleted' &&
					ready &&
					total > PER_PAGE_OPTIONS[ 0 ].value && (
						<TablePagination
							className={ styles.srPager }
							rangeStart={ rangeStart }
							rangeEnd={ rangeEnd }
							total={ total }
							canGoPrev={ page > 1 }
							canGoNext={ page * perPage < total }
							onPrev={ () => setPage( Math.max( 1, page - 1 ) ) }
							onNext={ () => setPage( page + 1 ) }
							perPageOptions={ PER_PAGE_OPTIONS }
							perPage={ perPage }
							onPerPageChange={ setPerPage }
						/>
					) }
			</div>
		</>
	);
};
