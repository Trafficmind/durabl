import {
	useMetricStatusQuery,
	useUpdateMetricStatusMutation,
} from 'hooks/useMetricStatus';

/**
 * State for the header's data-collection toggle. The switch follows the server's answer
 * rather than a local copy of it: the mutation updates the shared `metricStatus` cache
 * optimistically and rolls it back on failure, so there is no second source of truth to
 * drift — and the checkbox on Settings → General reads the same key.
 */
export const useDataCollection = () => {
	const query = useMetricStatusQuery();
	const mutation = useUpdateMetricStatusMutation();

	// Loading or failed, `enabled` would read as a confident "off" about a
	// consent nobody read — and the switch stays on screen when the card's own
	// data fails, since it is a setting read from this separate query.
	const unknown = query.isLoading || query.isError;

	return {
		enabled: true === query.data?.status,
		unknown,
		isSaving: mutation.isPending,
		handleToggle: ( next ) => {
			if ( mutation.isPending || unknown ) {
				return;
			}

			mutation.mutate( next );
		},
	};
};
