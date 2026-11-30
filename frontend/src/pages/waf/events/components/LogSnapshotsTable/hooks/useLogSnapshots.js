import { useState, useEffect } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { getCountryName } from 'lib/countries';
import { useSecurityEventsSampledQuery } from '../../../hooks/useEventsApi';
import {
	ACTION_LABELS_BY_SYSTEM_TYPE,
	SERVICE_LABELS_BY_SYSTEM_TYPE,
	systemTypeLabel,
} from '../../../../../../lib/securityEventLabels';
import { FILTERABLE_SERVICE_SYSTEM_TYPES } from '../../../constants';
import {
	SECURITY_EVENT_ACTIONS,
	actionKeyOf,
	hasCorazaMatch,
} from 'lib/securityEventAction';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';

const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[ 0 ].value;

// Filter selects. Action values are the display action keys (challenge / block
// / log) the endpoint filters on; services are the raw system_type keys.
const ACTION_OPTIONS = [
	{ value: '', label: __( 'All actions' ) },
	...SECURITY_EVENT_ACTIONS.map( ( value ) => ( {
		value,
		label: ACTION_LABELS_BY_SYSTEM_TYPE[ value ],
	} ) ),
];

const ALL_SERVICES_OPTION = { value: '', label: __( 'All services' ) };

// The service filter offers only the system types the events endpoint's
// `service` arg accepts (`FILTERABLE_SERVICE_SYSTEM_TYPES`: the backend enum
// `RequestLogType::SYSTEM_TYPES` without `proxy`). WordPress validates that arg
// before the controller reads the panel or the local log, so a site bound to the
// panel is held to the same list: any other value answers 400 and the table
// shows its error state. A verdict only the edge reports is still named in the
// rows (`systemTypeLabel()`), but it cannot be filtered on until the endpoint
// accepts it.
const SERVICE_OPTIONS = [
	ALL_SERVICES_OPTION,
	...FILTERABLE_SERVICE_SYSTEM_TYPES.map( ( value ) => ( {
		value,
		label: systemTypeLabel( value ),
	} ) ),
];

const serviceLabelOf = ( log ) => {
	const systemType = log.system_type || '';
	if ( hasCorazaMatch( log ) ) {
		return SERVICE_LABELS_BY_SYSTEM_TYPE.coraza_waf;
	}
	return systemTypeLabel( systemType );
};

/**
 * Business hook for the Log Snapshots table (Figma 147:8235). Owns the search +
 * action/country/service filters and the page, maps each sampled request log to
 * the row view-model the table renders, and derives the pagination range. The
 * server does the filtering/paging.
 * @param {Object} root0
 * @param {string} root0.period page-level selected period.
 */
export const useLogSnapshots = ( { period } ) => {
	const [ search, setSearch ] = useState( '' );
	const [ actionFilter, setActionFilter ] = useState( '' );
	const [ countryFilter, setCountryFilter ] = useState( '' );
	const [ serviceFilter, setServiceFilter ] = useState( '' );
	const [ page, setPage ] = useState( 0 );
	const [ perPage, setPerPage ] = useState( DEFAULT_PER_PAGE );
	const [ expandedId, setExpandedId ] = useState( null );

	const { data, isFetching, isError } = useSecurityEventsSampledQuery( {
		_start: page * perPage,
		_end: page * perPage + perPage,
		period,
		ip: search || undefined,
		action: actionFilter || undefined,
		country: countryFilter || undefined,
		service: serviceFilter || undefined,
	} );

	// Reset to the first page whenever the result set changes shape.
	useEffect( () => {
		setPage( 0 );
	}, [
		search,
		actionFilter,
		countryFilter,
		serviceFilter,
		period,
		perPage,
	] );

	const logs = data?.data ?? [];
	const totalItems = data?.totalCount ?? 0;

	const rows = logs.map( ( log, i ) => {
		const actionKey = actionKeyOf( log );
		return {
			id: log.request_id ?? `${ log.remote_addr }-${ i }`,
			date: formatDateTimeStamp( log.time ),
			actionKey,
			actionLabel: ACTION_LABELS_BY_SYSTEM_TYPE[ actionKey ] ?? actionKey,
			country: log.country,
			countryName: getCountryName( log.country ),
			ip: log.remote_addr,
			service: serviceLabelOf( log ),
			// Full log row for the expandable detail panel.
			raw: log,
		};
	} );

	// Reset the open detail row whenever the list changes underneath it.
	useEffect( () => {
		setExpandedId( null );
	}, [ page, search, actionFilter, countryFilter, serviceFilter, period ] );

	const totalPages = Math.max( 1, Math.ceil( totalItems / perPage ) );
	const rangeStart = totalItems === 0 ? 0 : page * perPage + 1;
	const rangeEnd = Math.min( page * perPage + rows.length, totalItems );

	return {
		unavailable: isError,
		rows,
		// `isLoading` is always a subset of `isFetching` (isPending &&
		// isFetching), so this is just `isFetching` under DataTable's prop name.
		isLoading: isFetching,
		search,
		setSearch,
		actionFilter,
		setActionFilter,
		actionOptions: ACTION_OPTIONS,
		countryFilter,
		setCountryFilter,
		serviceFilter,
		setServiceFilter,
		serviceOptions: SERVICE_OPTIONS,
		expandedId,
		toggleExpanded: ( row ) =>
			setExpandedId( ( current ) =>
				current === row.id ? null : row.id
			),
		rangeStart,
		rangeEnd,
		totalItems,
		showPagination: totalItems > DEFAULT_PER_PAGE,
		perPage,
		setPerPage,
		canGoPrev: page > 0,
		canGoNext: page < totalPages - 1,
		onPrev: () => setPage( ( p ) => Math.max( 0, p - 1 ) ),
		onNext: () => setPage( ( p ) => Math.min( totalPages - 1, p + 1 ) ),
	};
};
