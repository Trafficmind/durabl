import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
	checkConfigFile,
	exportSettings,
	importSettings,
	previewSettingsImport,
	restoreConfigFile,
} from '@api';

/** Data hooks for the Import/Export tab. */
export const useExportSettingsMutation = () =>
	useMutation( {
		mutationFn: ( parts ) => exportSettings( parts ),
	} );

/** What importing the chosen parts would change. Writes nothing. */
export const usePreviewSettingsImportMutation = () =>
	useMutation( {
		mutationFn: ( { document, parts } ) =>
			previewSettingsImport( document, parts ),
	} );

/**
 * Applies the chosen parts. It writes through many screens' routes at once, so
 * every cached read is refetched afterwards.
 */
export const useImportSettingsMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { document, parts } ) =>
			importSettings( document, parts ),
		onSuccess: () => queryClient.invalidateQueries(),
	} );
};

// Both calls report through the business hook (the server's own sentence), so
// the shared mutation toast stays out.
const OWN_ERROR = { skipErrorToast: true };

/** Checks a file chosen to replace a configuration file. Writes nothing. */
export const useCheckConfigFileMutation = () =>
	useMutation( {
		mutationFn: ( { kind, file } ) => checkConfigFile( kind, file ),
		meta: OWN_ERROR,
	} );

/** Replaces a configuration file with the one the check passed. */
export const useRestoreConfigFileMutation = () =>
	useMutation( {
		mutationFn: ( { kind, file, token } ) =>
			restoreConfigFile( kind, file, token ),
		meta: OWN_ERROR,
	} );
