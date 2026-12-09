import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
	dismissPendingRevoke,
	retryRevoke,
	revokeConnection,
	sendSignInCode,
	verifySignInCode,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { invalidateBindingQueries } from 'lib/bindingQueries';
import { __ } from 'lib/i18n';
import { toastBus } from 'lib/toastBus';

// Every refusal in this flow is shown beside the field it is about, so none of
// these mutations also raises the shared error toast.
const INLINE = { meta: { skipErrorToast: true } };

/**
 * Email a connect code: the password-less connect's first half, shared with
 * the Plans checkout's sign-in (the same backend routes and API functions).
 * Resending is the same mutation run again.
 */
export const useSendConnectCodeMutation = () =>
	useMutation( { mutationFn: sendSignInCode, ...INLINE } );

/**
 * Check the emailed connect code and finish the connection. The variables pass
 * straight through, so the mutation also accepts `two_factor_code` for the
 * retry after a `{ two_factor_required: true }` answer (a TOTP 2FA account).
 */
export const useVerifyConnectCodeMutation = () =>
	useMutation( { mutationFn: verifySignInCode, ...INLINE } );

// What `LicenseService::state()` answers once `forget_credentials()` has run.
const DISCONNECTED_LICENSE = {
	has_installation_token: false,
	reconnect_required: false,
	is_premium: false,
	features: [],
	feature_names: [],
	subscription: null,
	held_by_another_account: false,
};

/**
 * Disconnect the installation (`POST /trafficmind/revoke`). The credential is
 * gone afterwards. The licence is set to the disconnected state first, so the
 * account's subscriptions — a read gated on the connection — are disabled before
 * they are dropped and no request goes out with the revoked token; then the
 * licence and every read the binding decides are read again
 * (`lib/bindingQueries`): among them the domain link, which a disconnect drops
 * with it, and the notification settings, whose `owner_delivery` decides
 * whether Email notifications shows the account owner as a recipient.
 */
export const useRevokeConnectionMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: revokeConnection,
		onSuccess: ( data ) => {
			// The site is disconnected either way; only what the panel said differs.
			if ( false === data?.confirmed ) {
				toastBus.warning(
					__(
						'Account disconnected on this site, but Trafficmind did not confirm it. Durabl will keep retrying.'
					)
				);
			} else {
				toastBus.success( __( 'Trafficmind account disconnected' ) );
			}
			qc.setQueryData( queryKeys.license(), ( prev ) => ( {
				...prev,
				...DISCONNECTED_LICENSE,
			} ) );
			qc.removeQueries( { queryKey: queryKeys.subscriptions() } );
			qc.invalidateQueries( { queryKey: queryKeys.license() } );
			invalidateBindingQueries( qc );
		},
	} );
};

const RETRY_TEXT = {
	confirmed: __( 'Trafficmind confirmed the disconnect' ),
	failed: __(
		'Trafficmind did not confirm the disconnect. Try again later.'
	),
};

/**
 * Repeat a disconnect the panel did not confirm (`POST /trafficmind/revoke/retry`),
 * then re-read the status, whose `pending_revoke` is what the notice shows.
 * Says what the panel answered; a retry that found nothing to repeat is silent.
 */
export const useRetryRevokeMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: retryRevoke,
		onSuccess: ( data ) => {
			const text = RETRY_TEXT[ data?.outcome ];
			if ( 'confirmed' === data?.outcome ) {
				toastBus.success( text );
			} else if ( text ) {
				toastBus.warning( text );
			}
			qc.invalidateQueries( {
				queryKey: queryKeys.installationStatus(),
			} );
		},
	} );
};

/**
 * Drop the notice of a disconnect Durabl gave up repeating
 * (`DELETE /trafficmind/revoke/pending`), then re-read the status, whose
 * `pending_revoke` is what the notice shows. A refusal (the retries are still
 * running) is the shared mutation error toast.
 */
export const useDismissPendingRevokeMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: dismissPendingRevoke,
		onSuccess: () => {
			qc.invalidateQueries( {
				queryKey: queryKeys.installationStatus(),
			} );
		},
	} );
};
