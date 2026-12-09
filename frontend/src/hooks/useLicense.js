import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback } from '@wordpress/element';
import {
	activateLicense,
	activateSubscription,
	cancelScheduledChange,
	cancelSubscription,
	completeCardChange,
	deactivateLicense,
	getLicense,
	getSubscriptions,
	resumeSubscription,
	startCardChange,
	switchSubscription,
	syncLicense,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
// Relative, not the alias: tests that load this module for real resolve no alias.
import { invalidateBindingQueries } from '../lib/bindingQueries';
import { needsReconnect } from '../lib/installationState';
import { __ } from 'lib/i18n';

// `undefined`, not `null`, when the bridge is absent: react-query treats any
// non-undefined `initialData` as real data and stamps it fresh, so `null` here
// would leave the query permanently seeded with nothing and — under the app's
// default staleTime — never fetch to recover.
const BOOTSTRAP =
	typeof window === 'undefined' ? undefined : window.durabl?.license;

/**
 * Resolved entitlement state (`is_premium`, `features[]`, `subscription`,
 * connection flags). Seeds from the `window.durabl.license` bridge for a
 * synchronous first render, then inherits the app's default freshness window
 * (`lib/queryClient`) — no override here, because the bridge is regenerated from
 * the local option snapshot by PHP on every WordPress page load, so an immediate
 * REST read on mount would only re-fetch what we were just handed. The option
 * itself is refreshed by the hourly heartbeat and by the live pull after a
 * lifecycle mutation; confirmed mutations also seed this query with their
 * returned state.
 *
 * `options` is spread last for the rare passive reader that wants the cached
 * state without triggering its own refetch (`{ refetchOnMount: false }`) — the
 * gate uses this so re-mounting gate checks across a page's tabs don't each
 * refire the license read.
 *
 * @param {Object} [options] Extra react-query options merged over the defaults.
 */
export const useLicenseQuery = ( options = {} ) =>
	useQuery( {
		queryKey: queryKeys.license(),
		queryFn: getLicense,
		initialData: BOOTSTRAP,
		...options,
	} );

/**
 * Whether the panel rejects this installation's token (`reconnect_required` on a
 * connected installation). The server then reads every paid feature as absent
 * (`FeaturesState::granted_features()`), so the licence looks free while the
 * subscription may well be paid: every purchase offer becomes a reconnect.
 * Read passively off the bootstrap seed, like the header's account block — no
 * request of its own.
 *
 * @return {boolean} Reconnect required.
 */
export const useReconnectRequired = () => {
	const { data } = useLicenseQuery( { enabled: false } );
	return needsReconnect( { license: data } );
};

/**
 * Whether the site's plan belongs to another Trafficmind account — it came with
 * that account's licence key (a partner's) — as the account view last said
 * (`held_by_another_account`, `Access\SubscriptionStanding`). That account changes
 * it; a purchase here would be refused, so every purchase offer gives way to the
 * sentence saying so. False until the account view has been read once (Settings →
 * General): unknown is never taken for another account's. False while the panel
 * rejects the token (`useReconnectRequired()`): the rejected token wins, and every
 * offer is a reconnect then. Read passively off the bootstrap seed, like
 * `useReconnectRequired()`.
 *
 * @return {boolean} The plan is another account's.
 */
export const useHeldByAnotherAccount = () => {
	const { data } = useLicenseQuery( { enabled: false } );
	return (
		true === data?.held_by_another_account &&
		! needsReconnect( { license: data } )
	);
};

/**
 * The account inventory: `subscriptions` the caller owns and `activeLicenses`
 * they hold across sites. Normalises the wire envelope to camelCase arrays so
 * consumers never touch `active_licenses`. Gated by `enabled`.
 *
 * **Settings-only.** `GET /license/subscriptions` proxies the platform, so
 * every call is a network round-trip off the WordPress host. A global surface
 * (anything mounted from `lib/mountApp.js`) must never consume this — it would
 * fire on every admin page; read the local per-installation snapshot off
 * `useLicenseQuery` instead. Inherits the app's default freshness window rather
 * than overriding it, so navigating the Settings tabs doesn't re-issue the
 * round-trip; mutations invalidate the key, which refetches regardless.
 *
 * Each answer also re-reads the local licence: the server stores this site's entry
 * of the account view while answering (its lifecycle, and whether the plan is
 * another account's — `held_by_another_account`), so the licence the page holds is
 * older than the answer.
 *
 * @param {Object}  [opts]         Options.
 * @param {boolean} [opts.enabled] Whether to run the query (default `true`).
 */
export const useSubscriptionsQuery = ( { enabled = true } = {} ) => {
	const qc = useQueryClient();
	return useQuery( {
		queryKey: queryKeys.subscriptions(),
		queryFn: async () => {
			const data = await getSubscriptions();
			qc.invalidateQueries( { queryKey: queryKeys.license() } );
			return data;
		},
		select: ( data ) => ( {
			subscriptions: data?.subscriptions ?? [],
			activeLicenses: data?.active_licenses ?? [],
		} ),
		// Out of `components/PageErrorBanner`: this outage already has a
		// designed surface — `fallbackBindingFromLicense()` rebuilds the card
		// from the cached snapshot and marks it stale. A banner above it saying
		// the account could not be read would contradict the card that is
		// visibly still there.
		meta: { skipErrorBanner: true },
		enabled,
	} );
};

/**
 * Activate a subscription from a license key. The endpoint returns the
 * refreshed license state, so seed the license query with it directly — the
 * premium indicator flips to "Licensed" without a follow-up read — and refetch
 * the subscriptions list so the management screen reflects the newly-bound seat.
 * A licence change moves the domain gate, so the binding reads are re-read too
 * (`lib/bindingQueries`); every licence mutation below does the same.
 *
 * @param {Object}  [opts]               Options.
 * @param {boolean} [opts.reportsInline] The caller shows a refusal itself.
 */
export const useActivateLicenseMutation = ( {
	reportsInline = false,
} = {} ) => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => activateLicense( payload ),
		// A caller that shows the refusal beside the key field (Settings →
		// General's licence key dialog) drops the shared error toast.
		meta: {
			successToast: __( 'Activated on this site' ),
			...( reportsInline ? { skipErrorToast: true } : {} ),
		},
		onSuccess: ( data ) => {
			qc.setQueryData( queryKeys.license(), data );
			qc.invalidateQueries( { queryKey: queryKeys.subscriptions() } );
			invalidateBindingQueries( qc );
		},
	} );
};

