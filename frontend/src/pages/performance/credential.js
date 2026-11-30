import { errorMessage } from 'lib/apiError';
import { pendingRefetchInterval } from '../../lib/pendingRefetch';

/**
 * The two answers every Performance route gives while the installation has no
 * credential to call Trafficmind with (`Service\PerformanceCredential`): the
 * site's key is still being registered, or Trafficmind refused it. A setup stage,
 * not a broken read — the page banner says which, and the blocks keep their
 * controls under it, with Run test disabled, since the panel could only refuse it.
 */
export const CredentialState = {
	PENDING: 'performance_activation_pending',
	REJECTED: 'performance_key_rejected',
};

const CREDENTIAL_UNAVAILABLE = Object.values( CredentialState );

/** Milliseconds before each of the first re-reads while the key is pending. */
export const PENDING_FIRST_REFETCH_MS = 3_000;

/** How many of a read's answers are re-read after `PENDING_FIRST_REFETCH_MS`. */
export const PENDING_FIRST_REFETCH_COUNT = 3;

/** Milliseconds between the later re-reads while the key is pending. */
export const PENDING_REFETCH_MS = 30_000;

/**
 * @param {Object|null|undefined} error The query's error.
 * @return {boolean} Refused for want of a credential.
 */
export const isCredentialUnavailable = ( error ) =>
	CREDENTIAL_UNAVAILABLE.includes( error?.code );

/**
 * The answer of a history or allowance read for a credential state, and the
 * failure itself for anything else: `{ credential, message }`, where
 * `credential` is one of `CredentialState` and `message` the vetted sentence
 * the page banner prints. Kept as the query's data rather than its error, so
 * the page keeps it on screen while the read is repeated
 * (`lib/pendingRefetch.js`).
 *
 * @param {any} error the request's error
 * @return {{credential: string, message: string}} the credential state as data
 * @throws {any} the error, when it names no credential state
 */
export const credentialStateOrThrow = ( error ) => {
	if ( ! isCredentialUnavailable( error ) ) {
		throw error;
	}

	return { credential: error.code, message: errorMessage( error ) };
};

/**
 * Whether a query's data is a credential state, current or left over from an
 * earlier answer. For telling the state apart from real data only; what the
 * screen shows reads `credentialStateOf()`.
 *
 * @param {any} data the query's data
 * @return {boolean} true for a credential state
 */
export const isCredentialStateData = ( data ) =>
	CREDENTIAL_UNAVAILABLE.includes( data?.credential );

/**
 * The credential state of a read's **current** answer, or null for any other
 * answer. The model:
 *
 * | Query's error | Query's data       | Credential state |
 * |---------------|--------------------|------------------|
 * | none          | a credential state | that state       |
 * | none          | real data or none  | null             |
 * | a failure     | anything           | null             |
 *
 * A failed re-read is the current answer even though TanStack keeps the last
 * data beside the error (the reads do not retry): a pending state held over
 * from before would keep the "being activated" notice next to the page's
 * failure banner and Run test disabled although the key may be registered by
 * now. The failure is shown instead, and the next successful read decides.
 *
 * @param {Object} query       the query's result or state
 * @param {any}    query.data  the query's data
 * @param {any}    query.error the query's error, or null
 * @return {?{credential: string, message: string}} the state, or null
 */
export const credentialStateOf = ( { data, error } ) =>
	! error && isCredentialStateData( data ) ? data : null;

/**
 * The re-read cadence of a Performance read while the site's key is pending:
 * 3 seconds after each of its first three answers, so the first visit's race
 * (one read registering the key while another is answered "pending") clears
 * within seconds, then every 30 seconds until the key is registered. A refused
 * key, real data or a failed read stops it.
 */
export const credentialRefetchInterval = pendingRefetchInterval( {
	isPending: ( data ) =>
		isCredentialStateData( data ) &&
		CredentialState.PENDING === data.credential,
	first: PENDING_FIRST_REFETCH_MS,
	firstCount: PENDING_FIRST_REFETCH_COUNT,
	interval: PENDING_REFETCH_MS,
} );
