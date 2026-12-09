import { __ } from 'lib/i18n';
import {
	canCancelNow,
	hasUsableConnection,
	subscriptionLifecycle,
} from 'lib/subscriptionStatus';
import {
	useActivateLicenseMutation,
	useActivateSubscriptionMutation,
	useCancelScheduledChangeMutation,
	useCancelSubscriptionMutation,
	useDeactivateLicenseMutation,
	useLicenseQuery,
	useResumeSubscriptionMutation,
	useSubscriptionsQuery,
	useSwitchSubscriptionMutation,
} from 'hooks/useLicense';
import {
	fallbackBindingFromLicense,
	formatCurrentTrialEnd,
	formatRecurringPrice,
	formatSubscriptionDate,
	planLabelFromAddons,
	resolveSubscriptionRow,
} from '../../../subscriptionState';

// The plan's name from its add-ons ("Durabl Premium", "File security + CDN");
// a plan with none still needs a name on its row.
const planName = ( addons ) =>
	planLabelFromAddons( addons ) || __( 'Subscription' );

// `now` is resolved once per render and passed to both builders: one payload is
// read against one instant, so two rows ending at the same time cannot land on
// different sides of the expiring-soon window.
const buildSubscription = ( sub, now ) => ( {
	id: sub.subscription_uuid,
	plan: planName( sub.addons ),
	...subscriptionLifecycle( sub, now ),
	quantity: sub.quantity ?? 0,
	keysUsed: sub.keys_used ?? 0,
	keysFree: sub.keys_free ?? 0,
	paidUntil: formatSubscriptionDate( sub.paid_until ),
	price: formatRecurringPrice( sub ),
	trialEndsAt: formatCurrentTrialEnd( sub ),
	// Cancellation scheduled for the period end: the row offers Resume instead
	// of Cancel.
	cancelAtPeriodEnd: Boolean( sub.cancel_at_period_end ),
	// Moves to monthly billing at the end of the paid year.
	switchesToMonthly: 'month' === sub.scheduled_billing_interval,
} );

// The activation on this site carries its own lifecycle and dates, so a seat
// held through someone else's key is described without the owned list.
const buildBinding = ( lic, now ) => ( {
	subscriptionId: lic.subscription_uuid,
	plan: planName( lic.addons ),
	addonKeys: ( Array.isArray( lic.addons ) ? lic.addons : [] ).map(
		( a ) => a?.key
	),
	...subscriptionLifecycle( lic, now ),
	paidUntil: formatSubscriptionDate( lic.paid_until ),
	price: formatRecurringPrice( lic ),
	trialEndsAt: formatCurrentTrialEnd( lic ),
	cancelAtPeriodEnd: Boolean( lic.cancel_at_period_end ),
} );

/**
 * General's Subscription card, its data and its writes: the plans in the
 * connected account (`GET /license/subscriptions`), the one protecting this site
 * (`currentLicenseBinding`), and assigning, switching, deactivating and the
 * licence key; buying and managing a plan go to the Plans page.
 *
 * The account read is installation-token-gated and refused on a disconnected or
 * reconnect-required site, so it runs only while the connection is usable. A
 * licensed site whose account read is unavailable keeps its binding from the
 * cached licence (`fallbackBindingFromLicense`), marked `stale`, so it does not
 * collapse to the "choose a plan" table.
 */
