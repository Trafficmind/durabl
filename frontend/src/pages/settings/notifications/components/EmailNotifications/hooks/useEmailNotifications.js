import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { fieldError } from 'lib/fieldError';
import { errorMessage } from 'lib/apiError';
import {
	awaitsVerification,
	verifiedRecipients,
} from 'lib/notificationDelivery';
import { notificationsReady } from './emailNotificationsGate';
import {
	isDeliveryDirty,
	isDirty,
	isValidEmail,
	rebaseRecipients,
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

const CODE_INVALID = __( 'This code is invalid or has expired' );
const RECIPIENT_DELETE_INCOMPLETE = 'notification_recipient_delete_incomplete';
// The saved list is full and does not hold the address: it could not be added.
const RECIPIENT_LIMIT = 'notification_recipient_limit';
// A code for the address went out moments ago, or is being sent: the earlier
// code may still work, but nothing guarantees it.
const RECIPIENT_COOLDOWN = 'notification_recipient_cooldown';
const DEFAULT_CODE_EXPIRY = 15 * 60;
const RESEND_AFTER = 60;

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
	service: __( 'Trafficmind' ),
	wordpress: __( 'WordPress' ),
};

// The marker and action of a saved address that waits for verification.
const NEEDS_VERIFICATION = __( 'Needs verification' );
const VERIFY = __( 'Verify' );

/**
 * One line per channel of the last delivery: the Trafficmind channel only while
 * the account owner is mailed through it (an older entry would name an owner
 * that is gone, or that a possible copy of the site does not reach), the
 * WordPress one not while every address goes through Trafficmind (an older
 * entry would name a channel the site no longer uses).
 *
 * @param {?Object} last            The answer's `last_delivery`, `{ service, wordpress }`.
 * @param {boolean} ownerReached    The answer's `owner_delivery`.
 * @param {boolean} serviceDelivery The answer's `service_delivery`.
 * @return {string[]} The lines, Trafficmind first.
 */
