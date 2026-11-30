import { useEffect, useState } from '@wordpress/element';
import { QUERIES_KEY } from '../../constants';
import { useDnsQueriesApi } from '../../hooks/useDnsQueriesApi';

/**
 * Queries-tab state. `period` and `items` are both owned by the page
 * (`useDnsPage`) and arrive as props: the period's selector lives in the shared
 * `PageHeader`, and the CSV export button that also needs `items` renders there
 * too, so the page is the nearest ancestor of every consumer. Neither is
 * returned again from here — the component reads its own props.
 *
 * @param {Object} root0
 * @param {string} root0.period reporting range, e.g. '24h'
 * @param {string} root0.items  top-N row count, e.g. '5'
 */
export const useDnsQueries = ( { period, items } ) => {
	const [ key, setKey ] = useState( QUERIES_KEY.QUERY_NAME );
	const [ isInitialized, setIsInitialized ] = useState( false );

	const { analyticsData, unavailable } = useDnsQueriesApi( {
		period,
		items,
	} );

	useEffect( () => {
		setIsInitialized( true );
	}, [] );

	return {
		analyticsData,
		unavailable,
		isInitialized,
		key,
		setKey,
	};
};
