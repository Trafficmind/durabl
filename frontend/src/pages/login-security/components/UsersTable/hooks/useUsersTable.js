import { useEffect, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { useToast } from 'components/Toast';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';

import { useLoginSecurityUsersQuery } from '../../../hooks/useLoginSecurityUsersApi';
import { pageRange } from '../usersView';

// The smallest of the shared page sizes (Figma "10 items").
const FIRST_PAGE_SIZE = PER_PAGE_OPTIONS[ 0 ].value;

/**
 * What both users tables share: the page and its size, the shared pager's state
 * with its page-size select, and the user an action waits on confirmation for.
 * Each tab adds its own columns and actions.
 *
 * @return {Object} the table's state
 */
export const useUsersTable = () => {
	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPage ] = useState( FIRST_PAGE_SIZE );
	const [ pending, setPending ] = useState( null );
	const toast = useToast();
	const { data, isPending, isFetching, isError } = useLoginSecurityUsersQuery(
		{ page, perPage }
	);
	const total = data?.total ?? 0;
	const pages = pageRange( page, perPage, total ).pages;
	// The list can shrink under the page on screen (an action, another admin):
	// the pager never reads past the last page, and the page is moved back to
	// it once an answer says where that is.
	const current = Math.min( page, pages );
	const { rangeStart, rangeEnd } = pageRange( current, perPage, total );

	useEffect( () => {
		if ( data && page > pages ) {
			setPage( pages );
		}
	}, [ data, page, pages ] );

	return {
		rows: data?.items ?? [],
		total,
		isLoading: isPending || ( isFetching && ! data ),
		unavailable: isError,
		pagination: {
			rangeStart,
			rangeEnd,
			total,
			canGoPrev: current > 1,
			canGoNext: current < pages,
			onPrev: () => setPage( Math.max( 1, current - 1 ) ),
			onNext: () => setPage( Math.min( pages, current + 1 ) ),
			perPageOptions: PER_PAGE_OPTIONS,
			perPage,
			// Another size starts over at the first page.
			onPerPageChange: ( value ) => {
				setPerPage( Number( value ) );
				setPage( 1 );
			},
			// Only once there is more than the smallest page to page through.
			show: total > FIRST_PAGE_SIZE,
		},
		// `{ action, user }` waiting for its confirm dialog, or null.
		pending,
		ask: ( action, user ) => setPending( { action, user } ),
		cancel: () => setPending( null ),
		// An action's `onSuccess`: the change is made, but when the account holder
		// could not be emailed the administrator is the one left to tell them.
		warnIfNotNotified: ( answer ) => {
			if ( false === answer?.notified ) {
				toast.warning(
					__(
						'The account holder could not be emailed. Let them know about the change yourself.'
					)
				);
			}
		},
	};
};
