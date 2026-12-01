import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getUploadValidation, updateUploadValidation } from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * Data hooks of the Scan settings screen (the upload check is read by the setup
 * drawer too). The scan settings themselves
 * are shared with the overview (`hooks/useScanSettings`).
 */

// The upload check's switch: its own route, not a field of the scan settings.
// The setup drawer reads it too, and keeps it off while it does not need it.
export const useUploadValidationQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.uploadValidation(),
		queryFn: getUploadValidation,
		enabled,
	} );

// Saved by the form's Save, so the draft lives in the screen's hook; the cache
// takes only the server's answer, which carries more than the boolean sent —
// turning the check on fetches the signature catalogue, so `catalogue_ready`
// (and the coverage beside it) is the server's to report.
export const useUpdateUploadValidationMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: ( enabled ) => updateUploadValidation( enabled ),
		// A settings save just before this write invalidated the status; a re-read
		// still in flight must not land after this answer and replace it.
		onMutate: () =>
			qc.cancelQueries( { queryKey: queryKeys.uploadValidation() } ),
		onSuccess: ( data ) => {
			qc.setQueryData( queryKeys.uploadValidation(), data );
		},
		// The read cancelled above put the old status back; without an answer to
		// replace it, it has to be done again or the coverage warning describes
		// the settings from before the save.
		onError: () =>
			qc.invalidateQueries( { queryKey: queryKeys.uploadValidation() } ),
	} );
};
