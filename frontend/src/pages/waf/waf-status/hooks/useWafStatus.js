import { useEffect, useRef, useState } from '@wordpress/element';
import { WafHandoverState } from 'lib/wafSource';
import { FeatureKeys } from 'lib/featureKeys';
import { useAddonFor } from 'hooks/useAddonCatalog';
import { domainLinkHref } from 'components/DomainLinkNotice';
import {
	useDismissWafLapseNoticeMutation,
	useWafEnforcementQuery,
} from 'hooks/useWafEnforcement';
import {
	useFinishWafHandoverMutation,
	useInvalidateWafReads,
	useResolveWafSettingsMutation,
	useRunWafHandoverMutation,
} from './useWafStatusApi';
import {
	WafStatusAction,
	wafSettingsReviewNotice,
	wafStatusNotice,
} from '../wafStatusNotice';
import { wafDisabledNotice } from '../wafDisabledNotice';

/**
 * The status line above the WAF tabs (`wafStatusNotice`), and the three things the
 * page does about the handover besides saying where it is.
 *
 * - **It starts a pending move itself, once per page load.** `GET /waf/enforcement`
 *   is a pure read and never runs the move; a page that finds it `pending` asks
 *   for it (`POST /waf/export`) one time, guarded by a ref — no retry loop. A
 *   failure is the shared mutation toast's, and the line stays on `pending` until
 *   the poll or a reload says otherwise. While the request is in flight the line
 *   says the rules are being moved.
 * - **It re-reads every WAF tab when the move settles**: `handover.state` leaving
 *   `pending`, or `handover.at` changing (a retry, or a run the poll sees finish).
 *   The first answer only records the baseline, so opening the page reads nothing
 *   twice.
 * - **It lets the operator finish a partial move without the failed items** —
 *   "Use Trafficmind rules" beside "Try again", for an item the panel will always
 *   refuse — but only where the backend accepts it (`handover.finishable`: every
 *   failure is a single row; a move refused as a whole, or with a whole section
 *   failed, may have moved nothing, and finishing it would wipe this server's
 *   rules). It asks first, in the page's own confirmation (it discards those items
 *   from this server), and the answer settles the move like a run's does.
 * - **It offers the choice on zone settings weaker than this server's**
 *   (`settings_review`, `wafSettingsReviewNotice`): use the Trafficmind account's,
 *   or send this server's to it. Either answer re-reads every WAF tab.
 * - **It says the emergency firewall switch is on** (`wafDisabledNotice`), decided
 *   apart from the status line.
 */
export const useWafStatus = () => {
	const { data: enforcement } = useWafEnforcementQuery();
	const run = useRunWafHandoverMutation();
	const finish = useFinishWafHandoverMutation();
	const resolveSettings = useResolveWafSettingsMutation();
	const dismiss = useDismissWafLapseNoticeMutation();
	const [ confirmingFinish, setConfirmingFinish ] = useState( false );
	const invalidateWafReads = useInvalidateWafReads();

	const state = enforcement?.handover?.state;
	const at = enforcement?.handover?.at;

	const started = useRef( false );
	useEffect( () => {
		if ( state === WafHandoverState.PENDING && ! started.current ) {
			started.current = true;
			run.mutate();
		}
	}, [ state, run ] );

	const seen = useRef( null );
	useEffect( () => {
		if ( undefined === state ) {
			return;
		}
		const previous = seen.current;
		seen.current = { state, at };
		if ( ! previous ) {
			return;
		}
		const settled =
			previous.state === WafHandoverState.PENDING &&
			state !== WafHandoverState.PENDING;
		if ( settled || previous.at !== at ) {
			invalidateWafReads();
		}
	}, [ state, at, invalidateWafReads ] );

	// The lapse line names the add-on granting `edge`; the catalog is read only
	// while that line can show.
	const edgeAddon = useAddonFor(
		enforcement?.show_lapse_notice ? FeatureKeys.EDGE : null
	);
	const notice = wafStatusNotice( enforcement, {
		running: run.isPending,
		edgeAddonName: edgeAddon?.name ?? '',
	} );
	const action = notice?.action ?? null;
	const canFinish =
		action === WafStatusAction.RETRY &&
		enforcement?.handover?.finishable === true;
	const settingsReview = wafSettingsReviewNotice( enforcement );

	return {
		// The emergency switch, whatever the status line says.
		disabledNotice: wafDisabledNotice( enforcement ),
		notice,
		// Settings (its activation banner links the domain), only on a screen that
		// manages the network.
		domainHref: action === WafStatusAction.DOMAIN ? domainLinkHref() : null,
		// Hidden while a run is in flight: the line says the rules are moving.
		canRetry: action === WafStatusAction.RETRY,
		handleRetry: () => run.mutate(),
		// The same partial line: finish the move without what it could not move.
		canFinish,
		// Closed as soon as the line no longer offers it (a retry or a poll moved on).
		confirmingFinish: canFinish && confirmingFinish,
		finishing: finish.isPending,
		requestFinish: () => setConfirmingFinish( true ),
		cancelFinish: () => setConfirmingFinish( false ),
		confirmFinish: () =>
			finish.mutate( undefined, {
				onSettled: () => setConfirmingFinish( false ),
			} ),
		// Zone settings weaker than this server's: take them, or send this server's.
		settingsReview,
		resolvingSettings: resolveSettings.isPending,
		takeZoneSettings: () => resolveSettings.mutate( 'zone' ),
		sendServerSettings: () => resolveSettings.mutate( 'local' ),
		canDismiss: action === WafStatusAction.DISMISS,
		dismissing: dismiss.isPending,
		handleDismiss: () => dismiss.mutate(),
	};
};
