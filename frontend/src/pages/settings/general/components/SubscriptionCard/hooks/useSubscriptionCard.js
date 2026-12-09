import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { ErrorKind, errorKind, vettedErrorMessage } from 'lib/apiError';
import { Tones, syncAgeBucket, syncTone, syncView } from 'lib/statusStrip';
import { ownsConnection } from 'lib/installationState';
import {
	canCancelNow,
	canManageSubscriptionPlan,
	canUpdateCard,
} from 'lib/subscriptionStatus';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { useHeldByAnotherAccount } from 'hooks/useLicense';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { useSubscriptions } from './useSubscriptions';
import { useUpdateCard } from './useUpdateCard';
import {
	activePlanMeta,
	defaultSelection,
	rowActions,
} from '../../../subscriptionState';

export const SubscriptionDialogs = {
	SWITCH: 'switch',
	DEACTIVATE: 'deactivate',
	CANCEL: 'cancel',
	LICENSE_KEY: 'license_key',
};

// The kinds of failure that are about the key itself; anything else (an outage,
// a fault) is not the key's fault and says so.
const KEY_REFUSED = new Set( [
	ErrorKind.VALIDATION,
	ErrorKind.REJECTED,
	ErrorKind.NOT_FOUND,
] );

const KEY_ERROR = {
	refused: __( 'This subscription license key is invalid or already in use' ),
	failed: __( 'Could not activate the license key. Please try again.' ),
};

/**
 * What the licence key dialog says under the field for a failed activation: the
 * backend's own sentence when it vetted one (the panel's refusal), else the
 * design's sentence for a refused key, else that the activation failed.
 *
 * @param {Error} error the activation's failure
 * @return {string} the sentence
 */
export const keyRefusal = ( error ) =>
	vettedErrorMessage( error ) ||
	KEY_ERROR[ KEY_REFUSED.has( errorKind( error ) ) ? 'refused' : 'failed' ];

/**
 * Keeps a valid selection in a subscription list: the row it starts on, and a
 * fallback when the picked row stops being selectable (a refetch, a switch).
 *
 * @param {Array}       subscriptions normalized rows
 * @param {string|null} currentId     this site's bound subscription
 */
export const useSelection = ( subscriptions, currentId ) => {
	const [ selectedId, setSelectedId ] = useState( () =>
		defaultSelection( subscriptions, currentId )
	);
	const previousCurrentId = useRef( currentId );

	useEffect( () => {
		const currentChanged = previousCurrentId.current !== currentId;
		previousCurrentId.current = currentId;
		setSelectedId( ( previous ) => {
			if ( currentChanged ) {
				return defaultSelection( subscriptions, currentId );
			}
			return subscriptions.find( ( sub ) => sub.id === previous )
				?.canSelect
				? previous
				: defaultSelection( subscriptions, currentId );
		} );
	}, [ subscriptions, currentId ] );

	return [ selectedId, setSelectedId ];
};

/**
 * When the installation last synced with Trafficmind, for the card's footnote:
 * the server-measured age as a `{ unit, count }` bucket, or the state that has
 * no age (`pending`, `never_stale` — see `syncView()`), and whether it is stale.
 *
 * @param {Object} status `installationStatus` payload
 * @return {?{key: string, unit: ?string, count: number, warn: boolean}} null when there is nothing to date
 */
export const syncNote = ( status ) => {
	const sync = syncView( { status } );
	if ( ! sync ) {
		return null;
	}
	const { unit, count } = syncAgeBucket( sync.ageSeconds );

	return {
		key: sync.key,
		unit,
		count,
		warn: Tones.WARN === syncTone( sync ),
	};
};

/**
 * The empty plan list's text key: the account has no plans, no account is
 * connected, or one is connected but needs a reconnect.
 *
 * @param {boolean} canManage the connection can be used
 * @param {Object}  [status]  `installationStatus` payload
 * @return {string} a key of the card's `EMPTY_TEXT`
 */
const emptyKeyOf = ( canManage, status ) => {
	if ( canManage ) {
		return 'empty';
	}
	return true === status?.connected ? 'unusable' : 'notConnected';
};