export const lastEmailLines = ( last, ownerReached, serviceDelivery = false ) =>
	[ 'service', 'wordpress' ]
		.filter( ( channel ) => ownerReached || 'service' !== channel )
		.filter( ( channel ) => ! serviceDelivery || 'wordpress' !== channel )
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
	const {
		query,
		updateMutation,
		testMutation,
		requestRecipientMutation,
		verifyRecipientMutation,
		cancelRecipientMutation,
	} = useNotificationSettingsApi();
	const settings = query.data;

	// No edit before the settings are read: on a failed GET the draft would sit at
	// its defaults, and one Save would write an empty recipient list over the
	// installation's real one. The predicate is pure and tested next door.
	const ready = notificationsReady( { data: settings } );
	const schema = useMemo( () => settings?.schema ?? {}, [ settings ] );

	const saved = useMemo( () => toDraft( settings ), [ settings ] );
	const savedRef = useRef( saved );
	savedRef.current = saved;
	// The snapshot the draft was last rebased on: an address the draft lacks
	// that this list holds is a removal not saved yet, which a newer snapshot
	// must not bring back.
	const prevSavedRef = useRef( saved );
	// What the draft reseeds on: the snapshot's own content, so a refetch that
	// brings nothing new (a test send refreshes `last_delivery`) leaves an edit
	// in flight alone.
	const snapshotKey = JSON.stringify( saved );

	const [ draft, setDraft ] = useState( saved );
	const [ fieldErrors, setFieldErrors ] = useState( {} );
	const [ testState, setTestState ] = useState( 'idle' );
	const [ testError, setTestError ] = useState( '' );
	const [ verificationEmail, setVerificationEmail ] = useState( '' );
	const [ verificationOpen, setVerificationOpen ] = useState( false );
	const [ verificationCode, setVerificationCode ] = useState( '' );
	const [ verificationResetKey, setVerificationResetKey ] = useState( 0 );
	// Seconds until the code expires; null when this request sent no code (a
	// cooldown), so its expiry is unknown.
	const [ codeExpiry, setCodeExpiry ] = useState( DEFAULT_CODE_EXPIRY );
	const [ resendTimer, setResendTimer ] = useState( 0 );
	const [ resent, setResent ] = useState( false );
	const testTimerRef = useRef( null );
	const recipientsRef = useRef( null );
	// Mirror of the committed recipients, kept current synchronously so the
	// Send test guard reads the just-committed value even when the commit comes
	// from the input blur fired by the same click (state would be stale).
	const recipientsValueRef = useRef( saved.recipients );
	// A verified recipient saves ahead of the rest of the form. Its fresh
	// snapshot must not discard unrelated edits still sitting in the draft.
	const recipientSaveRef = useRef( false );
	const verificationOperationRef = useRef( 0 );
	// The withdrawal of a closed dialog's address still in flight, else null. A
	// new code request waits for it: a deletion that lands after the new code
	// would remove the record that code belongs to.
	const withdrawalRef = useRef( null );

	useEffect( () => {
		const fresh = savedRef.current;
		const before = prevSavedRef.current.recipients;
		// A recipient save keeps the rest of the draft; any other new snapshot
		// replaces it. The recipients are rebased either way, so an unsaved
		// removal or address survives.
		const keepEdits = recipientSaveRef.current;
		recipientSaveRef.current = false;
		setDraft( ( current ) => {
			const recipients = rebaseRecipients(
				fresh.recipients,
				before,
				current.recipients
			);
			recipientsValueRef.current = recipients;
			const next = keepEdits ? current : fresh;
			return recipients === next.recipients
				? next
				: { ...next, recipients };
		} );
		prevSavedRef.current = savedRef.current;
	}, [ snapshotKey ] );

	useEffect( () => {
		if ( resendTimer <= 0 ) {
			return undefined;
		}
		const timeout = setTimeout( () => {
			setResendTimer( ( current ) => Math.max( 0, current - 1 ) );
		}, 1000 );
		return () => clearTimeout( timeout );
	}, [ resendTimer ] );

	const errors = useMemo(
		() => validateDraft( draft, schema ),
		[ draft, schema ]
	);
	const dirty = ready && isDirty( draft, saved, schema );
	// A test send goes through the saved recipients and switches, not the draft's.
	const deliveryDirty = ready && isDeliveryDirty( draft, saved );

	// The account owner has its own chip only while the service mails it: a
	// connected site that may be a copy reaches the verified addresses alone.
	const ownerReached = Boolean( settings?.owner_delivery );
	// Saved addresses that receive nothing until they are verified again.
	const unverified = useMemo(
		() => awaitsVerification( settings?.unverified_recipients ),
		[ settings ]
	);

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

	const verificationBusy =
		requestRecipientMutation.isPending ||
		verifyRecipientMutation.isPending ||
		updateMutation.isPending;

	const resetVerification = () => {
		verificationOperationRef.current += 1;
		setVerificationEmail( '' );
		setVerificationOpen( false );
		setVerificationCode( '' );
		setCodeExpiry( DEFAULT_CODE_EXPIRY );
		setResendTimer( 0 );
		setResent( false );
		requestRecipientMutation.reset();
		verifyRecipientMutation.reset();
	};

	// Best effort: deletes the pending record of an address the saved list does
	// not hold, so it does not count toward the service's recipient limit until
	// its code lapses. A failure changes nothing on screen.
	const withdrawUnsaved = ( email ) => {
		const withdrawal = cancelRecipientMutation
			.mutateAsync( { email } )
			.catch( () => {} )
			.then( () => {
				if ( withdrawalRef.current === withdrawal ) {
					withdrawalRef.current = null;
				}
			} );
		withdrawalRef.current = withdrawal;
	};

	// Closing the code dialog (Cancel, the ✕, Escape) withdraws an address that
	// was never saved; a saved one keeps its record and its chip.
	const closeVerification = () => {
		if ( verificationBusy ) {
			return;
		}
		if (
			verificationOpen &&
			verificationEmail &&
			! isSaved( verificationEmail )
		) {
			withdrawUnsaved( verificationEmail );
		}
		resetVerification();
	};

	// Re-reads the saved list and keeps the draft's other fields on the answer.
	// A re-read that brings the same snapshot runs no snapshot effect, so the
	// flag is cleared here: left set, it would make a later, unrelated snapshot
	// keep stale fields. The marker identifies this re-read's flag, so a flag set
	// since by a verification is left alone.
	const reconcileSavedRecipients = () => {
		const marker = {};
		recipientSaveRef.current = marker;
		query.refetch().then( ( result ) => {
			if (
				marker === recipientSaveRef.current &&
				JSON.stringify( toDraft( result?.data ) ) ===
					JSON.stringify( savedRef.current )
			) {
				recipientSaveRef.current = false;
			}
		} );
	};

	// The saved spelling of an address on the saved list, compared without
	// letter case; undefined when the list does not hold it.
	const savedSpelling = ( email ) =>
		savedRef.current.recipients.find(
			( recipient ) => recipient.toLowerCase() === email.toLowerCase()
		);

	// Whether an address is on the saved list, compared without letter case.
	const isSaved = ( email ) => undefined !== savedSpelling( email );

	const applyVerifiedSettings = ( fresh, wasSaved ) => {
		if ( wasSaved ) {
			// A saved address that was waiting for verification only loses its
			// marker: the saved list is the same, so the draft's own recipients
			// (an unsaved removal among them) stay as they are, as after a code
			// request the panel answers with `verified`.
			resetVerification();
			return;
		}
		const freshDraft = toDraft( fresh );
		// Rebased on the snapshot the draft was edited against; the snapshot
		// effect rebases on the same one, so it leaves this result as it is.
		const before = prevSavedRef.current.recipients;
		recipientSaveRef.current = JSON.stringify( freshDraft ) !== snapshotKey;
		setDraft( ( existing ) => {
			const recipients = rebaseRecipients(
				freshDraft.recipients,
				before,
				existing.recipients
			);
			recipientsValueRef.current = recipients;
			return { ...existing, recipients };
		} );
		resetVerification();
	};

	// The saved list is full: no chip, since the address cannot join the list
	// until a saved one is removed, and the refusal shows under the field. The
	// list on screen may be older than the one refused, so it is read again and
	// the draft's recipients are rebased on it; the draft's other fields stay.
	const showRecipientLimit = ( error ) => {
		reconcileSavedRecipients();
		setFieldErrors( ( prev ) => ( {
			...prev,
			recipients: String(
				error?.data?.params?.recipients || errorMessage( error )
			),
		} ) );
		focusInvalid();
	};

	// A code for the address went out moments ago, or another request is
	// sending one: open the code dialog for it with no chip. The earlier code
	// usually still works but may not (used, or the address removed); a refused
	// code shows at the boxes and "Resend" opens after the timer. The refusal
	// text stays off the code fields, and nothing says when the code expires.
	const openCodeAfterCooldown = ( error ) => {
		requestRecipientMutation.reset();
		verifyRecipientMutation.reset();
		clearRecipientsError();
		setVerificationCode( '' );
		setVerificationResetKey( ( current ) => current + 1 );
		setResent( false );
		setResendTimer( Number( error?.data?.retry_after ) || RESEND_AFTER );
		setCodeExpiry( null );
		setVerificationOpen( true );
	};

	const requestCode = ( email, resend = false ) => {
		if ( verificationBusy ) {
			return;
		}
		const operation = ++verificationOperationRef.current;
		setVerificationEmail( email );
		setResent( false );
		const send = () =>
			requestRecipientMutation.mutate(
				{ email },
				{
					onSuccess: ( answer ) => {
						if ( operation !== verificationOperationRef.current ) {
							return;
						}
						if ( answer.verified ) {
							// The panel already holds the address as verified: a new one
							// joins the saved list, a saved one only loses its marker.
							// Either way the re-read keeps the draft's other fields.
							reconcileSavedRecipients();
							resetVerification();
							return;
						}
						setVerificationEmail( answer.email );
						setVerificationCode( '' );
						setVerificationResetKey( ( current ) => current + 1 );
						setCodeExpiry(
							Number( answer.expires_in ) || DEFAULT_CODE_EXPIRY
						);
						setResendTimer( RESEND_AFTER );
						setResent( resend );
						verifyRecipientMutation.reset();
						setVerificationOpen( true );
					},
					onError: ( error ) => {
						if ( operation !== verificationOperationRef.current ) {
							return;
						}
						setResendTimer(
							Number( error?.data?.retry_after ) || 0
						);
						if ( resend ) {
							setVerificationOpen( true );
							return;
						}
						// Branch on the code, never on the 429 status: a key still
						// registering answers 429 too, and is a refusal like any other.
						if ( RECIPIENT_COOLDOWN === error?.code ) {
							openCodeAfterCooldown( error );
							return;
						}
						setVerificationOpen( false );
						if ( RECIPIENT_LIMIT === error?.code ) {
							showRecipientLimit( error );
							return;
						}
						const current = recipientsValueRef.current || [];
						if (
							! current.some(
								( recipient ) =>
									recipient.toLowerCase() ===
									email.toLowerCase()
							)
						) {
							setRecipients( [ ...current, email ] );
						}
						setFieldErrors( ( prev ) => ( {
							...prev,
							recipients: errorMessage( error ),
						} ) );
					},
				}
			);
		if ( ! withdrawalRef.current ) {
			send();
			return;
		}
		withdrawalRef.current.then( () => {
			if ( operation === verificationOperationRef.current ) {
				send();
			}
		} );
	};

	const handleRecipientsChange = ( list ) => {
		if ( ! ready ) {
			return;
		}
		const added = list.find(
			( email ) =>
				! draft.recipients.some(
					( recipient ) =>
						recipient.toLowerCase() === email.toLowerCase()
				)
		);
		if ( ! added ) {
			if ( list.length <= draft.recipients.length ) {
				setRecipients( list );
			}
			return;
		}
		// A saved address removed without saving and typed again goes back on
		// the draft as it is saved, with no code: a re-read would bring the same
		// list and the chip would vanish. A marked one keeps its "Verify" action.
		const savedAddress = savedSpelling( added );
		if ( savedAddress ) {
			setRecipients(
				list.map( ( email ) =>
					email === added ? savedAddress : email
				)
			);
			return;
		}
		requestCode( added );
	};

	const verifyCode = ( event ) => {
		event?.preventDefault();
		if ( verificationBusy || 6 !== verificationCode.length ) {
			return;
		}
		const operation = ++verificationOperationRef.current;
		// Read before the answer reseeds the snapshot.
		const wasSaved = isSaved( verificationEmail );
		setResent( false );
		recipientSaveRef.current = ! wasSaved;
		verifyRecipientMutation.mutate(
			{ email: verificationEmail, code: verificationCode },
			{
				onSuccess: ( answer ) => {
					if ( operation !== verificationOperationRef.current ) {
						recipientSaveRef.current = false;
						return;
					}
					if ( Array.isArray( answer.recipients ) ) {
						applyVerifiedSettings( answer, wasSaved );
					}
				},
				onError: ( error ) => {
					recipientSaveRef.current = false;
					if ( operation !== verificationOperationRef.current ) {
						return;
					}
					if ( RECIPIENT_LIMIT === error?.code ) {
						// A code cannot fix a full list: close the dialog.
						resetVerification();
						showRecipientLimit( error );
					}
				},
			}
		);
	};

	// "Verify" on a marked chip: the same code request as a new address. A
	// chip only the draft holds (its code request was refused) gets the action
	// alone, with no "Needs verification" hint.
	const recipientNote = ( email ) => {
		const onAction = () => requestCode( email );
		if ( unverified( email ) ) {
			return { hint: NEEDS_VERIFICATION, actionLabel: VERIFY, onAction };
		}
		if ( ! isSaved( email ) ) {
			return { actionLabel: VERIFY, onAction };
		}
		return null;
	};

	const setAlertLimit = ( change ) =>
		edit( ( prev ) => ( {
			...prev,
			alert_limit: { ...prev.alert_limit, ...change },
		} ) );
	// An alert limit left empty — cleared, or emptied by a browser extension
	// filling it with what is no number — takes the saved one back on blur, so
	// the draft keeps no edit nobody meant to save.
	const restoreEmptyAlertLimit = () =>
		edit( ( prev ) =>
			'' === String( prev.alert_limit.per_hour ).trim()
				? {
						...prev,
						alert_limit: {
							...prev.alert_limit,
							per_hour: savedRef.current.alert_limit.per_hour,
						},
				  }
				: prev
		);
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
		if ( ! ready || verificationBusy ) {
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
				if ( RECIPIENT_DELETE_INCOMPLETE === err?.code ) {
					reconcileSavedRecipients();
					return;
				}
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
		recipientSaveRef.current = false;
		setFieldErrors( {} );
		setDraft( saved );
		recipientsValueRef.current = saved.recipients;
		resetVerification();
	};

	useUnsavedForm( 'email-notifications', {
		dirty,
		saving: verificationBusy,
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
		// account owner the service mails and no verified address. Read the ref
		// (not state) so a recipient committed by this same click counts. The
		// server applies the same rule.
		if (
			! ownerReached &&
			! verifiedRecipients(
				recipientsValueRef.current,
				settings?.unverified_recipients
			).length
		) {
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

	// Both texts are translated unconditionally and a key picks one (see
	// LAST_EMAIL): after a cooldown the code's expiry is unknown.
	const expiryMinutes = Math.max( 1, Math.ceil( ( codeExpiry || 0 ) / 60 ) );
	const expiryTexts = {
		known: sprintf(
			/* translators: %d: minutes until the verification code expires. */
			_n(
				'The code expires in %d minute. Didn’t get it?',
				'The code expires in %d minutes. Didn’t get it?',
				expiryMinutes
			),
			expiryMinutes
		),
		unknown: __( 'Didn’t get it?' ),
	};

	// "Trafficmind account: last email sent Nov 10, 2026, 06:41 UTC", per channel.
	const lastEmails = lastEmailLines(
		settings?.last_delivery,
		ownerReached,
		Boolean( settings?.service_delivery )
	);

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
		// The non-removable owner chip ahead of the list; not counted in its 10.
		owner: ownerReached ? { email: settings?.owner_email ?? '' } : null,
		recipientNote,
		fieldErrors: {
			...fieldErrors,
			recipients:
				fieldErrors.recipients ?? errors.recipients ?? undefined,
		},
		alertLimitError: errors.alertLimit,
		alertLimitStatus,
		dirty,
		deliveryDirty,
		setRecipients: handleRecipientsChange,
		recipientVerification: {
			open: verificationOpen,
			email: verificationEmail,
			code: verificationCode,
			resetKey: verificationResetKey,
			setCode: ( value ) => {
				setVerificationCode( value );
				if ( verifyRecipientMutation.error ) {
					verifyRecipientMutation.reset();
				}
			},
			close: closeVerification,
			verify: verifyCode,
			resend: () => requestCode( verificationEmail, true ),
			sending: requestRecipientMutation.isPending,
			verifying: verifyRecipientMutation.isPending,
			canVerify: 6 === verificationCode.length && ! verificationBusy,
			canResend: 0 === resendTimer && ! verificationBusy,
			resendLabel:
				resendTimer > 0
					? sprintf(
							/* translators: %s: seconds until another code can be requested. */
							_n(
								'Resend code in %s second',
								'Resend code in %s seconds',
								resendTimer
							),
							resendTimer
					  )
					: __( 'Resend code' ),
			expiryText:
				expiryTexts[ null === codeExpiry ? 'unknown' : 'known' ],
			codeError:
				fieldError(
					verifyRecipientMutation.error,
					'invalid_code',
					CODE_INVALID
				) || errorMessage( requestRecipientMutation.error ),
			resentNote: resent
				? __( 'We sent a new code to your email' )
				: null,
		},
		validateRecipient,
		handleInvalidRecipient,
		clearRecipientsError,
		setAlertLimit,
		restoreEmptyAlertLimit,
		testState,
		testError,
		lastEmails,
		handleSave,
		// Enter in a field saves, as the bar's Save does, while there is
		// something to save and no verification operation or save is in flight.
		enterSaves: dirty && ! verificationBusy,
		handleSendTest,
	};
};
