import {
	keepPreviousData,
	useMutation,
	useQuery,
	useQueryClient,
} from '@tanstack/react-query';
import {
	changeSubscription,
	completeCheckout,
	createCheckout,
	getCheckoutReceipt,
	getChangeStatus,
	getCheckoutStatus,
	getPlanCatalog,
	previewChange,
	previewCheckout,
} from '@api';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { useReconnectRequired } from 'hooks/useLicense';
import { isConnected } from 'lib/installationState';
import { __ } from 'lib/i18n';
import { queryKeys } from 'lib/queryKeys';
import { DEFAULT_COUNTRY } from '../lib/country';

// Every refusal in this flow is shown beside the field it is about, so none of
// these mutations also raises the shared error toast.
const INLINE = { meta: { skipErrorToast: true } };
// A preview's refusal is said in the order summary or beside its field, so it
// is not repeated in the page's error banner either.
const PREVIEW = { meta: { skipErrorToast: true, skipErrorBanner: true } };

// How often, and how many times, a paid purchase or a held change is asked again.
const STATUS_POLL_MS = 2000;
const STATUS_POLLS = 30;
const LIVE = [ 'active', 'trialing' ];
// A held change still waiting for its payment; any other status is final:
// `applied`, or a change that will not be applied (its payment expired).
const CHANGE_WAITING = [ 'payment_required', 'pending' ];

/**
 * Whether a status query has been asked its last time — answered or refused: a
 * panel that keeps failing must not be asked for as long as the page is open.
 *
 * @param {?Object} state A query's state.
 */
export const pollsSpent = ( state ) =>
	( state?.dataUpdateCount ?? 0 ) + ( state?.errorUpdateCount ?? 0 ) >=
	STATUS_POLLS;

/**
 * Both intervals' checkout catalogs, as the panel sends them. A site with no
 * connected account gets the panel's public catalog — prices in the currency an
 * account registered from `country` is billed in, no trial, tax details or
 * payment key — so its checkout can price the order before the buyer signs up,
 * at the prices that hold after; connecting asks for the account's own. The
 * last answer stays on screen while another country's loads. Not read while
 * the panel rejects the token: it would refuse the account's catalog, and the
 * page offers a reconnect instead.
 *
 * @param {string} [country] The buyer's country, for a site with no account.
 */
export const usePlanCatalogQuery = ( country = DEFAULT_COUNTRY ) => {
	const { data: status } = useInstallationStatusQuery();
	const connected = isConnected( { status } );
	const reconnect = useReconnectRequired();
	return useQuery( {
		queryKey: connected
			? queryKeys.planCatalog( 'account' )
			: queryKeys.planCatalog( 'public', country ),
		queryFn: () => getPlanCatalog( connected ? undefined : country ),
		staleTime: Infinity,
		placeholderData: connected ? undefined : keepPreviousData,
		enabled: ! reconnect,
	} );
};

/**
 * The order summary of `params`; kept on screen while the next one loads.
 *
 * @param {Object}  params  The preview's arguments.
 * @param {boolean} enabled Whether the order can be priced yet.
 */
export const useCheckoutPreviewQuery = ( params, enabled ) =>
	useQuery( {
		queryKey: queryKeys.checkoutPreview( params ),
		queryFn: () => previewCheckout( params ),
		enabled,
		placeholderData: keepPreviousData,
		retry: false,
		...PREVIEW,
	} );

/**
 * What changing the site's subscription costs; kept on screen while the next
 * answer loads.
 *
 * @param {Object}  params  The preview's arguments.
 * @param {boolean} enabled Whether the change can be priced yet.
 */
export const useChangePreviewQuery = ( params, enabled ) =>
	useQuery( {
		queryKey: queryKeys.changePreview( params ),
		queryFn: () => previewChange( params ),
		enabled,
		placeholderData: keepPreviousData,
		retry: false,
		...PREVIEW,
	} );

/**
 * Change the site's subscription. A change scheduled for the end of the paid
 * period moves no entitlement: only the subscriptions are read again.
 */
export const useChangeSubscriptionMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: changeSubscription,
		...INLINE,
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.subscriptions() } ),
	} );
};

/** Downgrade the site's subscription, which charges nothing: said in a toast. */
export const useDowngradeMutation = () =>
	useMutation( {
		mutationFn: changeSubscription,
		meta: {
			skipErrorToast: true,
			successToast: __( 'Your plan was changed.' ),
		},
	} );

/**
 * Whether a change held for its payment is applied, asked again while it still
 * waits for the payment; `spent` once it has been asked its last time, `failed`
 * once the panel answered that it will not be applied.
 *
 * @param {?string} uuid   The subscription, null before such a change.
 * @param {Object}  [plan] The plan the change asked for (`feature_ids`, `billing_interval`).
 */
export const useChangeStatusQuery = ( uuid, plan ) => {
	const client = useQueryClient();
	const query = useQuery( {
		queryKey: queryKeys.changeStatus( uuid ),
		queryFn: () => getChangeStatus( uuid, plan ),
		enabled: Boolean( uuid ),
		// Every change of a subscription shares its key: an earlier change's
		// `applied` must not answer for the next one.
		gcTime: 0,
		refetchInterval: ( q ) =>
			( q.state.data &&
				! CHANGE_WAITING.includes( q.state.data.status ) ) ||
			pollsSpent( q.state )
				? false
				: STATUS_POLL_MS,
		...INLINE,
	} );
	const status = query.data?.status;
	return {
		...query,
		spent: pollsSpent(
			client.getQueryState( queryKeys.changeStatus( uuid ) )
		),
		failed:
			Boolean( status ) &&
			'applied' !== status &&
			! CHANGE_WAITING.includes( status ),
	};
};

/** Start a purchase. */
export const useCreateCheckoutMutation = () =>
	useMutation( { mutationFn: createCheckout, ...INLINE } );

/** Finish a trial purchase once its card is saved. */
export const useCompleteCheckoutMutation = () =>
	useMutation( { mutationFn: completeCheckout, ...INLINE } );

/**
 * The state of a paid purchase, asked again until the panel switches it on;
 * `spent` once it has been asked its last time.
 *
 * @param {?string} uuid The purchase, null before one is paid.
 */
export const useCheckoutStatusQuery = ( uuid ) => {
	const client = useQueryClient();
	const query = useQuery( {
		queryKey: queryKeys.checkoutStatus( uuid ),
		queryFn: () => getCheckoutStatus( uuid ),
		enabled: Boolean( uuid ),
		refetchInterval: ( q ) =>
			LIVE.includes( q.state.data?.status ) || pollsSpent( q.state )
				? false
				: STATUS_POLL_MS,
		...INLINE,
	} );
	return {
		...query,
		spent: pollsSpent(
			client.getQueryState( queryKeys.checkoutStatus( uuid ) )
		),
	};
};

/**
 * What a purchase was paid with, once it is live.
 *
 * @param {?string} uuid    The purchase.
 * @param {boolean} enabled Whether it is live.
 */
export const useCheckoutReceiptQuery = ( uuid, enabled ) =>
	useQuery( {
		queryKey: queryKeys.checkoutReceipt( uuid ),
		queryFn: () => getCheckoutReceipt( uuid ),
		enabled: Boolean( uuid ) && enabled,
		...INLINE,
	} );
