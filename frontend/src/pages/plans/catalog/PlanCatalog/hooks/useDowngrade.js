import { useEffect, useState } from '@wordpress/element';
import { __, formatDate, sprintf } from 'lib/i18n';
import { vettedErrorMessage } from 'lib/apiError';
import {
	useCancelScheduledChangeMutation,
	useLicenseQuery,
	useSubscriptionsQuery,
	useSyncLicenseMutation,
} from 'hooks/useLicense';
import {
	useChangePreviewQuery,
	useDowngradeMutation,
	usePlanCatalogQuery,
} from '../../../hooks/usePlansApi';
import {
	Downgrade,
	PLAN_COPY,
	catalogFrom,
	featureIdsFor,
	formatMoney,
	heldPlansFrom,
	sells,
} from '../../../lib/pricing';

const FAILED = __( 'Could not change the plan. Please try again.' );
// A downgrade charges nothing; a change that asks for a payment is not one.
const NEEDS_PAYMENT = __(
	'This change needs a payment. Choose the plan in the checkout instead.'
);

// The panel's answer to a change to the plan the subscription already has.
const NOTHING_TO_CHANGE = 'nothing_to_change';
const PLAN_MATCHES = __( 'Your plan already matches this choice.' );

const TITLE = {
	[ Downgrade.REMOVE ]: ( name ) =>
		/* translators: %s: plan name, e.g. "CDN" */
		sprintf( __( 'Remove %s?' ), name ),
};

const TEXT = {
	[ Downgrade.REMOVE ]: ( name ) =>
		sprintf(
			/* translators: %s: plan name, e.g. "CDN" */
			__(
				'%s is removed from your subscription now. The unused time is credited to your next invoice.'
			),
			name
		),
};

/**
 * The downgrade of the Plans page: removing a held plan from the subscription
 * active on this site — the
 * connected account's own, on its own billing interval. The dialog prices the
 * change (`POST /license/subscriptions/change/preview`) and applies it; it
 * charges nothing, so no card form, and the licence is read again once applied.
 */
// A subscription whose last payment failed: the panel changes none of its plans
// until the overdue invoice is paid, which Update card on Settings does.
const UNPAID_STATUSES = [ 'past_due', 'unpaid' ];

const SWITCH_AT_YEAR_END = __(
	'Your plan switches to monthly billing at the end of the paid year.'
);

