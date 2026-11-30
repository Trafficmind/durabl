import { useMemo, useState } from '@wordpress/element';
import { formatDateTimeStamp } from 'lib/dates';
import {
	usePerformanceUrlHistoryQuery,
	useUrlRunsCount,
} from './usePerformanceApi';
import {
	comparableRuns,
	compareRuns,
	pairOptions,
	resolvePair,
	runLabels,
} from '../comparison';
import { makeCompareColumns } from '../components/columns';

const formatStart = ( run, options ) =>
	formatDateTimeStamp( run.created_time, options );

/**
 * The comparison, the drawer's second view: two of a URL's successful runs,
 * picked in the Older run and Newer run selects, and their stored metrics
 * side by side, from every run of the URL, whatever the run history's filters
 * show. The whole history is read once, and again when the URL's newest run
 * finishes. The view is mounted per URL, so a picked pair never carries over
 * to another URL.
 *
 * @param {string} url the compared URL
 */
export const useCompareRuns = ( url ) => {
	const { data, isLoading, isError } = usePerformanceUrlHistoryQuery( url );
	useUrlRunsCount( url );
	const [ chosen, setChosen ] = useState( {} );

	// Kept while the read is: a pick or a poll answering the same runs
	// (TanStack keeps the same data then) formats no label again.
	const read = data?.data;
	const runs = useMemo( () => comparableRuns( read ?? [] ), [ read ] );
	const labels = useMemo( () => runLabels( runs, formatStart ), [ runs ] );
	const pair = resolvePair( runs, chosen );
	const toOption = ( run ) => ( {
		value: run.id,
		label: labels.get( run.id ),
	} );
	const options = pair ? pairOptions( runs, pair ) : { older: [], newer: [] };

	return {
		columns: makeCompareColumns(),
		isLoading,
		unavailable: isError && runs.length === 0,
		olderOptions: options.older.map( toOption ),
		newerOptions: options.newer.map( toOption ),
		olderId: pair?.older.id ?? null,
		newerId: pair?.newer.id ?? null,
		// Each pick pins the other run too, so a new run arriving with the
		// next read does not move the pair under the reader.
		setOlder: ( id ) =>
			setChosen( { olderId: id, newerId: pair?.newer.id } ),
		setNewer: ( id ) =>
			setChosen( { olderId: pair?.older.id, newerId: id } ),
		metrics: pair
			? compareRuns( [ pair.older, pair.newer ] )?.metrics ?? []
			: [],
	};
};
