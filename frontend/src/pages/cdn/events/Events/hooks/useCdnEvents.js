import { useEffect, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import {
	isTrafficmindUnavailable,
	trafficmindConnectionMessage,
} from 'lib/trafficmindConnection';
import { actionTypeLabel, isCustomHostAction } from '../../constants';
import { useCdnEventsQuery } from '../../hooks/useCdnEventsApi';

// Looked up, never chosen between two `__()` calls with a ternary.
const EMPTY_TEXT = {
	failed: __( 'Could not load events' ),
	loading: __( 'Loading…' ),
	filtered: __( 'No events match the current filter' ),
	// Every read is bounded by the tab's period, so an empty list says nothing
	// about events before it.
	period: __( 'No events in the selected period' ),
};

const formatEventTime = ( value ) => formatDateTimeStamp( value );

export const useCdnEvents = ( period ) => {
	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPage ] = useState( 10 );
	const [ actionType, setActionType ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ fileName, setFileName ] = useState( '' );
	const [ shownPeriod, setShownPeriod ] = useState( period );

	// A new window starts on page 1. Adjusted during render rather than in an
	// effect, so no request goes out for the old page under the new period.
	if ( shownPeriod !== period ) {
		setShownPeriod( period );
		setPage( 1 );
	}

	useEffect( () => {
		const timer = setTimeout( () => {
			setFileName( search );
			setPage( 1 );
		}, 400 );
		return () => clearTimeout( timer );
	}, [ search ] );

	const { data, isLoading, isError, error } = useCdnEventsQuery( {
		page,
		perPage,
		actionType,
		fileName,
		period,
	} );

	const rows = ( data?.data ?? [] ).map( ( row, index ) => ( {
		id: row.ID || row.id || `${ page }-${ index }`,
		action: actionTypeLabel( row.ActionType ),
		filePath:
			( isCustomHostAction( row.ActionType )
				? row.DomainName
				: row.FilePath ) || '—',
		ip: row.IP || '—',
		time: formatEventTime( row.TimeLog ),
	} ) );

	const total = data?.totalCount ?? 0;

	const handlePerPageChange = ( value ) => {
		setPerPage( value );
		setPage( 1 );
	};

	const handleActionChange = ( value ) => {
		setActionType( value );
		setPage( 1 );
	};

	// A failed load must not read as an empty period — that's a real, plausible
	// empty state on this table and indistinguishable from one.
	let emptyText = null;
	if ( isError ) {
		emptyText = isTrafficmindUnavailable( error )
			? trafficmindConnectionMessage()
			: EMPTY_TEXT.failed;
	} else if ( isLoading && rows.length === 0 ) {
		emptyText = EMPTY_TEXT.loading;
	} else if ( rows.length === 0 ) {
		emptyText =
			EMPTY_TEXT[ actionType || fileName ? 'filtered' : 'period' ];
	}

	return {
		rows,
		total,
		page,
		perPage,
		emptyText,
		isError,
		search,
		setSearch,
		actionType,
		handleActionChange,
		handlePerPageChange,
		goPrev: () => setPage( ( p ) => Math.max( 1, p - 1 ) ),
		goNext: () => setPage( ( p ) => p + 1 ),
	};
};
