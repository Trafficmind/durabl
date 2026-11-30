import { useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { usePagedRows } from '../../../../hooks/usePagedRows';
import { closedConfirm, logEvents } from '../../../actions';
import {
	useReplaceHistoryQuery,
	useReplaceLogQuery,
	useRestoreReplaceBackupMutation,
	useUndoReplaceMutation,
} from '../../../hooks/useDatabaseApi';
import { useDatabaseOperation } from '../../../hooks/useDatabaseOperation';

const stamp = ( value ) => formatDateTimeStamp( value, { seconds: false } );

/**
 * Business hook for the Change history card: the replacements run so far,
 * newest first, 10 a page unless the size picker says otherwise. Each row's
 * menu offers Undo while a replacement is applied (or failed part-way) and
 * Restore backup only while the safety backup taken before it still exists —
 * both ask first, and neither is offered while another database operation
 * runs. View log opens the replacement's log at any time.
 */
export const useChangeHistory = () => {
	const query = useReplaceHistoryQuery();
	const { busy } = useDatabaseOperation();
	const undo = useUndoReplaceMutation();
	const restore = useRestoreReplaceBackupMutation();

	// `{ kind: 'undo'|'restore', entry }` while a confirmation is open.
	const [ asking, setAsking ] = useState( null );
	const [ logFor, setLogFor ] = useState( null );
	const log = useReplaceLogQuery( logFor?.id );

	const all = query.data?.entries ?? [];
	const { pageRows, pagination } = usePagedRows( all, {
		perPageOptions: PER_PAGE_OPTIONS,
	} );

	// The menu entries a row offers, in the order the menu lists them. Undo
	// and Restore backup start an operation, so they wait while one runs.
	const actionsFor = ( entry ) => {
		const canUndo = 'applied' === entry.status || 'failed' === entry.status;
		// Undone already: a restore could only take later changes away.
		const canRestore =
			Boolean( entry.backup_available ) && 'undone' !== entry.status;
		return [
			canUndo && ! busy && 'undo',
			canRestore && ! busy && 'restore',
			'log',
		].filter( Boolean );
	};

	const items = pageRows.map( ( entry ) => ( {
		...entry,
		date: stamp( entry.created_at ),
		actions: actionsFor( entry ),
	} ) );

	const byId = ( id ) => all.find( ( entry ) => entry.id === id );
	const close = () => setAsking( null );

	let confirm = closedConfirm( close );
	if ( 'undo' === asking?.kind ) {
		confirm = {
			open: true,
			title: __( 'Undo this replacement?' ),
			body: [
				__(
					'Only the rows the replacement changed are reverted. Other changes made since then stay.'
				),
			],
			confirmLabel: __( 'Undo' ),
			busy: undo.isPending,
			onConfirm: () =>
				undo.mutate( asking.entry.id, { onSettled: close } ),
			onCancel: close,
		};
	} else if ( 'restore' === asking?.kind ) {
		confirm = {
			open: true,
			title: __( 'Restore the backup?' ),
			body: [
				__(
					'The affected tables return to their state before the replacement. Later changes to those tables are lost.'
				),
				__(
					'Durabl first saves a safety backup of these tables, so you can undo the restore'
				),
			],
			confirmLabel: __( 'Restore backup' ),
			confirmVariant: 'danger',
			busy: restore.isPending,
			onConfirm: () =>
				restore.mutate( asking.entry.id, { onSettled: close } ),
			onCancel: close,
		};
	}

	return {
		items,
		isLoading: query.isLoading,
		unavailable: query.isError,
		askUndo: ( id ) => setAsking( { kind: 'undo', entry: byId( id ) } ),
		askRestore: ( id ) =>
			setAsking( { kind: 'restore', entry: byId( id ) } ),
		confirm,
		pagination,
		log: {
			open: Boolean( logFor ),
			title: __( 'Replacement log' ),
			subtitle: logFor
				? `${ stamp( logFor.created_at ) } · ${ logFor.find } → ${
						logFor.replace
				  }`
				: '',
			events: logEvents( log.data?.events, stamp ),
			isLoading: log.isLoading,
			isError: log.isError,
			onClose: () => setLogFor( null ),
		},
		openLog: ( id ) => setLogFor( byId( id ) ),
	};
};
