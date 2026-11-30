import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { deliveryMode } from 'lib/notificationDelivery';
import { notificationsReady } from './emailNotificationsGate';
import {
	isDeliveryDirty,
	isDirty,
	isValidEmail,
	toDraft,
	toPayload,
	validateDraft,
	eventsOfGroup,
} from './notificationDraft';
import {
	describeEvent,
	EVENT_VIEWS,
	GROUP_VIEWS,
	REQUIREMENT_NOTES,
} from '../eventViews';
import { useNotificationSettingsApi } from '../../../hooks/useNotificationSettingsApi';
import { useUnsavedForm } from 'components/UnsavedChanges';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { SettingsTabs } from '../../../../tabs';

const TEST_FAILED = __(
	'The test email could not be sent. Please check your site email configuration.'
);

const NO_RECIPIENTS = __(
	'Add at least one recipient before sending a test email'
);

// Every text is translated unconditionally and a key picks it: the minifier
// folds a ternary between two `__()` calls into one call the extractor cannot read.
const LAST_EMAIL = {
	sent: ( channel, when ) =>
		/* translators: 1: who sends (Trafficmind account or WordPress), 2: date and time in UTC */
		sprintf( __( '%1$s: last email sent %2$s UTC' ), channel, when ),
	fallback: ( channel, when ) =>
		sprintf(
			/* translators: 1: who sends (Trafficmind account), 2: date and time in UTC */
			__( '%1$s: last email sent by WordPress as a fallback %2$s UTC' ),
			channel,
			when
		),
	error: ( channel, when ) =>
		/* translators: 1: who sends (Trafficmind account or WordPress), 2: date and time in UTC */
		sprintf( __( '%1$s: last email failed %2$s UTC' ), channel, when ),
};

// The channels `last_delivery` reports on (`DeliveryStatus::CHANNELS`).
const CHANNEL_LABEL = {
	service: __( 'Trafficmind account' ),
	wordpress: __( 'WordPress' ),
};

// Who sends, by `deliveryMode()` (spec D6: the page states it, nothing to choose).
const DELIVERY_FACT = {
	wordpress: __( "Emails are sent by this site's WordPress." ),
	hybrid: __(
		"Your Trafficmind account receives emails from Durabl. Other addresses receive them from this site's WordPress."
	),
	allWordpress: __( "All emails are sent by this site's WordPress." ),
};

/**
 * One line per channel of the last delivery, the Trafficmind channel only while
 * an account is connected (an older entry would name an owner that is gone).
 *
 * @param {?Object} last      The answer's `last_delivery`, `{ service, wordpress }`.
 * @param {boolean} connected Whether an account is connected.
 * @return {string[]} The lines, Trafficmind first.
 */
export const lastEmailLines = ( last, connected ) =>
	[ 'service', 'wordpress' ]
		.filter( ( channel ) => connected || 'service' !== channel )
		.map( ( channel ) => {
			const entry = last?.[ channel ];
			if ( ! entry?.at || ! entry?.status ) {
				return null;
			}
			const when = formatDateTimeStamp( entry.at, {
				seconds: false,
				timeZone: 'UTC',
			} );
			let key = 'error' === entry.status ? 'error' : 'sent';
			if ( 'sent' === key && entry.fallback ) {
				key = 'fallback';
			}
			return LAST_EMAIL[ key ]( CHANNEL_LABEL[ channel ], when );
		} )
		.filter( Boolean );

/**
 * Business hook for the Email Notifications tab. Owns the one editable draft
 * (delivery, alert limit, the catalogue's switches and parameters), its
 * validation, the partial save and the three-state test send, and shapes the
 * catalogue into the group cards the screen draws. Saving is the page's
 * "Unsaved changes" bar's — the form registers with it.
 */
