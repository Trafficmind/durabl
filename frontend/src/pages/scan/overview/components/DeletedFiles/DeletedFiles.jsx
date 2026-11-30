import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { DataUnavailable } from 'components/DataUnavailable';
import { TablePagination, PER_PAGE_OPTIONS } from 'components/TablePagination';
import styles from '../../../scan.module.css';
import { RestoreFileDialog } from '../RestoreFileDialog';
import { useDeletedFiles, DELETED_STATE } from './hooks/useDeletedFiles';

/**
 * The Deleted Files tab of Scan results: every file the scanner deleted whose copy can
 * still be restored. A row leaves the list when it is restored or its copy expires.
 */
export const DeletedFiles = () => {
	const {
		state,
		rows,
		total,
		page,
		perPage,
		setPage,
		setPerPage,
		range,
		pending,
		setPending,
		handleRestored,
	} = useDeletedFiles();

	const stateText = {
		[ DELETED_STATE.LOADING ]: __( 'Loading…' ),
		[ DELETED_STATE.EMPTY ]: __( 'No deleted files' ),
	};

	return (
		<>
			{ pending && (
				<RestoreFileDialog
					file={ pending }
					onSuccess={ handleRestored }
					onClose={ () => setPending( null ) }
				/>
			) }

			<div className={ styles.srTable }>
				<div
					className={ `${ styles.srHeadRow } ${ styles.dfHeadRow }` }
				>
					<span className={ styles.srHeadFinding }>
						{ __( 'File' ) }
					</span>
					<span className={ styles.srHeadActions }>
						{ __( 'Actions' ) }
					</span>
				</div>

				{ state === DELETED_STATE.UNAVAILABLE && (
					<div className={ styles.srEmpty }>
						<DataUnavailable />
					</div>
				) }
				{ stateText[ state ] && (
					<div className={ styles.srEmpty }>
						{ stateText[ state ] }
					</div>
				) }
				{ state === DELETED_STATE.READY &&
					rows.map( ( row ) => (
						<div
							key={ row.file.id }
							className={ `${ styles.srRowMain } ${ styles.dfRow }` }
						>
							<div className={ styles.dfFinding }>
								<span
									className={ styles.srFindingTitle }
									title={ row.path }
								>
									{ row.path }
								</span>
								<span className={ styles.srFindingSub }>
									{ row.details }
								</span>
							</div>
							<Button
								variant="subtle"
								onClick={ () => setPending( row.file ) }
							>
								{ __( 'Restore' ) }
							</Button>
						</div>
					) ) }

				{ state === DELETED_STATE.READY &&
					total > PER_PAGE_OPTIONS[ 0 ].value && (
						<TablePagination
							className={ styles.srPager }
							rangeStart={ range.rangeStart }
							rangeEnd={ range.rangeEnd }
							total={ total }
							canGoPrev={ range.canGoPrev }
							canGoNext={ range.canGoNext }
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
