import { useEffect, useRef, useState } from '@wordpress/element';
import { useSyncLicenseMutation } from 'hooks/useLicense';
import {
	checkoutReturnStatus,
	checkoutReturnSubscription,
	hasCheckoutReturn,
	urlWithoutCheckoutReturn,
} from './checkoutReturn';
import { useCheckoutReturnStatusQuery } from './useCheckoutReturnApi';
// Relative, not the alias: the hook's tests load it for real.
import { ENDED_PURCHASE_STATUSES } from '../../../lib/purchaseStatus';

// The plan is switched on by a Stripe webhook, which can come a little after
// the buyer: without a purchase to ask about, the licence is read once more
// after this long.
const SECOND_SYNC_MS = 10000;

// The subscription statuses of a purchase that is live; one that ended without
// being paid is `ENDED_PURCHASE_STATUSES`, shared with the Plans checkout.
const LIVE = [ 'active', 'trialing' ];

/** What the return from a payment that left the page says. */
export const CheckoutReturnState = {
	NONE: 'none',
	// The bank or wallet refused the payment, or the purchase ended unpaid.
	REFUSED: 'refused',
	// The payment is not confirmed yet: the plan switches on once it is.
	PROCESSING: 'processing',
	// Asked the panel its last time and the plan is still not live.
	LATE: 'late',
};

/**
 * Handles a return from a payment that left the Plans page (a bank's or a
 * wallet's page, `?tm_checkout=<subscription id>`): the panel is asked about
 * that purchase until its plan is live — which also switches it on when the
 * webhook is late — and the licence is read then; the heartbeat that would
 * notice is hourly. A return naming no purchase reads the licence at once and
 * once more after 10 s. The marker is dropped from the URL, so a reload stays
 * a local read.
 *
 * Mounted by the Settings page root.
 */
export const useCheckoutReturn = () => {
	const { mutate: sync } = useSyncLicenseMutation();
	const started = useRef( false );
	const synced = useRef( false );
	const [ state, setState ] = useState( CheckoutReturnState.NONE );
	// The purchase the panel is asked about.
	const [ uuid, setUuid ] = useState( null );
	const status = useCheckoutReturnStatusQuery( uuid );

	useEffect( () => {
		if (
			started.current ||
			! hasCheckoutReturn( window.location.search )
		) {
			return;
		}
		started.current = true;
		const { search } = window.location;
		window.history.replaceState(
			{},
			'',
			urlWithoutCheckoutReturn( window.location )
		);
		if ( 'failed' === checkoutReturnStatus( search ) ) {
			setState( CheckoutReturnState.REFUSED );
			return;
		}
		const subscription = checkoutReturnSubscription( search );
		if ( subscription ) {
			setUuid( subscription );
			setState( CheckoutReturnState.PROCESSING );
			return;
		}
		sync();
		const timer = setTimeout( () => sync(), SECOND_SYNC_MS );
		return () => clearTimeout( timer );
		// `sync` is stable for the component's life.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// The purchase is live (or the panel was asked its last time): the licence
	// is read once, and the screen says how it ended.
	useEffect( () => {
		const answer = status.data?.status;
		if ( ! uuid || synced.current ) {
			return;
		}
		if ( LIVE.includes( answer ) ) {
			synced.current = true;
			sync();
			setState( CheckoutReturnState.NONE );
		} else if ( ENDED_PURCHASE_STATUSES.includes( answer ) ) {
			synced.current = true;
			setState( CheckoutReturnState.REFUSED );
		} else if ( status.spent ) {
			synced.current = true;
			sync();
			setState( CheckoutReturnState.LATE );
		}
		// `sync` is stable for the component's life.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ uuid, status.data?.status, status.spent ] );

	return {
		state,
		refused: CheckoutReturnState.REFUSED === state,
		processing: CheckoutReturnState.PROCESSING === state,
		late: CheckoutReturnState.LATE === state,
		dismiss: () => setState( CheckoutReturnState.NONE ),
	};
};