export const useSubscriptions = () => {
	const license = useLicenseQuery();
	const canManage = hasUsableConnection( license.data );
	const query = useSubscriptionsQuery( { enabled: canManage } );
	const activateSubMutation = useActivateSubscriptionMutation();
	const switchSubMutation = useSwitchSubscriptionMutation();
	const activateKeyMutation = useActivateLicenseMutation( {
		reportsInline: true,
	} );
	const deactivateMutation = useDeactivateLicenseMutation();
	const cancelMutation = useCancelSubscriptionMutation();
	// An overdue subscription ends at once (`canCancelNow()`).
	const cancelNowMutation = useCancelSubscriptionMutation( {
		endsNow: true,
	} );
	const resumeMutation = useResumeSubscriptionMutation();
	const cancelSwitchMutation = useCancelScheduledChangeMutation();

	const busy =
		activateSubMutation.isPending ||
		switchSubMutation.isPending ||
		activateKeyMutation.isPending ||
		deactivateMutation.isPending ||
		cancelMutation.isPending ||
		cancelNowMutation.isPending ||
		resumeMutation.isPending ||
		cancelSwitchMutation.isPending;

	const now = Date.now();
	const dataBinding =
		( query.data?.activeLicenses ?? [] )
			.filter( ( lic ) => lic.is_current_site )
			.map( ( lic ) => buildBinding( lic, now ) )[ 0 ] ?? null;
	const fallbackBinding =
		! dataBinding && ( query.isError || ! canManage )
			? fallbackBindingFromLicense( license.data )
			: null;
	const currentLicenseBinding = dataBinding ?? fallbackBinding;
	const currentId = currentLicenseBinding?.subscriptionId ?? null;

	const subscriptions = ( query.data?.subscriptions ?? [] )
		.map( ( sub ) => buildSubscription( sub, now ) )
		.map( ( sub ) => ( {
			...sub,
			...resolveSubscriptionRow( sub, currentId ),
		} ) );

	const currentSubscription =
		subscriptions.find( ( sub ) => sub.id === currentId ) ?? null;

	const assign = async ( subscriptionUuid ) => {
		if ( busy || ! subscriptionUuid ) {
			return false;
		}
		const mutation = currentLicenseBinding
			? switchSubMutation
			: activateSubMutation;
		try {
			await mutation.mutateAsync( {
				subscription_uuid: subscriptionUuid,
			} );
			return true;
		} catch {
			// The shared mutation error toast reports it.
			return false;
		}
	};

	// Answers `{ ok, error }`: the licence key dialog shows a refusal beside
	// the field rather than in the shared toast.
	const activateKey = async ( key ) => {
		const trimmed = ( key || '' ).trim();
		if ( busy || ! trimmed ) {
			return { ok: false, error: null };
		}
		try {
			await activateKeyMutation.mutateAsync( { key: trimmed } );
			return { ok: true, error: null };
		} catch ( error ) {
			return { ok: false, error };
		}
	};

	const deactivate = async () => {
		if ( busy ) {
			return false;
		}
		try {
			await deactivateMutation.mutateAsync();
			return true;
		} catch {
			return false;
		}
	};

	// Buying and managing a plan both happen on the Plans page.
	const goToPlans = () =>
		window.location.assign(
			window.durabl?.adminUrls?.plans || 'admin.php?page=durabl-plans'
		);

	// Answers whether the change was made, so the cancel dialog closes only
	// on success.
	const setAutoRenew = async ( subscriptionUuid, cancel ) => {
		if ( busy || ! subscriptionUuid ) {
			return false;
		}
		const endsNow =
			cancel &&
			canCancelNow(
				subscriptions.find( ( sub ) => sub.id === subscriptionUuid )
			);
		let mutation = resumeMutation;
		if ( cancel ) {
			mutation = endsNow ? cancelNowMutation : cancelMutation;
		}
		try {
			await mutation.mutateAsync( {
				subscription_uuid: subscriptionUuid,
			} );
			return true;
		} catch {
			// The shared mutation error toast reports it.
			return false;
		}
	};

	const cancelSwitch = async ( subscriptionUuid ) => {
		if ( busy || ! subscriptionUuid ) {
			return;
		}
		try {
			await cancelSwitchMutation.mutateAsync( {
				subscription_uuid: subscriptionUuid,
			} );
		} catch {
			// The shared mutation error toast reports it.
		}
	};

	return {
		canManage,
		// No data yet, disabled or not — a gap in which the "choose a plan" table
		// must not flash before the binding arrives.
		isLoading: license.isLoading || ( canManage && query.isPending ),
		isError: query.isError,
		currentLicenseBinding,
		// The binding rebuilt from the cached licence: no seats, no account
		// actions until the account can be read again.
		stale: Boolean( fallbackBinding ),
		currentSubscription,
		subscriptions,
		busy,
		assigning: activateSubMutation.isPending || switchSubMutation.isPending,
		activatingKey: activateKeyMutation.isPending,
		deactivating: deactivateMutation.isPending,
		cancelling: cancelMutation.isPending || cancelNowMutation.isPending,
		assign,
		activateKey,
		deactivate,
		buy: goToPlans,
		manage: goToPlans,
		cancel: ( subscriptionUuid ) => setAutoRenew( subscriptionUuid, true ),
		resume: ( subscriptionUuid ) => setAutoRenew( subscriptionUuid, false ),
		cancelSwitch,
	};
};
