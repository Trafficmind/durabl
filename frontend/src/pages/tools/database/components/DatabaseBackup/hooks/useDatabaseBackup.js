import { useRef, useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { useToast } from 'components/Toast';
import { useBackupOptions } from '../../../backupOptions';
import { formatSize } from '../../../databaseView';
import {
	isEmptySelection,
	isOptionChosen,
	selectValue,
	selectionFromChange,
	tableFieldOptions,
} from '../../../selection';
import {
	useCreateDatabaseBackupMutation,
	useDatabaseBackupsQuery,
	useDatabaseStorageQuery,
	useUploadDatabaseBackupChunkMutation,
} from '../../../hooks/useDatabaseApi';
import { useDatabaseOperation } from '../../../hooks/useDatabaseOperation';

// Until the backups read answers with the server's own size; fits a 1 MB request limit.
const UPLOAD_CHUNK_FALLBACK = 512 * 1024;

// A value the read has not answered yet.
const DASH = '—';

/**
 * The card's three figures, as it prints them: when the last backup was
 * taken, when the next one is due and how large the database is.
 *
 * @param {Object} [view] the backups read
 * @return {Array} `{ key, label, value }` per figure
 */
const backupStats = ( view ) => [
	{
		key: 'last',
		label: __( 'Last backup' ),
		value: view?.last_backup_at
			? formatDateTimeStamp( view.last_backup_at, { seconds: false } )
			: DASH,
	},
	{
		key: 'next',
		label: __( 'Next scheduled' ),
		value: view?.next_scheduled_at
			? formatDateTimeStamp( view.next_scheduled_at, {
					seconds: false,
			  } )
			: DASH,
	},
	{
		key: 'size',
		label: __( 'Database size' ),
		value:
			undefined === view?.database_size
				? DASH
				: formatSize( view.database_size ),
	},
];

/**
 * Business hook for the Database backup card: when the last copy was taken,
 * when the next one is due, the options of a manual copy (which tables,
 * compression, log and cache tables), Upload backup and Back up now.
 *
 * The options are the tab's shared draft (`BackupOptionsContext`): the
 * Schedule card saves them with the schedule. "Skip log and cache tables"
 * takes those tables out of "Tables to include" and its counts; unticked, they
 * come back ticked. Upload sends the file in chunks and shows how far it got;
 * the server checks it once the last chunk lands.
 */
export const useDatabaseBackup = () => {
	const toast = useToast();
	const storage = useDatabaseStorageQuery();
	const backups = useDatabaseBackupsQuery();
	const create = useCreateDatabaseBackupMutation();
	const upload = useUploadDatabaseBackupChunkMutation();
	const { busy, runs } = useDatabaseOperation();
	const { tables, setTables, compress, setCompress, skipLogs, setSkipLogs } =
		useBackupOptions();

	const fileInputRef = useRef( null );
	const [ uploaded, setUploaded ] = useState( null );

	const allTables = storage.data?.storage.tables ?? [];
	const sources = storage.data?.storage.sources ?? [];
	const logNames = allTables
		.filter( ( table ) => table.log )
		.map( ( table ) => table.name );
	const offered = allTables.filter( ( table ) => ! skipLogs || ! table.log );
	const { allOption, sourceOptions, tableOptions, options } =
		tableFieldOptions(
			offered,
			sources,
			sprintf(
				/* translators: %d: number of database tables. */
				__( 'All tables (%d)' ),
				offered.length
			)
		);

	const toggleSkipLogs = () => {
		const next = ! skipLogs;
		setSkipLogs( next );
		if ( 'all' === tables ) {
			return;
		}
		setTables(
			next
				? tables.filter( ( name ) => ! logNames.includes( name ) )
				: [ ...new Set( [ ...tables, ...logNames ] ) ]
		);
	};

	const handleFileChange = async ( event ) => {
		const file = event.target.files?.[ 0 ];
		// Cleared so choosing the same file again still fires a change.
		event.target.value = '';
		if ( ! file ) {
			return;
		}

		const uploadId = Math.random().toString( 16 ).slice( 2 );
		const chunkBytes =
			backups.data?.upload_chunk_bytes || UPLOAD_CHUNK_FALLBACK;
		setUploaded( 0 );
		try {
			for ( let offset = 0; ; offset += chunkBytes ) {
				const chunk = file.slice( offset, offset + chunkBytes );
				const last = offset + chunkBytes >= file.size;
				// eslint-disable-next-line no-await-in-loop
				await upload.mutateAsync( {
					uploadId,
					name: file.name,
					size: file.size,
					offset,
					chunk,
					last,
				} );
				setUploaded(
					file.size
						? Math.round(
								( ( offset + chunk.size ) / file.size ) * 100
						  )
						: 100
				);
				if ( last ) {
					break;
				}
			}
			toast.success( __( 'Backup uploaded' ) );
		} catch {
			// The shared mutation toast reported the refusal.
		} finally {
			setUploaded( null );
		}
	};

	const view = backups.data;
	const uploading = null !== uploaded;

	return {
		stats: backupStats( view ),
		tableOptions: options,
		tablesValue: selectValue(
			tables,
			allOption,
			tableOptions,
			sourceOptions
		),
		onTablesChange: ( values, meta ) =>
			setTables( selectionFromChange( tables, meta ) ),
		isTableChosen: ( option ) => isOptionChosen( option, tables ),
		tablesLoading: storage.isLoading,
		compress,
		toggleCompress: () => setCompress( ( current ) => ! current ),
		skipLogs,
		toggleSkipLogs,
		backingUp: runs( 'backup' ) || create.isPending,
		backUpDisabled: busy || uploading || isEmptySelection( tables ),
		handleBackUp: () =>
			create.mutate( { tables, compress, skip_logs: skipLogs } ),
		uploading,
		uploadDisabled: busy || uploading,
		// Both labels translated up front and one picked (frontend/CLAUDE.md → i18n).
		uploadLabel: [
			__( 'Upload backup' ),
			sprintf(
				/* translators: %d: share of the file uploaded so far */
				__( 'Uploading… %d%%' ),
				uploaded ?? 0
			),
		][ uploading ? 1 : 0 ],
		fileInputRef,
		openFilePicker: () => fileInputRef.current?.click(),
		handleFileChange,
	};
};
