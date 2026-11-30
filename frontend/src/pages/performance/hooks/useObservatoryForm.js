import { errorMessage } from 'lib/apiError';
import { useQueryClient } from '@tanstack/react-query';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';
import { useToast } from 'components/Toast';
import { usePerformancePathPicker } from './usePerformancePathPicker';
import {
	usePerformanceUsageQuery,
	useStartPerformanceMutation,
} from './usePerformanceApi';
import { credentialStateOf, isCredentialStateData } from '../credential';
export const useObservatoryForm = ( { onSuccess } = {} ) => {
	const toast = useToast();
	const client = useQueryClient();
	const picker = usePerformancePathPicker();
	const usage = usePerformanceUsageQuery();
	const start = useStartPerformanceMutation();
	// Every Performance route answers 409 while the site has no credential yet,
	// so a run could only be refused: the form stays in view under the banner.
	// The allowance read keeps that answer as its data (`credentialStateOrThrow`);
	// a failed re-read ends it (`credentialStateOf`), and the state it leaves
	// behind as data is no allowance either.
	const noCredential = null !== credentialStateOf( usage );
	const allowance = isCredentialStateData( usage.data )
		? undefined
		: usage.data;
	const exhausted = allowance?.remaining === 0;
	// One gate for the button and the submit, so the two cannot drift apart.
	const runDisabled = start.isPending || exhausted || noCredential;
	const handleSubmit = async ( event ) => {
		event.preventDefault();
		if ( runDisabled ) {
			return;
		}
		try {
			await start.mutateAsync( picker.path ? { path: picker.path } : {} );
			picker.resetPath();
			toast.success( __( 'Benchmark started' ) );
			onSuccess?.();
		} catch ( error ) {
			const current = client.getQueryData( queryKeys.performanceUsage() );
			const quotaMessage = __(
				'The monthly performance test quota has been reached'
			);
			const fallback = __( 'Could not start the benchmark' );
			toast.error( __( 'The performance test could not be started' ), {
				description:
					error?.data?.status === 429 && current?.remaining === 0
						? quotaMessage
						: errorMessage( error, fallback ),
			} );
		}
	};
	return {
		...picker,
		isLoading: start.isPending,
		exhausted,
		noCredential,
		runDisabled,
		usage: allowance,
		usageLoading: usage.isLoading,
		usageError:
			noCredential ||
			( usage.isError && usage.error?.data?.status !== 404 ),
		handleSubmit,
	};
};
