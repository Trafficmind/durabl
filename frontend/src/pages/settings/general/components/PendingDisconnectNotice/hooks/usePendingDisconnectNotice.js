import { __ } from 'lib/i18n';
import { pendingDisconnect } from 'lib/installationState';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import {
	useDismissPendingRevokeMutation,
	useRetryRevokeMutation,
} from '../../../../components/ConnectAccountDialog/hooks/useConnectionApi';

// One sentence per state, looked up rather than chosen by a ternary.
const TEXT = {
	retrying: __(
		'Trafficmind has not confirmed that this site was disconnected. The site is disconnected here, and Durabl keeps retrying.'
	),
	gaveUp: __(
		'Trafficmind never confirmed that this site was disconnected, and Durabl stopped retrying. The site may still be linked to your Trafficmind account. Contact Trafficmind support to finish the disconnect, then dismiss this notice.'
	),
};

/**
 * Run a mutation once at a time; a failure is the shared mutation error toast.
 *
 * @param {Object} mutation A TanStack mutation.
 * @return {Function} The guarded call.
 */
const once = ( mutation ) => async () => {
	if ( mutation.isPending ) {
		return;
	}
	try {
		await mutation.mutateAsync();
	} catch {
		// The shared mutation error toast reports it.
	}
};

/**
 * What Settings → General says about a disconnect the panel did not confirm
 * (`pending_revoke` of the installation status): the sentence for the state,
 * the retry while the site still holds the token to repeat it with, and the
 * dismissal (the note's ✕) once it gave up — nothing on the site can learn afterwards that
 * support finished the disconnect. Null `text` means nothing waits.
 *
 * @return {{text: ?string, canRetry: boolean, retrying: boolean, retry: Function, canDismiss: boolean, dismiss: Function}} notice state
 */
export const usePendingDisconnectNotice = () => {
	const status = useInstallationStatusQuery();
	const retryMutation = useRetryRevokeMutation();
	const dismissMutation = useDismissPendingRevokeMutation();
	const pending = pendingDisconnect( { status: status.data } );

	return {
		text: pending ? ( pending.gaveUp ? TEXT.gaveUp : TEXT.retrying ) : null,
		canRetry: Boolean( pending?.canRetry ),
		retrying: retryMutation.isPending,
		retry: once( retryMutation ),
		canDismiss: Boolean( pending?.gaveUp && ! pending.canRetry ),
		dismiss: once( dismissMutation ),
	};
};
