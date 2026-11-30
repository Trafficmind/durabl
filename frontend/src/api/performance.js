import { http } from './http';

const R = '/performance';

export const startPerformanceScan = ( body = {} ) => http.post( R, body );

export const getPerformanceList = ( params = {} ) =>
	http.get( `${ R }/list`, params );

// One row per benchmarked URL: its newest run and `runs_count`, the panel
// paging and sorting the URLs, `totalCount` counting them.
export const getPerformanceGrouped = ( params = {} ) =>
	http.get( `${ R }/grouped`, params );

// The most runs one read of a URL's history asks for: the server's page cap.
// Most URLs have fewer runs, and are read whole in one request.
const URL_HISTORY_PAGE = 100;

/**
 * A URL's whole run history, newest first, as `{ data, totalCount }`: read in
 * pages of `URL_HISTORY_PAGE` up to the server's total. The panel may answer
 * a read with fewer runs than asked; the reading then
 * goes on from where the answer ended, and an answer adding no run already
 * held ends it, so a panel ignoring the offset cannot loop. Each answer's
 * total is the one read on to: a run arriving mid-read shifts the pages by
 * one, so the run held twice is kept once and the oldest, pushed past the
 * first total, is still read. The run that arrived is not (it heads a page
 * already read), so `totalCount` may count one run more than `data` holds
 * until the next read.
 *
 * @param {string} url the benchmarked URL
 * @return {Promise<{data: Array, totalCount: number}>} every run of the URL
 */
export const getPerformanceUrlHistory = async ( url ) => {
	const read = ( offset ) =>
		getPerformanceList( {
			url,
			_start: offset,
			_end: offset + URL_HISTORY_PAGE,
		} );
	const first = await read( 0 );
	let total = first.totalCount ?? first.data.length;
	const runs = new Map( first.data.map( ( run ) => [ run.id, run ] ) );
	let offset = first.data.length;
	while ( offset < total ) {
		const page = await read( offset );
		const fresh = page.data.filter( ( run ) => ! runs.has( run.id ) );
		if ( 0 === fresh.length ) {
			break;
		}
		fresh.forEach( ( run ) => runs.set( run.id, run ) );
		offset += page.data.length;
		total = page.totalCount ?? total;
	}
	return { data: [ ...runs.values() ], totalCount: total };
};

// The site's published pages/posts for the run-test picker, as
// `{ path, title }[]` (path = benchmark target, title = post title hint). An
// optional search term filters the list server-side — a numeric term matches by
// post ID, otherwise it's a title/content search (WP_Query `s`) — so the picker
// stays responsive on sites with more pages than the result cap.
export const getPerformancePaths = ( search = '' ) =>
	http.get( `${ R }/paths`, search ? { search } : {} );

// Raw Lighthouse report for a finished benchmark (detail view).
export const getPerformanceRaw = ( id ) => http.get( `${ R }/raw`, { id } );

export const getPerformanceUsage = async () => {
	const data = await http.get( `${ R }/usage` );
	if (
		! data ||
		! [ data.limit, data.used, data.remaining ].every(
			( value ) => Number.isFinite( value ) && value >= 0
		) ||
		! Number.isFinite( Date.parse( data.resets_at ) )
	) {
		throw new Error( 'Invalid performance usage response' );
	}
	return data;
};
export const getPerformanceReport = ( id ) =>
	http.get( `${ R }/report`, { id } );
export const getPerformanceDelivery = ( id ) =>
	http.get( `${ R }/delivery`, { id } );
export const getTrackedUrls = async () => {
	const data = await http.get( `${ R }/tracked` );
	if (
		! data ||
		! Array.isArray( data.items ) ||
		! [ data.limit, data.used ].every(
			( value ) => Number.isFinite( value ) && value >= 0
		)
	) {
		throw new Error( 'Invalid tracked URL response' );
	}
	return data;
};
export const addTrackedUrl = ( body ) => http.post( `${ R }/tracked`, body );
export const deleteTrackedUrl = ( id ) =>
	http.delete( `${ R }/tracked/${ id }` );
