import { http } from './http';
import dayjs from 'dayjs';
import utc from 'dayjs/plugin/utc';

// Extend locally: this module calls dayjs().utc() and must not rely on another
// module (lib/utils) having registered the plugin first. dayjs.extend is idempotent.
dayjs.extend( utc );

const R = '/analytics/security/events';

const formatUtcDateTime = ( value ) =>
	value ? dayjs( value ).utc().format( 'YYYY-MM-DD HH:mm:ss' ) : value;

const getRollingPeriodRange = ( period ) => {
	const end = dayjs();

	switch ( period ) {
		case '30m':
			return { start: end.subtract( 30, 'minute' ), end };
		case '6h':
			return { start: end.subtract( 6, 'hour' ), end };
		case '12h':
			return { start: end.subtract( 12, 'hour' ), end };
		case '24h':
			return { start: end.subtract( 24, 'hour' ), end };
		case '7d':
			return { start: end.subtract( 7, 'day' ), end };
		case '30d':
			return { start: end.subtract( 30, 'day' ), end };
		default:
			return { start: end.subtract( 24, 'hour' ), end };
	}
};

export const getSecurityEventsSampled = ( {
	_start = 0,
	_end = 10,
	period,
	dateFrom,
	dateTo,
	_sort: _s,
	_order: _o,
	requestType: _requestType,
	...filters
} = {} ) => {
	const perPage = _end - _start || 10;
	const page = Math.floor( _start / perPage ) + 1;

	let dateFromParam = dateFrom;
	let dateToParam = dateTo;
	if ( ! dateFromParam && ! dateToParam && period ) {
		// The WP endpoint has no `period` arg for sampled logs. Match the
		// remote service semantics: rolling window from now back by the period.
		const { start, end } = getRollingPeriodRange( period );
		dateFromParam = start;
		dateToParam = end;
	}
	dateFromParam = formatUtcDateTime( dateFromParam );
	dateToParam = formatUtcDateTime( dateToParam );

	return http
		.get( `${ R }/events-statistics`, {
			...filters,
			page,
			per_page: perPage,
			date_from: dateFromParam,
			date_to: dateToParam,
		} )
		.then( ( res ) => ( {
			data: res?.data ?? [],
			totalCount: res?.total ?? 0,
		} ) );
};

export const getEventsSummaryBySource = ( params = {} ) =>
	http.get( `${ R }/events-statistics-summary`, params );

// Requests by the action applied to them, for the Events KPI row:
// `{ blocked, challenged, allowed, requests }`, each `{ total, prev_total }`.
// `prev_total` is null for a period the backend does not compare; a local `total` is null where the
// log cannot know it (Live Traffic logging security events only).
export const getEventsTotals = ( params = {} ) =>
	http.get( `${ R }/events-statistics-totals`, params );

// Service breakdown for the Threat Detection Summary bar: `[{ field, total }]`.
export const getEventsByService = ( params = {} ) =>
	http.get( `${ R }/events-statistics-by-service`, params );

// Multi-dimension breakdown for the Activity Breakdown grid: a flat
// `[{ key, value, total }]` (key = dimension → one card; more keys once bound).
export const getEventsBySource = ( params = {} ) =>
	http.get( `${ R }/events-statistics-source`, params );
