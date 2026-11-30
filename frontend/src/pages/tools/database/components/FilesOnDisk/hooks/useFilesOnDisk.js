import { __, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import {
	useDatabaseStorageQuery,
	useRecalculateDiskUsageMutation,
} from '../../../hooks/useDatabaseApi';

const PART_LABEL = {
	plugins: __( 'Plugins' ),
	themes: __( 'Themes' ),
	uploads: __( 'Uploads' ),
	mu_plugins: __( 'Must-use plugins' ),
	other: __( 'Other files' ),
};

/**
 * Business hook for the Files on disk card: the five sections ordered by size,
 * "Other files" always last since it is the remainder rather than a section of
 * its own.
 *
 * Recalculate starts the walk in the background; the read polls until it ends.
 * An install never measured has no result yet: the backend starts the first
 * walk on its own when the tab is opened, and the card loads until it ends.
 */
export const useFilesOnDisk = () => {
	const query = useDatabaseStorageQuery();
	const recalculate = useRecalculateDiskUsageMutation();
	const usage = query.data?.disk;
	const running = 'running' === usage?.status;
	const ready = Boolean( usage?.computed_at );

	const keys = ready
		? Object.keys( usage.sections )
				.filter( ( key ) => 'other' !== key )
				.sort(
					( a, b ) =>
						usage.sections[ b ].bytes - usage.sections[ a ].bytes
				)
				.concat( 'other' )
		: [];

	return {
		ready,
		isLoading: query.isLoading || ( running && ! ready ),
		unavailable: query.isError,
		// When the sizes were measured, or nothing before the first measurement.
		stamp:
			ready &&
			sprintf(
				/* translators: %s: when the sizes were measured. */
				__( 'Last calculated %s' ),
				formatDateTimeStamp( usage.computed_at, { seconds: false } )
			),
		total: usage?.total ?? 0,
		parts: keys.map( ( key ) => ( {
			key,
			label: PART_LABEL[ key ] ?? key,
			size: usage.sections[ key ].bytes,
			series: 'other' === key ? 'grey' : undefined,
		} ) ),
		recalculating: running || recalculate.isPending,
		handleRecalculate: () => recalculate.mutate(),
	};
};