/**
 * Activate one of the user's own subscriptions on this site (keyless
 * self-service). Same refresh contract as the by-key activation: seed the
 * license query with the returned state and refetch subscriptions so seat
 * counts / "active here" flip together.
 */
export const useActivateSubscriptionMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => activateSubscription( payload ),
		meta: { successToast: __( 'Activated on this site' ) },
		onSuccess: ( data ) => {
			qc.setQueryData( queryKeys.license(), data );
			qc.invalidateQueries( { queryKey: queryKeys.subscriptions() } );
			invalidateBindingQueries( qc );
		},
	} );
};

/**
 * Atomically switch this site's existing binding to another owned
 * subscription. There is deliberately no optimistic cache update: on failure
 * the current license query remains untouched, matching the backend rollback
 * contract. A confirmed response replaces the license state and refreshes the
 * account inventory.
 *
 * Both outcomes re-fetch the inventory: a rejected switch can mean the local
 * `currentLicenseBinding` is stale (the seat was released out-of-band), so the
 * refetch lets the card re-sync to the real state instead of the UI looping on
 * the same failure. Only the inventory is invalidated on failure — the license
 * entitlements stay as they were, preserving the rollback contract.
 */
export const useSwitchSubscriptionMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => switchSubscription( payload ),
		meta: { successToast: __( 'Activated on this site' ) },
		onSuccess: ( data ) => {
			qc.setQueryData( queryKeys.license(), data );
			qc.invalidateQueries( { queryKey: queryKeys.subscriptions() } );
			invalidateBindingQueries( qc );
		},
		onError: () => {
			qc.invalidateQueries( { queryKey: queryKeys.subscriptions() } );
		},
	} );
};

/**
 * Schedule the caller's subscription to end at the current period end. Seats
 * stay active until then, so local entitlements don't change — only the
 * subscriptions list is refetched so the row shows the pending cancellation.
 * The license query is deliberately left untouched.
 *
 * `endsNow` is the cancellation of an overdue subscription (`past_due`,
 * `unpaid` — `lib/subscriptionStatus` → `canCancelNow()`), which ends at once:
 * its toast says so, the licence is pulled from the panel (`POST /license/sync`,
 * as `useSyncLicenseMutation()` does) and the binding reads are re-read. A pull,
 * not a re-read of the local licence: that one changes only once the panel's
 * webhook or the next heartbeat has arrived, after the re-read.
 *
 * @param {Object}  [opts]         Options.
 * @param {boolean} [opts.endsNow] The subscription ends at once.
 */
