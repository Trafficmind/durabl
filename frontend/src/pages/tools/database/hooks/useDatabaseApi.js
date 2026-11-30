import {
	keepPreviousData,
	useMutation,
	useQuery,
	useQueryClient,
} from '@tanstack/react-query';
import {
	applyReplace,
	createDatabaseBackup,
	deleteDatabaseBackups,
	downloadDatabaseBackup,
	downloadReplacePreviewCsv,
	getDatabaseBackupLog,
	getDatabaseBackups,
	getDatabaseStorage,
	getReplaceColumns,
	getReplaceHistory,
	getReplaceJob,
	getReplaceLog,
	getReplacePreviewMatches,
	recalculateDiskUsage,
	refreshDatabaseStorage,
	rescanDatabaseBackups,
	restoreDatabaseBackup,
	restoreReplaceBackup,
	startReplacePreview,
	undoReplace,
	updateBackupSchedule,
	uploadDatabaseBackupChunk,
} from '@api';
import { ErrorKind, errorKind } from 'lib/apiError';
import { queryKeys } from 'lib/queryKeys';

// Every background job and database operation is followed by polling the read
// that reports it, as often as this, until it is no longer running.
const POLL_MS = 1000;

const pollWhile = ( running ) => ( query ) =>
	query.state.data && running( query.state.data ) ? POLL_MS : false;

// Every write can change what several cards show (a restore adds a safety
// backup, a replacement adds a history entry), so each one re-reads the tab,
// and Site Information too, which shows the database size and the backups.
const useInvalidateDatabase = () => {
	const queryClient = useQueryClient();

	return () =>
		[ queryKeys.database(), queryKeys.siteInfo() ].forEach( ( queryKey ) =>
			queryClient.invalidateQueries( { queryKey } )
		);
};

const useDatabaseMutation = ( mutationFn, meta ) => {
	const invalidate = useInvalidateDatabase();

	return useMutation( { mutationFn, meta, onSuccess: invalidate } );
};

/**
 * Re-reads every Database query — what a finished database operation needs,
 * since its result lands in several of them at once.
 *
 * @return {Function} the invalidation
 */
export const useDatabaseRefetch = useInvalidateDatabase;

// ── Storage overview ─────────────────────────────────────────────────────────

export const useDatabaseStorageQuery = () =>
	useQuery( {
		queryKey: queryKeys.databaseStorage(),
		queryFn: () => getDatabaseStorage(),
		refetchInterval: pollWhile(
			( data ) =>
				'running' === data.disk.status ||
				'running' === data.storage.status
		),
	} );

// A 409 means a run is already going (another tab, the daily refresh): the card
// re-reads so it shows that run and polls it instead of staying idle.
const useStorageJobMutation = ( mutationFn ) => {
	const queryClient = useQueryClient();
	const invalidate = useInvalidateDatabase();

	return useMutation( {
		mutationFn,
		onSuccess: invalidate,
		onError: ( error ) => {
			if ( ErrorKind.PRECONDITION === errorKind( error ) ) {
				queryClient.invalidateQueries( {
					queryKey: queryKeys.databaseStorage(),
				} );
			}
		},
	} );
};

export const useRefreshDatabaseStorageMutation = () =>
	useStorageJobMutation( () => refreshDatabaseStorage() );

export const useRecalculateDiskUsageMutation = () =>
	useStorageJobMutation( () => recalculateDiskUsage() );

// ── Backups ──────────────────────────────────────────────────────────────────

export const useDatabaseBackupsQuery = () =>
	useQuery( {
		queryKey: queryKeys.databaseBackups(),
		queryFn: () => getDatabaseBackups(),
		refetchInterval: pollWhile( ( data ) => Boolean( data.operation ) ),
	} );

export const useCreateDatabaseBackupMutation = () =>
	useDatabaseMutation( ( options ) => createDatabaseBackup( options ) );

export const useDeleteDatabaseBackupsMutation = () =>
	useDatabaseMutation( ( ids ) => deleteDatabaseBackups( ids ) );

export const useRestoreDatabaseBackupMutation = () =>
	useDatabaseMutation( ( id ) => restoreDatabaseBackup( id ) );

export const useRescanDatabaseBackupsMutation = () =>
	useDatabaseMutation( () => rescanDatabaseBackups() );

export const useDatabaseBackupLogQuery = ( id ) =>
	useQuery( {
		queryKey: queryKeys.databaseBackupLog( id ),
		queryFn: () => getDatabaseBackupLog( id ),
		enabled: Boolean( id ),
	} );

export const useUpdateBackupScheduleMutation = ( meta ) =>
	useDatabaseMutation(
		( schedule ) => updateBackupSchedule( schedule ),
		meta
	);

// One chunk of an upload; only the last one changes the list.
export const useUploadDatabaseBackupChunkMutation = () => {
	const invalidate = useInvalidateDatabase();

	return useMutation( {
		mutationFn: ( chunk ) => uploadDatabaseBackupChunk( chunk ),
		onSuccess: ( data ) => data.backup && invalidate(),
	} );
};

export const useDownloadDatabaseBackupMutation = () =>
	useMutation( { mutationFn: ( id ) => downloadDatabaseBackup( id ) } );

// ── Find and replace ─────────────────────────────────────────────────────────

export const useReplaceColumnsQuery = ( tables ) =>
	useQuery( {
		queryKey: queryKeys.databaseReplaceColumns( tables ),
		queryFn: () => getReplaceColumns( tables ),
		placeholderData: keepPreviousData,
	} );

export const useReplaceJobQuery = () =>
	useQuery( {
		queryKey: queryKeys.databaseReplaceJob(),
		queryFn: () => getReplaceJob(),
		refetchInterval: pollWhile( ( data ) => Boolean( data.operation ) ),
	} );

// A refused preview is shown under the field it is about — Find, or Tables /
// Columns for a refused scope — not as a toast.
export const useStartReplacePreviewMutation = () =>
	useDatabaseMutation( ( params ) => startReplacePreview( params ), {
		skipErrorToast: ( error ) =>
			ErrorKind.VALIDATION === errorKind( error ),
	} );

export const useReplacePreviewMatchesQuery = ( page, enabled ) =>
	useQuery( {
		queryKey: queryKeys.databaseReplaceMatches( page ),
		queryFn: () => getReplacePreviewMatches( page ),
		enabled,
		placeholderData: keepPreviousData,
	} );

export const useDownloadReplacePreviewCsvMutation = () =>
	useMutation( { mutationFn: () => downloadReplacePreviewCsv() } );

export const useApplyReplaceMutation = () =>
	useDatabaseMutation( ( payload ) => applyReplace( payload ) );

export const useReplaceHistoryQuery = () =>
	useQuery( {
		queryKey: queryKeys.databaseReplaceHistory(),
		queryFn: () => getReplaceHistory(),
	} );

export const useUndoReplaceMutation = () =>
	useDatabaseMutation( ( id ) => undoReplace( id ) );

export const useRestoreReplaceBackupMutation = () =>
	useDatabaseMutation( ( id ) => restoreReplaceBackup( id ) );

export const useReplaceLogQuery = ( id ) =>
	useQuery( {
		queryKey: queryKeys.databaseReplaceLog( id ),
		queryFn: () => getReplaceLog( id ),
		enabled: Boolean( id ),
	} );
