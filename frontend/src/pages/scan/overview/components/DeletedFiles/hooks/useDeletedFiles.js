import { useEffect, useState } from '@wordpress/element';
import { _n, sprintf, formatRelativeTime, formatDate } from 'lib/i18n';
import { formatBytes } from 'lib/format';
import { useScanDeletedFiles } from '../../../../hooks/useScanApi';
import { daysLeft, pageRange } from '../deletedFilesModel';

const DEFAULT_PER_PAGE = 10;

export const DELETED_STATE = {
	LOADING: 'loading',
	UNAVAILABLE: 'unavailable',
	EMPTY: 'empty',
	READY: 'ready',
};

/**
 * Business hook for the Deleted Files tab: the copies the scanner kept of the files it
 * deleted, shaped for display, and the file whose restore is being confirmed.
 */
export const useDeletedFiles = () => {
	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPage ] = useState( DEFAULT_PER_PAGE );
	const query = useScanDeletedFiles( { page, perPage } );
	const [ pending, setPending ] = useState( null );

	const files = query.data?.files ?? [];
	const total = query.data?.total ?? 0;
	const rows = files.map( ( file ) => {
		const days = daysLeft( file.expires_at );
		return {
			file,
			path: file.file,
			// One line under the path, like a finding's meta line.
			details: [
				formatBytes( file.size ),
				formatRelativeTime( file.deleted_at ),
				sprintf(
					/* translators: 1: number of days left, 2: the date the copy expires */
					_n(
						'%1$d day left (until %2$s)',
						'%1$d days left (until %2$s)',
						days
					),
					days,
					formatDate( file.expires_at )
				),
			].join( ' · ' ),
		};
	} );

	let state = DELETED_STATE.READY;
	if ( query.isLoading ) {
		state = DELETED_STATE.LOADING;
	} else if ( query.isError && ! query.data ) {
		state = DELETED_STATE.UNAVAILABLE;
	} else if ( rows.length === 0 ) {
		state = DELETED_STATE.EMPTY;
	}

	// A new page size starts over.
	useEffect( () => {
		setPage( 1 );
	}, [ perPage ] );

	// The page emptied (its last copy restored or expired) while earlier ones remain: step
	// back instead of showing "No deleted files" over a list that still has rows.
	const settled = ! query.isLoading && ! query.isPlaceholderData;
	useEffect( () => {
		if ( settled && ! query.isError && files.length === 0 && page > 1 ) {
			setPage( ( p ) => p - 1 );
		}
	}, [ settled, query.isError, files.length, page ] );

	return {
		state,
		rows,
		total,
		page,
		perPage,
		setPage,
		setPerPage,
		range: pageRange( page, perPage, total, rows.length ),
		pending,
		setPending,
		handleRestored: () => setPending( null ),
	};
};
