import { useState } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { useToast } from 'components/Toast';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { usePagedRows } from '../../../../hooks/usePagedRows';
import { closedConfirm, logEvents, pause } from '../../../actions';
import { formatSize } from '../../../databaseView';
import {
	useDatabaseBackupLogQuery,
	useDatabaseBackupsQuery,
	useDeleteDatabaseBackupsMutation,
	useDownloadDatabaseBackupMutation,
	useRescanDatabaseBackupsMutation,
	useRestoreDatabaseBackupMutation,
} from '../../../hooks/useDatabaseApi';
import { useDatabaseOperation } from '../../../hooks/useDatabaseOperation';
import { backupTrigger } from '../trigger';

// The header's Download hands the browser the selected files one after another.
const DOWNLOAD_GAP_MS = 1000;

const stamp = ( value ) => formatDateTimeStamp( value, { seconds: false } );

/**
 * Business hook for the Available backups card: the copies on this server,
 * newest first and paged in the browser (10, 25 or 50 a page), with a
 * selection that the header's Delete and Download act on. Each row's menu
 * restores, downloads, opens the log of or deletes that backup. Restore and
 * Delete ask first (`OperationConfirm`); Download hands the browser the file —
 * several of them one after another. One database operation runs at a time,
 * so while one does, no row offers Restore; and a row whose download is
 * running offers no second Download until it ends.
 */