export const useEmailNotifications = () => {
	// A refused save — the bar's, or Enter in a field — focuses the first field
	// it marked.
	const { ref: formRef, focusInvalid } = useFocusFirstInvalid();
	const { query, updateMutation, testMutation } =
		useNotificationSettingsApi();
	const settings = query.data;

	// No edit before the settings are read: on a failed GET the draft would sit at
	// its defaults, and one Save would write an empty recipient list over the
	// installation's real one. The predicate is pure and tested next door.
	const ready = notificationsReady( { data: settings } );
	const schema = useMemo( () => settings?.schema ?? {}, [ settings ] );

	const saved = useMemo( () => toDraft( settings ), [ settings ] );
	const savedRef = useRef( saved );
	savedRef.current = saved;
	// What the draft reseeds on: the snapshot's own content, so a refetch that
	// brings nothing new (a test send refreshes `last_delivery`) leaves an edit
	// in flight alone.
	const snapshotKey = JSON.stringify( saved );

	const [ draft, setDraft ] = useState( saved );
	const [ fieldErrors, setFieldErrors ] = useState( {} );
	const [ testState, setTestState ] = useState( 'idle' );
	const [ testError, setTestError ] = useState( '' );
	const testTimerRef = useRef( null );
	const recipientsRef = useRef( null );
	// Mirror of the committed recipients, kept current synchronously so the
	// Send test guard reads the just-committed value even when the commit comes
	// from the input blur fired by the same click (state would be stale).
	const recipientsValueRef = useRef( saved.recipients );

	useEffect( () => {
		setDraft( savedRef.current );
		recipientsValueRef.current = savedRef.current.recipients;
	}, [ snapshotKey ] );

	const errors = useMemo(
		() => validateDraft( draft, schema ),
		[ draft, schema ]
	);
	const dirty = ready && isDirty( draft, saved, schema );
	// A test send goes through the saved recipients and switches, not the draft's.
	const deliveryDirty = ready && isDeliveryDirty( draft, saved );

	// The account owner exists only while connected: then it has its own chip, the
	// "Send through WordPress" switch, and fallback while that switch is off.
	const connected = Boolean( settings?.has_connected_account );
	const deliveryFact =
		DELIVERY_FACT[
			deliveryMode( {
				has_connected_account: connected,
				send_through_wordpress: draft.send_through_wordpress,
			} )
		];

	// Every edit goes through one of these. The screen disables its controls
	// until the settings are read; these are the backstop behind that.
	const edit = ( change ) => {
		if ( ready ) {
			setDraft( change );
		}
	};

	const setRecipients = ( list ) => {
		if ( ! ready ) {
			return;
		}
		recipientsValueRef.current = list;
		setFieldErrors( ( prev ) =>
			prev.recipients ? { ...prev, recipients: undefined } : prev
		);
		edit( ( prev ) => ( { ...prev, recipients: list } ) );
	};

	const clearRecipientsError = () =>
		setFieldErrors( ( prev ) =>
			prev.recipients ? { ...prev, recipients: undefined } : prev
		);

	// Add-time gate for the recipients input: invalid addresses are rejected
	// before they can enter the list, with the reason shown under the input.
	const validateRecipient = ( email ) => isValidEmail( email );
	const handleInvalidRecipient = () =>
		setFieldErrors( ( prev ) => ( {
			...prev,
			recipients: __( 'Enter a valid email address' ),
		} ) );

	const setSendThroughWordPress = ( on ) =>
		edit( ( prev ) => ( { ...prev, send_through_wordpress: on } ) );
	const setAllowFallback = ( allow ) =>
		edit( ( prev ) => ( { ...prev, allow_fallback: allow } ) );
	const setAlertLimit = ( change ) =>
		edit( ( prev ) => ( {
			...prev,
			alert_limit: { ...prev.alert_limit, ...change },
		} ) );
	const setGroupEnabled = ( id, enabled ) =>
		edit( ( prev ) => ( {
			...prev,
			groups: { ...prev.groups, [ id ]: enabled },
		} ) );
	const setEventEnabled = ( id, enabled ) =>
		edit( ( prev ) => ( {
			...prev,
			events: {
				...prev.events,
				[ id ]: { ...prev.events[ id ], enabled },
			},
		} ) );
	const setEventParam = ( id, name, value ) =>
		edit( ( prev ) => ( {
			...prev,
			events: {
				...prev.events,
				[ id ]: {
					...prev.events[ id ],
					params: { ...prev.events[ id ].params, [ name ]: value },
				},
			},
		} ) );

	const handleSave = ( ev ) => {
		ev?.preventDefault?.();
		if ( ! ready ) {
			return;
		}
		if ( ! errors.valid ) {
			focusInvalid();
			return;
		}
		const payload = toPayload( draft, saved, schema );
		if ( ! Object.keys( payload ).length ) {
			return;
		}
		// Drop any prior test result: it was sent with the settings before this save.
		setTestState( 'idle' );
		setTestError( '' );
		updateMutation.mutate( payload, {
			// Reseed from the save's own answer too: a refusal that rolls a value
			// back returns the snapshot unchanged, which the key above would not see.
			onSuccess: ( fresh ) => setDraft( toDraft( fresh ) ),
			onError: ( err ) => {
				const params = err?.data?.params;
				if (
					params &&
					'object' === typeof params &&
					params.recipients
				) {
					setFieldErrors( {
						recipients: String( params.recipients ),
					} );
					focusInvalid();
				}
			},
		} );
	};

	// Put the draft back on what is saved.
	const handleDiscard = () => {
		setFieldErrors( {} );
		setDraft( saved );
		recipientsValueRef.current = saved.recipients;
	};

	useUnsavedForm( 'email-notifications', {
		dirty,
		saving: updateMutation.isPending,
		// An invalid value blocks the bar's save, which then opens this tab where
		// the field already says what is wrong.
		canSave: errors.valid,
		tab: SettingsTabs.NOTIFICATIONS,
		onSave: handleSave,
		onDiscard: handleDiscard,
	} );

	useEffect(
		() => () => {
			clearTimeout( testTimerRef.current );
		},
		[]
	);

	const focusRecipients = () => {
		const node = recipientsRef.current;
		if ( ! node ) {
			return;
		}
		node.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		node.querySelector( 'input' )?.focus();
	};

	const needRecipients = () => {
		setFieldErrors( ( prev ) => ( {
			...prev,
			recipients: NO_RECIPIENTS,
		} ) );
	};

	const handleSendTest = () => {
		// Nothing read means the recipient guard below would read an empty draft
		// and claim there are none, while the server holds the real list.
		if ( ! ready ) {
			return;
		}
		// Block before any network call when there is nobody to send to: no
		// account owner and no address. Read the ref (not state) so a recipient
		// committed by this same click counts. The server applies the same rule.
		if ( ! connected && ! ( recipientsValueRef.current || [] ).length ) {
			needRecipients();
			focusRecipients();
			return;
		}
		setTestError( '' );
		setTestState( 'sending' );
		testMutation.mutate( undefined, {
			onSuccess: ( data ) => {
				if ( data?.ok ) {
					setTestState( 'sent' );
					// The confirmation is transient — clear it after a beat.
					clearTimeout( testTimerRef.current );
					testTimerRef.current = setTimeout(
						() => setTestState( 'idle' ),
						2000
					);
				} else {
					setTestState( 'failed' );
					setTestError( TEST_FAILED );
				}
			},
			onError: ( err ) => {
				if ( err?.data?.status === 422 ) {
					// No recipients for a WordPress send: the hint goes under the
					// recipient input. Cleared when one is added.
					setTestState( 'idle' );
					needRecipients();
				} else {
					setTestState( 'failed' );
					setTestError( TEST_FAILED );
				}
			},
		} );
	};

	// "Trafficmind account: last email sent Nov 10, 2026, 06:41 UTC", per channel.
	const lastEmails = lastEmailLines( settings?.last_delivery, connected );

	// What the per-type limit held back in the last hour, shown under the limit.
	const held = settings?.alert_limit_status;
	const skipped = Number( held?.skipped ) || 0;
	const batched = Number( held?.batched ) || 0;
	const alertLimitStatus =
		skipped > 0 || batched > 0
			? sprintf(
					/* translators: 1: emails dropped by the limit, 2: emails put into the hourly summary */
					__( 'Last hour: %1$d skipped, %2$d sent in a summary' ),
					skipped,
					batched
			  )
			: '';

	const roleOptions = ( settings?.roles ?? [] ).map( ( role ) => ( {
		value: role.id,
		label: role.label,
	} ) );

	// One view model per group card: the catalogue's order and switches with the
	// screen's own words, and each event's inline controls bound to the draft.
	const groups = ( settings?.groups ?? [] )
		.filter( ( group ) => GROUP_VIEWS[ group.id ] )
		.map( ( group ) => {
			const groupOn = Boolean( draft.groups[ group.id ] );
			const rows = eventsOfGroup( settings, group.id )
				.filter( ( event ) => EVENT_VIEWS[ event.id ] )
				.map( ( event ) => {
					const view = EVENT_VIEWS[ event.id ];
					const state = draft.events[ event.id ] ?? event;
					// Shown inactive: it needs what `requires` names, and is not sent until then.
					const locked = false === event.available;
					return {
						id: event.id,
						Icon: view.Icon,
						title: view.title,
						description: describeEvent(
							view.description,
							Boolean( event.evaluated_at_edge ),
							settings?.protection
						),
						requirement: locked
							? REQUIREMENT_NOTES[ event.requires ] ?? ''
							: '',
						enabled: ! locked && Boolean( state.enabled ),
						// An off group greys its rows and locks their controls.
						disabled: ! ready || ! groupOn || locked,
						lead: view.lead,
						controls: ( view.controls ?? [] ).map(
							( control, index ) => ( {
								...control,
								key: control.param ?? `text-${ index }`,
								options:
									'roles' === control.kind
										? roleOptions
										: control.options,
								value: control.param
									? state.params?.[ control.param ]
									: undefined,
								error: control.param
									? errors.params[ event.id ]?.[
											control.param
									  ]
									: undefined,
								onChange: control.param
									? ( value ) =>
											setEventParam(
												event.id,
												control.param,
												value
											)
									: undefined,
							} )
						),
						onToggle: () =>
							setEventEnabled( event.id, ! state.enabled ),
					};
				} );

			return {
				id: group.id,
				title: GROUP_VIEWS[ group.id ].title,
				subtitle: GROUP_VIEWS[ group.id ].subtitle,
				enabled: groupOn,
				onToggle: () => setGroupEnabled( group.id, ! groupOn ),
				rows,
			};
		} );

	return {
		formRef,
		// False while the settings are being read *and* after a read that failed —
		// the screen gates its controls on this, not on `isLoading` alone.
		ready,
		draft,
		groups,
		recipientsRef,
		deliveryFact,
		// The non-removable owner chip ahead of the list; not counted in its 10.
		owner: connected ? { email: settings?.owner_email ?? '' } : null,
		showFallback: connected && ! draft.send_through_wordpress,
		fieldErrors: {
			...fieldErrors,
			recipients:
				fieldErrors.recipients ?? errors.recipients ?? undefined,
		},
		alertLimitError: errors.alertLimit,
		alertLimitStatus,
		dirty,
		deliveryDirty,
		setRecipients,
		validateRecipient,
		handleInvalidRecipient,
		clearRecipientsError,
		setSendThroughWordPress,
		setAllowFallback,
		setAlertLimit,
		testState,
		testError,
		lastEmails,
		handleSave,
		// Enter in a field saves, as the bar's Save does, while there is
		// something to save and no save is in flight.
		enterSaves: dirty && ! updateMutation.isPending,
		handleSendTest,
	};
};