export const useCancelSubscriptionMutation = ( { endsNow = false } = {} ) => {
	const qc = useQueryClient();
	// Each translated unconditionally; only the value is chosen.
	const toast = {
		later: __( 'Subscription will cancel at the end of the period' ),
		now: __( 'Subscription canceled' ),
	};
	return useMutation( {
		mutationFn: ( payload ) => cancelSubscription( payload ),
		meta: { successToast: toast[ endsNow ? 'now' : 'later' ] },
		onSuccess: () => {
			qc.invalidateQueries( { queryKey: queryKeys.subscriptions() } );
			if ( ! endsNow ) {
				return undefined;
			}
			// An overdue subscription ends at once (`canCancelNow()`), and its
			// features with it. Returned, so the mutation settles with the
			// licence it leaves; a failed pull falls back to the local read.
			invalidateBindingQueries( qc );
			return syncLicense()
				.then( ( data ) =>
					qc.setQueryData( queryKeys.license(), data )
				)
				.catch( () =>
					qc.invalidateQueries( { queryKey: queryKeys.license() } )
				);
		},
	} );
};

/**
 * Drop a switch to monthly billing scheduled for the end of the paid year.
 * Nothing moves until then, so only the subscriptions are read again.
 */
export const useCancelScheduledChangeMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => cancelScheduledChange( payload ),
		meta: { successToast: __( 'Your plan stays on yearly billing' ) },
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.subscriptions() } ),
	} );
};

/**
 * Clear a pending end-of-period cancellation so the subscription renews. Same
 * refresh contract as the cancel mutation: refetch subscriptions only.
 */
export const useResumeSubscriptionMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => resumeSubscription( payload ),
		meta: { successToast: __( 'Subscription renewal resumed' ) },
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.subscriptions() } ),
	} );
};

/**
 * Open a card change of the caller's subscription. The card dialog shows a
 * refusal itself, so no toast.
 */
export const useStartCardChangeMutation = () =>
	useMutation( {
		mutationFn: ( payload ) => startCardChange( payload ),
		meta: { skipErrorToast: true },
	} );

/**
 * Make the confirmed card the subscription's. Paying an overdue invoice may
 * change its status, so the subscriptions list is read again, and so is a plan
 * change's preview, which names the card the change is charged to.
 */
export const useCompleteCardChangeMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => completeCardChange( payload ),
		meta: { skipErrorToast: true },
		onSuccess: () => {
			qc.invalidateQueries( { queryKey: queryKeys.subscriptions() } );
			qc.invalidateQueries( { queryKey: queryKeys.changePreviewAll() } );
		},
	} );
};

/**
 * Release this site's seat. The endpoint returns the refreshed (demoted)
 * license state; seed the license query with it and refetch subscriptions so
 * the freed seat shows as available.
 */
export const useDeactivateLicenseMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: deactivateLicense,
		meta: { successToast: __( 'Deactivated on this site' ) },
		onSuccess: ( data ) => {
			qc.setQueryData( queryKeys.license(), data );
			qc.invalidateQueries( { queryKey: queryKeys.subscriptions() } );
			invalidateBindingQueries( qc );
		},
	} );
};

/**
 * Pull the license live from the panel and seed the returned state, for a seat this
 * site never activated itself — the panel binds it from a Stripe webhook. Fired by
 * `useCheckoutReturn` on a checkout-return page load, and by the Plans page once a
 * purchase or a change of plan is live.
 *
 * Seeding is what makes the premium flip visible here: the license query inherits
 * the app's 60s freshness window, so invalidating alone would not re-read. Same
 * contract as the activation mutations — hence no `successToast` (the page rendering
 * as licensed is the feedback) and `skipErrorToast`: neither trigger is a request the
 * user made, so a failure has nothing to report; the state simply stays as it was
 * until a reload or the heartbeat.
 */
export const useSyncLicenseMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: syncLicense,
		// A licence read changes no Getting started flag.
		meta: {
			skipErrorToast: true,
			onboardingStatus: true,
			setupStatus: true,
		},
		onSuccess: ( data ) => {
			qc.setQueryData( queryKeys.license(), data );
			qc.invalidateQueries( { queryKey: queryKeys.subscriptions() } );
			invalidateBindingQueries( qc );
		},
	} );
};

/**
 * Re-read the licence, the subscriptions and the binding reads after another tab
 * synced the licence with the panel. Sends no second licence sync; the
 * subscriptions and domain reads still reach the panel.
 */
export const useReloadLicense = () => {
	const qc = useQueryClient();
	return useCallback( () => {
		qc.invalidateQueries( { queryKey: queryKeys.license() } );
		qc.invalidateQueries( { queryKey: queryKeys.subscriptions() } );
		invalidateBindingQueries( qc );
	}, [ qc ] );
};

/**
 * Whether the resolved license is premium (`is_premium`, set when the
 * license holds at least one capability — see `LicenseService::state()`). Used by UI indicators
 * that reflect the account's tier rather than gating a specific page/route
 * (the dashboard Shield badge, the Settings license-status pill); page/route
 * gating goes through `useGate`/`lib/requirements` instead.
 */
export const useIsPremium = () => {
	const query = useLicenseQuery();
	return query.data?.is_premium ?? false;
};