export const useDowngrade = () => {
	const { data } = usePlanCatalogQuery();
	const catalog = catalogFrom( data );
	const { data: license } = useLicenseQuery();
	const held = heldPlansFrom( license?.features );
	const {
		data: account,
		isPending: accountPending,
		isError: accountFailed,
	} = useSubscriptionsQuery( {
		enabled: held.length > 0,
	} );
	const owned = account?.subscriptions?.find(
		( subscription ) => subscription.active_on_this_site
	);
	const overdue = UNPAID_STATUSES.includes( owned?.status );
	// The site holds a plan, and none of the account's subscriptions is it: it
	// came with another account's licence key (a partner's). The panel changes
	// it only from that account, so nothing is sold here — the checkout would
	// refuse it in the same words (`useCheckout`'s `NOT_OWNED`).
	const elsewhere =
		held.length > 0 && Boolean( account ) && ! accountFailed && ! owned;
	// A switch to monthly billing waits for the end of the paid year: the panel
	// changes nothing else of the plan until then, or until it is cancelled.
	const switching = 'month' === owned?.scheduled_billing_interval;
	const cancelSwitch = useCancelScheduledChangeMutation();
	const switchStartsAt =
		switching && owned.paid_until
			? formatDate( owned.paid_until, {
					month: 'short',
					day: 'numeric',
					year: 'numeric',
			  } )
			: '';
	const switchOnDate = sprintf(
		/* translators: %s: a date, e.g. "Mar 1, 2027". */
		__( 'Your plan switches to monthly billing on %s.' ),
		switchStartsAt
	);
	// A site that holds a plan whose subscription is still being read, or could
	// not be: whether its payment is overdue is not known yet.
	const accountUnknown =
		held.length > 0 && Boolean( accountPending || accountFailed );
	const change = useDowngradeMutation();
	const sync = useSyncLicenseMutation();
	const [ target, setTarget ] = useState( null );
	const [ error, setError ] = useState( '' );
	// The panel answered that the plan already is what was asked for.
	const [ matches, setMatches ] = useState( false );

	const interval = owned?.billing_interval;
	const plans = target?.downgrade.plans ?? [];
	// A plan the subscription's interval does not sell is never dropped from the set.
	const sold = plans.every( ( key ) => sells( catalog, key, interval ) );
	const featureIds = sold ? featureIdsFor( catalog, plans, interval ) : [];
	const preview = useChangePreviewQuery(
		{
			subscription_uuid: owned?.subscription_uuid,
			feature_ids: featureIds,
			billing_interval: interval,
		},
		Boolean( target && owned && featureIds.length )
	);

	// A preview refused because the plan already matches: the licence this
	// page read is behind, so it is read again.
	const previewMatches = NOTHING_TO_CHANGE === preview.error?.code;
	useEffect( () => {
		if ( previewMatches ) {
			sync.mutate();
		}
		// Once per refusal; `sync` is stable for the component's life.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ previewMatches ] );

	const open = ( plan ) => {
		setError( '' );
		setMatches( false );
		setTarget( plan );
	};

	const close = () => {
		if ( ! change.isPending ) {
			setTarget( null );
		}
	};

	const confirm = async () => {
		if ( ! owned || ! featureIds.length || change.isPending ) {
			return;
		}
		setError( '' );
		try {
			const result = await change.mutateAsync( {
				subscription_uuid: owned.subscription_uuid,
				feature_ids: featureIds,
				billing_interval: interval,
			} );
			if ( 'applied' !== result?.status ) {
				setError( NEEDS_PAYMENT );
				return;
			}
			sync.mutate();
			setTarget( null );
		} catch ( e ) {
			if ( NOTHING_TO_CHANGE === e?.code ) {
				setMatches( true );
				sync.mutate();
				return;
			}
			setError( vettedErrorMessage( e ) || FAILED );
		}
	};

	// The last plan's preview stays on screen while this one loads: never named.
	const quote = preview.isPlaceholderData ? undefined : preview.data;
	const name = target ? PLAN_COPY[ target.key ].name : '';
	const planMatches = matches || previewMatches;
	let invoice = '';
	if ( planMatches ) {
		invoice = PLAN_MATCHES;
	} else if ( quote && ! quote.charged_now ) {
		invoice = sprintf(
			/* translators: 1: a date, 2: an amount, e.g. "€10.60" */
			__( 'Next invoice on %1$s: %2$s' ),
			formatDate( quote.next_payment_at * 1000, {
				month: 'short',
				day: 'numeric',
				year: 'numeric',
			} ),
			formatMoney(
				Math.round( quote.upcoming_invoice_total * 100 ),
				quote.currency
			)
		);
	} else if ( quote?.charged_now ) {
		invoice = NEEDS_PAYMENT;
	}

	return {
		// Only a subscription of the account's own can be changed here, and
		// only while its payments are current.
		available: Boolean( owned ) && ! overdue && ! switching,
		// The site's plan waits for its overdue payment: nothing is sold here.
		overdue,
		// The site's plan belongs to another account: nothing is sold here.
		elsewhere,
		// Says when the scheduled switch to monthly billing starts.
		switchNote: switchStartsAt ? switchOnDate : SWITCH_AT_YEAR_END,
		switching,
		keepYearly: () =>
			switching &&
			! cancelSwitch.isPending &&
			cancelSwitch.mutate( {
				subscription_uuid: owned.subscription_uuid,
			} ),
		keepingYearly: cancelSwitch.isPending,
		// The site's subscription could not be read.
		accountFailed: held.length > 0 && Boolean( accountFailed ),
		// No plan change can start: the subscription is overdue, switches to
		// monthly billing, belongs to another account, or is not read yet.
		locked: overdue || switching || elsewhere || accountUnknown,
		// The interval it is billed on.
		interval: interval ?? null,
		open,
		close,
		confirm,
		isOpen: Boolean( target ),
		title: target ? TITLE[ target.downgrade.kind ]( name ) : '',
		text: target ? TEXT[ target.downgrade.kind ]( name ) : '',
		invoice,
		loading: preview.isFetching,
		error:
			error ||
			( target && ! sold
				? __( 'This plan is not sold on your billing interval.' )
				: '' ) ||
			( preview.isError && ! previewMatches
				? vettedErrorMessage( preview.error ) || FAILED
				: '' ),
		ready:
			! planMatches &&
			Boolean( quote ) &&
			! quote.charged_now &&
			! preview.isFetching,
		saving: change.isPending,
	};
};
