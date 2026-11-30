import { formatCount } from 'lib/format';
import { SERIES } from '../../../databaseView';
import { sourceName } from '../../../sourceName';
import {
	useDatabaseStorageQuery,
	useRefreshDatabaseStorageMutation,
} from '../../../hooks/useDatabaseApi';

/**
 * Business hook for the Database storage card: the totals and the "By source"
 * breakdown. The largest tables are a card of their own (`LargestTables`).
 *
 * Refresh re-measures in the background; the read polls until it ends. An
 * install never measured has no figures yet: the backend starts the first run
 * on its own when the tab is opened, and the card loads until the sizes
 * arrive. A database that would not report its sizes reads as unavailable.
 */
export const useDatabaseStorage = () => {
	const query = useDatabaseStorageQuery();
	const refresh = useRefreshDatabaseStorageMutation();

	const storage = query.data?.storage;
	const running = 'running' === storage?.status;
	const ready =
		Boolean( storage?.computed_at ) && false !== storage.available;
	const sources = ready ? storage.sources : [];

	return {
		ready,
		isLoading: query.isLoading || ( running && ! storage?.computed_at ),
		unavailable: query.isError || false === storage?.available,
		refreshing: running || refresh.isPending,
		handleRefresh: () => refresh.mutate(),
		size: ready ? storage.summary.bytes : 0,
		tableCount: formatCount( ready ? storage.summary.tables : 0 ),
		rows: formatCount( ready ? storage.summary.rows : 0 ),
		engine: ready ? storage.summary.engine : '',
		// "Other plugins" keeps the grey wherever it falls.
		sources: sources.map( ( source, i ) => ( {
			key: source.key,
			label: sourceName( source ),
			size: source.bytes,
			series: 'other' === source.key ? 'grey' : SERIES[ i ],
		} ) ),
	};
};
