import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { useToast } from 'components/Toast';
import {
	useDatabaseBackupsQuery,
	useDatabaseRefetch,
	useDatabaseStorageQuery,
} from '../../hooks/useDatabaseApi';
import { withoutUnmeasuredTables } from '../../selection';

// What a finished operation says. A preview says nothing: its card appears.
const DONE_TEXT = {
	backup: __( 'Backup created' ),
	restore: __( 'Database restored' ),
	apply: __( 'Replacement applied' ),
	undo: __( 'Replacement undone' ),
};

// What a failed operation is titled: backup and restore by name, the find and
// replace steps (preview, apply, undo) by the neutral sentence.
const BACKUP_FAILED = __(
	'The requested database backup or restore operation failed'
);
const FAILED_TEXT = {
	backup: BACKUP_FAILED,
	restore: BACKUP_FAILED,
};
const OPERATION_FAILED = __( 'The database operation failed' );

/**
 * The Database tab as a whole: reports each database operation as it finishes
 * (the operations run in the background, so no mutation is there to report
 * them) and re-reads every card it changed, and holds the backup options the
 * Database backup and Schedule cards share.
 *
 * @return {{backupOptions: Object}} the value for `BackupOptionsContext`
 */
export const useToolsDatabase = () => {
	const toast = useToast();
	const refetch = useDatabaseRefetch();
	const backups = useDatabaseBackupsQuery().data;
	const lastOperation = backups?.last_operation;

	// The operation finished before the page was opened is the baseline, not
	// news; `undefined` until the first answer lands.
	const seen = useRef( undefined );
	useEffect( () => {
		if ( undefined === lastOperation ) {
			return;
		}

		const id = lastOperation?.id ?? null;
		if ( undefined === seen.current ) {
			seen.current = id;
			return;
		}
		if ( id === seen.current ) {
			return;
		}

		seen.current = id;
		refetch();

		if ( 'failed' === lastOperation.status ) {
			// The operation record carries the backend's own sentence, written
			// for this screen like an `ApiError` message.
			toast.error(
				FAILED_TEXT[ lastOperation.type ] ?? OPERATION_FAILED,
				{
					description: lastOperation.message || undefined,
				}
			);
		} else if ( DONE_TEXT[ lastOperation.type ] ) {
			toast.success( DONE_TEXT[ lastOperation.type ] );
		}
	}, [ lastOperation, refetch, toast ] );

	const [ tables, setTables ] = useState( 'all' );
	const [ compress, setCompress ] = useState( true );
	const [ skipLogs, setSkipLogs ] = useState( false );

	// The draft starts from the options the schedule was saved with, once: the
	// Schedule card's Save sends them back, so starting from the defaults would
	// reset them on an edit of Keep or Time alone. The read always carries
	// them, as the defaults while nothing is saved.
	const seeded = useRef( false );
	const savedOptions = backups?.schedule;
	useEffect( () => {
		if ( seeded.current || ! savedOptions ) {
			return;
		}
		seeded.current = true;
		setTables( savedOptions.tables ?? 'all' );
		setCompress( savedOptions.compress ?? true );
		setSkipLogs( savedOptions.skip_logs ?? false );
	}, [ savedOptions ] );

	// A chosen table the database no longer has leaves the draft: the field
	// could not show it and a backup would be asked for it.
	const storage = useDatabaseStorageQuery().data?.storage;
	useEffect( () => {
		setTables( ( current ) => withoutUnmeasuredTables( current, storage ) );
	}, [ storage, tables ] );

	const backupOptions = useMemo(
		() => ( {
			tables,
			setTables,
			compress,
			setCompress,
			skipLogs,
			setSkipLogs,
		} ),
		[ tables, compress, skipLogs ]
	);

	return { backupOptions };
};