export const useStoredBackups = () => {
	const toast = useToast();
	const query = useDatabaseBackupsQuery();
	const { busy } = useDatabaseOperation();
	const remove = useDeleteDatabaseBackupsMutation();
	const restore = useRestoreDatabaseBackupMutation();
	const rescan = useRescanDatabaseBackupsMutation();
	const download = useDownloadDatabaseBackupMutation();

	const [ selected, setSelected ] = useState( [] );
	// `{ kind: 'restore'|'delete', backups }` while a confirmation is open.
	const [ asking, setAsking ] = useState( null );
	const [ logFor, setLogFor ] = useState( null );
	const log = useDatabaseBackupLogQuery( logFor?.id );

	const all = query.data?.backups ?? [];
	const { pageRows: items, pagination } = usePagedRows( all, {
		perPageOptions: PER_PAGE_OPTIONS,
	} );
	// The backup whose file the browser is being handed, if any.
	const downloadingId = download.isPending ? download.variables : null;

	// A selection never outlives the backups it names.
	const chosen = all.filter( ( backup ) => selected.includes( backup.id ) );
	const allSelected =
		items.length > 0 &&
		items.every( ( backup ) => selected.includes( backup.id ) );

	const close = () => setAsking( null );

	const downloadAll = async ( ids ) => {
		for ( const [ index, id ] of ids.entries() ) {
			if ( index > 0 ) {
				// eslint-disable-next-line no-await-in-loop
				await pause( DOWNLOAD_GAP_MS );
			}
			try {
				// eslint-disable-next-line no-await-in-loop
				await download.mutateAsync( id );
			} catch {
				// The shared mutation toast reported it; the rest still go.
			}
		}
	};

	const confirmDelete = ( backups ) => {
		const count = backups.length;
		const bytes = backups.reduce(
			( sum, backup ) => sum + backup.bytes,
			0
		);
		const one = backups[ 0 ];

		return {
			open: true,
			title: [
				__( 'Delete backup?' ),
				sprintf(
					/* translators: %d: number of backups */
					_n( 'Delete %d backup?', 'Delete %d backups?', count ),
					count
				),
			][ count > 1 ? 1 : 0 ],
			body: [
				[
					sprintf(
						/* translators: 1: backup date and time, 2: backup size */
						__(
							'The backup from %1$s (%2$s) is removed from this server'
						),
						stamp( one.created_at ),
						formatSize( one.bytes )
					),
					sprintf(
						/* translators: 1: number of backups, 2: their total size */
						_n(
							'%1$d backup (%2$s in total) is removed from this server',
							'%1$d backups (%2$s in total) are removed from this server',
							count
						),
						count,
						formatSize( bytes )
					),
				][ count > 1 ? 1 : 0 ],
			],
			confirmLabel: __( 'Delete' ),
			destructive: true,
			busy: remove.isPending,
			onConfirm: () =>
				remove.mutate(
					backups.map( ( backup ) => backup.id ),
					{
						onSuccess: ( data ) => {
							toast.success(
								sprintf(
									/* translators: %d: number of backups deleted */
									_n(
										'%d backup deleted',
										'%d backups deleted',
										data.deleted
									),
									data.deleted
								)
							);
							setSelected( [] );
						},
						onSettled: close,
					}
				),
			onCancel: close,
		};
	};

	const confirmRestore = ( backup ) => ( {
		open: true,
		title: __( 'Restore this backup?' ),
		body: [
			sprintf(
				/* translators: 1: number of tables, 2: backup date and time */
				_n(
					'The %1$d table in this backup (%2$s) will replace the same table in your current database. Tables that aren’t in the backup stay as they are.',
					'The %1$d tables in this backup (%2$s) will replace the same tables in your current database. Tables that aren’t in the backup stay as they are.',
					backup.tables
				),
				backup.tables,
				stamp( backup.created_at )
			),
			__(
				'Durabl first saves a safety backup of these tables, so you can undo the restore'
			),
			__( 'You may need to sign in again afterwards' ),
		],
		confirmLabel: __( 'Restore' ),
		busy: restore.isPending,
		onConfirm: () => restore.mutate( backup.id, { onSettled: close } ),
		onCancel: close,
	} );

	let confirm = closedConfirm( close );
	if ( 'delete' === asking?.kind ) {
		confirm = confirmDelete( asking.backups );
	} else if ( 'restore' === asking?.kind ) {
		confirm = confirmRestore( asking.backups[ 0 ] );
	}

	const byId = ( id ) => all.find( ( backup ) => backup.id === id );
	const toggle = ( id ) =>
		setSelected( ( list ) =>
			list.includes( id )
				? list.filter( ( other ) => other !== id )
				: [ ...list, id ]
		);

	// The menu entries a row offers, in the order the menu lists them. The
	// menu has no inert item, so an unavailable entry is left out.
	const actionsFor = ( backup ) =>
		[
			! busy && 'restore',
			backup.id !== downloadingId && 'download',
			'log',
			'delete',
		].filter( Boolean );

	return {
		rows: items.map( ( backup ) => ( {
			...backup,
			actions: actionsFor( backup ),
		} ) ),
		downloadingId,
		askRestore: ( id ) =>
			setAsking( { kind: 'restore', backups: [ byId( id ) ] } ),
		handleDownload: ( id ) => download.mutate( id ),
		openLog: ( id ) => setLogFor( byId( id ) ),
		askDelete: ( id ) =>
			setAsking( { kind: 'delete', backups: [ byId( id ) ] } ),
		total: all.length,
		isLoading: query.isLoading,
		unavailable: query.isError,
		rescanning: rescan.isPending,
		handleRescan: () =>
			rescan.mutate( undefined, {
				onSuccess: ( data ) =>
					toast.success(
						sprintf(
							/* translators: %d: number of backups found in the folder */
							_n(
								'%d backup found',
								'%d backups found',
								data.backups.length
							),
							data.backups.length
						)
					),
			} ),

		selection: {
			isSelected: ( backup ) => selected.includes( backup.id ),
			onToggle: ( backup ) => toggle( backup.id ),
			allSelected,
			onToggleAll: () =>
				setSelected( ( list ) => {
					const ids = items.map( ( backup ) => backup.id );
					return allSelected
						? list.filter( ( id ) => ! ids.includes( id ) )
						: [ ...new Set( [ ...list, ...ids ] ) ];
				} ),
			rowLabel: __( 'Select backup' ),
			allLabel: __( 'Select all backups on this page' ),
		},
		hasSelection: chosen.length > 0,
		askDeleteSelected: () =>
			setAsking( { kind: 'delete', backups: chosen } ),
		handleDownloadSelected: () =>
			downloadAll( chosen.map( ( backup ) => backup.id ) ),
		confirm,

		pagination,

		log: {
			open: Boolean( logFor ),
			title: __( 'Backup log' ),
			subtitle: logFor
				? `${ stamp( logFor.created_at ) } · ${
						backupTrigger( logFor ).label
				  }`
				: '',
			events: logEvents( log.data?.events, stamp ),
			isLoading: log.isLoading,
			isError: log.isError,
			onClose: () => setLogFor( null ),
		},
	};
};