/**
 * General's Subscription card (Settings design): with no plan on this site, the
 * account's plans to choose from, a licence key and the checkout; with one, the
 * plan protecting the site and its menu — manage, switch, cancel or resume,
 * deactivate — each switch, cancellation and deactivation behind its own dialog.
 */
export const useSubscriptionCard = () => {
	// A refused license key focuses its field.
	const { ref: keyFieldRef, focusInvalid } = useFocusFirstInvalid();
	const subs = useSubscriptions();
	const status = useInstallationStatusQuery();
	const currentId = subs.currentLicenseBinding?.subscriptionId ?? null;
	// Switching, cancelling and deactivating act on the subscription the
	// connection holds, so a possible copy, or a status not read yet, is
	// offered none of them; the routes refuse a copy either way.
	const owns = ownsConnection( { status: status.data } );
	const heldElsewhere = useHeldByAnotherAccount();
	// Assigning a plan while one is bound is a switch.
	const mayAssign = owns || ! subs.currentLicenseBinding;
	const [ selectedId, setSelectedId ] = useSelection(
		subs.subscriptions,
		currentId
	);
	// Only the account's own plan active on this site has a card to change and
	// a plan to manage on the Plans page — the panel changes those for the
	// calling site's subscription alone — and only the site that owns the
	// connection may change them.
	const cardSubscription =
		owns && ! subs.stale && canUpdateCard( subs.currentSubscription )
			? subs.currentSubscription.id
			: null;
	const canManagePlan =
		owns &&
		! subs.stale &&
		canManageSubscriptionPlan( subs.currentSubscription );
	const scheduledSwitchUuid =
		owns && ! subs.stale && subs.currentSubscription?.switchesToMonthly
			? subs.currentSubscription.id
			: null;
	const updateCard = useUpdateCard();
	const [ dialog, setDialog ] = useState( null );
	// The plan the Cancel subscription dialog asks about.
	const [ cancelId, setCancelId ] = useState( null );
	const [ licenseKey, setLicenseKey ] = useState( '' );
	const [ keyError, setKeyError ] = useState( '' );

	const selected =
		subs.subscriptions.find( ( sub ) => sub.id === selectedId ) ?? null;

	const select = ( id ) => {
		const row = subs.subscriptions.find( ( sub ) => sub.id === id );
		if ( ! subs.busy && row?.canSelect ) {
			setSelectedId( id );
		}
	};

	const close = () => {
		setDialog( null );
		setKeyError( '' );
		setCancelId( null );
	};

	const actionsFor = ( row ) => {
		const actions = rowActions( row, currentId );
		return {
			...actions,
			canCancel: owns && actions.canCancel,
			canActivate: mayAssign && actions.canActivate,
		};
	};

	// The account's own plan bound here may be cancelled or resumed from the
	// card's menu, as its row could be from the list; a plan held by someone
	// else's key is not in the account's list and offers neither.
	const planActions =
		! subs.stale && subs.currentSubscription
			? actionsFor( subs.currentSubscription )
			: { canCancel: false, canResume: false };

	const cancelRow =
		subs.subscriptions.find( ( sub ) => sub.id === cancelId ) ?? null;

	// Cancelling asks first, naming the date until which the plan stays on.
	const openCancel = ( id ) => {
		const row = subs.subscriptions.find( ( sub ) => sub.id === id );
		if ( row && actionsFor( row ).canCancel ) {
			setCancelId( id );
			setDialog( SubscriptionDialogs.CANCEL );
		}
	};

	const confirmCancel = async () => {
		if ( ! owns || ! cancelId ) {
			close();
			return;
		}
		if ( await subs.cancel( cancelId ) ) {
			close();
		}
	};

	const openSwitch = () => {
		if ( ! owns ) {
			return;
		}
		setSelectedId( defaultSelection( subs.subscriptions, currentId ) );
		setDialog( SubscriptionDialogs.SWITCH );
	};

	const assign = ( id ) => ( mayAssign ? subs.assign( id ) : false );

	const activateSelected = async () => {
		if (
			mayAssign &&
			selected?.canActivateHere &&
			( await subs.assign( selected.id ) )
		) {
			close();
		}
	};

	const activateKey = async () => {
		setKeyError( '' );
		const { ok, error } = await subs.activateKey( licenseKey );
		if ( ok ) {
			setLicenseKey( '' );
			close();
		} else if ( error ) {
			setKeyError( keyRefusal( error ) );
			focusInvalid();
		}
	};

	const deactivate = async () => {
		if ( ! owns ) {
			close();
			return;
		}
		if ( await subs.deactivate() ) {
			close();
		}
	};

	return {
		keyFieldRef,
		isLoading: subs.isLoading,
		isError: subs.isError,
		canManage: subs.canManage,
		// No usable connection: the account cannot be read or written, so the
		// picker's actions are inert.
		locked: ! subs.canManage,
		// What the empty list says. A connection that needs a reconnect (a
		// rejected token, a domain conflict, suspicious activity) is still
		// connected: the banner names its step, so the card names none.
		emptyKey: emptyKeyOf( subs.canManage, status.data ),
		binding: subs.currentLicenseBinding,
		stale: subs.stale,
		meta: activePlanMeta(
			subs.currentLicenseBinding,
			subs.currentSubscription
		),
		subscriptions: subs.subscriptions,
		sync: syncNote( status.data ),
		selectedId,
		// "Activate on this site" / "Use on this site" act on a row that can
		// take this site and is not already its plan.
		canActivateSelected: Boolean(
			selected?.canActivateHere && selected.id !== currentId
		),
		busy: subs.busy,
		assigning: subs.assigning,
		activatingKey: subs.activatingKey,
		deactivating: subs.deactivating,
		cancelling: subs.cancelling,
		// The date the plan in the Cancel subscription dialog stays on until:
		// its trial end, else its paid period end; null when unknown.
		cancelEndsAt: cancelRow?.trialEndsAt ?? cancelRow?.paidUntil ?? null,
		// An overdue subscription ends at once instead (`canCancelNow()`): no
		// date to stay on until, and nothing left to resume.
		cancelEndsNow: canCancelNow( cancelRow ),
		dialog,
		licenseKey,
		keyError,
		select,
		close,
		// The bound plan's Switch and Deactivate entries.
		ownsConnection: owns,
		openSwitch,
		canUpdateCard: Boolean( cardSubscription ),
		updateCard,
		openUpdateCard: () =>
			Boolean( cardSubscription ) &&
			updateCard.openDialog( cardSubscription ),
		openDeactivate: () =>
			owns && setDialog( SubscriptionDialogs.DEACTIVATE ),
		openLicenseKey: () => setDialog( SubscriptionDialogs.LICENSE_KEY ),
		setLicenseKey: ( value ) => {
			setLicenseKey( value );
			setKeyError( '' );
		},
		activateSelected,
		activateKey,
		deactivate,
		buy: subs.buy,
		// The plan is another account's (a partner's key): that account changes
		// it, so the Switch dialog offers no "Select a plan", which would lead to a
		// Plans page with every button disabled.
		heldElsewhere,
		// The bound plan's Manage entry, which opens the Plans page.
		canManagePlan,
		// The bound plan's switch to monthly billing, and its cancellation.
		canCancelSwitch: Boolean( scheduledSwitchUuid ),
		cancelSwitch: () =>
			Boolean( scheduledSwitchUuid ) &&
			subs.cancelSwitch( scheduledSwitchUuid ),
		manage: subs.manage,
		rowActions: actionsFor,
		// The bound plan's Cancel and Resume entries.
		canCancelPlan: planActions.canCancel,
		canResumePlan: planActions.canResume,
		cancelPlan: () =>
			planActions.canCancel && openCancel( subs.currentSubscription.id ),
		resumePlan: () =>
			planActions.canResume && subs.resume( subs.currentSubscription.id ),
		openCancel,
		confirmCancel,
		resume: subs.resume,
		assign,
	};
};
