import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, formatDate, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { joinSentences } from 'lib/sentences';
import { useFormDirty } from 'components/UnsavedChanges';
import {
	useCspLearningQuery,
	useEndCspLearningMutation,
	useSecurityHeadersQuery,
	useStartCspLearningMutation,
	useStopCspLearningMutation,
} from '../../../hooks/useSecurityHeadersApi';
import { HeaderPolicies } from '../../../headerKinds';
import {
	DEFAULT_LEARNING_DURATION,
	LEARNING_DURATIONS,
	LearningStates,
	endsWithTime,
	hasSourceRow,
	learningState,
	sandboxBlocksCollector,
} from '../../../learning';
import { headerFormId } from '../../../securityHeaders';

// What each session length is called: a day is offered as 24 hours.
const DURATION_LABEL = {
	1: () =>
		sprintf(
			/* translators: %d: number of hours */
			_n( '%d hour', '%d hours', 24 ),
			24
		),
	7: () =>
		sprintf(
			/* translators: %d: number of days */
			_n( '%d day', '%d days', 7 ),
			7
		),
	30: () =>
		sprintf(
			/* translators: %d: number of days */
			_n( '%d day', '%d days', 30 ),
			30
		),
};

// "Nov 29, 2026": when a session of more than a day ends.
const END_DATE = { month: 'short', day: 'numeric', year: 'numeric' };

// When the running session ends: with its time of day for a one-day session.
const endText = ( status ) =>
	endsWithTime( status )
		? formatDateTimeStamp( status.ends_at, { seconds: false } )
		: formatDate( status.ends_at, END_DATE );

const purpose = () =>
	__( 'Collect the sources your pages load without blocking them' );

// What the row says under its name, by state.
const DESCRIPTION = {
	[ LearningStates.UNKNOWN ]: purpose,
	[ LearningStates.UNAVAILABLE ]: purpose,
	[ LearningStates.IDLE ]: purpose,
	[ LearningStates.RUNNING ]: ( status ) =>
		joinSentences(
			joinSentences(
				sprintf(
					/* translators: %s: the date, or date and time, learning mode ends. */
					__( 'Active until %s' ),
					endText( status )
				),
				__( 'Report-only, nothing is blocked' )
			),
			sprintf(
				/* translators: %d: how many sources learning mode has detected. */
				_n(
					'%d source detected',
					'%d sources detected',
					status.detected
				),
				status.detected
			)
		),
	[ LearningStates.FINISHED ]: ( status ) =>
		joinSentences(
			__( 'Learning finished' ),
			sprintf(
				/* translators: %d: how many detected sources wait for a decision. */
				_n(
					'%d source is waiting for review',
					'%d sources are waiting for review',
					status.pending
				),
				status.pending
			)
		),
};

// Why Start is not offered, said under the row.
const START_REASON = {
	dirty: () =>
		__(
			'Save or discard your changes to the Content Security Policy first'
		),
	empty: () => __( 'Tick at least one source directive first' ),
	sandbox: () =>
		joinSentences(
			__( 'Sandbox stops learning mode' ),
			__(
				'Tick Scripts and Same origin under sandbox until learning ends, or untick sandbox, first'
			)
		),
	none: () => null,
};

// Why a running session collects nothing, said under the row: a save after
// Start left the policy in a state Start refuses.
const NOTHING_COLLECTED = {
	empty: () =>
		__(
			'Learning mode collects nothing while no source directive is ticked'
		),
	sandbox: () =>
		joinSentences(
			__( 'Learning mode collects nothing while sandbox blocks scripts' ),
			__(
				'Tick Scripts and Same origin under sandbox until learning ends, or untick sandbox'
			)
		),
	none: () => null,
};

// What in the saved CSP policy stops the collector, in the order the server
// checks it at Start: no ticked, valid source row, then the enforced sandbox.
const policyBlocker = ( csp ) => {
	if ( ! hasSourceRow( csp ) ) {
		return 'empty';
	}
	return sandboxBlocksCollector( csp ) ? 'sandbox' : 'none';
};

// Which `START_REASON` holds Start back: the CSP form's edit first, then the
// saved policy.
const startBlocker = ( dirty, csp ) =>
	dirty ? 'dirty' : policyBlocker( csp );

/**
 * The learning mode row at the top of the CSP card: the session's state, its
 * length and Start while none runs, Review sources with Stop while one runs,
 * Review sources with Done once it ended, and the "Detected sources" panel.
 *
 * Start waits while the CSP form holds an edit (the session learns the saved
 * policy), while no source row is ticked, or while the card's enforced sandbox
 * would stop the collector, and asks first while the card is on,
 * since source directives are then reported instead of enforced. A running
 * session whose saved policy breaks either of the last two after Start says
 * that it collects nothing. Done asks first while sources still wait for
 * review, since it removes them.
 *
 * @param {Object}  props
 * @param {boolean} props.active whether the Security headers tab is open
 */
export const useLearningModeRow = ( { active } ) => {
	const statusQuery = useCspLearningQuery( { active } );
	const policiesQuery = useSecurityHeadersQuery();
	const dirty = useFormDirty( headerFormId( HeaderPolicies.CSP ) );
	const start = useStartCspLearningMutation();
	const stop = useStopCspLearningMutation();
	const end = useEndCspLearningMutation();
	const [ days, setDays ] = useState( DEFAULT_LEARNING_DURATION );
	const [ confirming, setConfirming ] = useState( null );
	const [ reviewing, setReviewing ] = useState( false );

	const state = learningState( statusQuery, policiesQuery );
	const status = statusQuery.data;
	const csp = policiesQuery.data?.[ HeaderPolicies.CSP ];
	const busy = start.isPending || stop.isPending || end.isPending;

	const reasonKey = startBlocker( dirty, csp );

	// The buttons change with the state: after a write that succeeded, the
	// focus stays in the row's actions, on the first one the new state offers,
	// when it was on a button that left. The flag is set only on success (the
	// answer's state is written before) and spent on the next state, so a
	// failed write leaves a later poll nothing to take the focus with.
	const actionsRef = useRef( null );
	const acted = useRef( false );
	useEffect( () => {
		const actions = actionsRef.current;
		if ( ! acted.current || ! actions ) {
			return;
		}
		acted.current = false;
		const focused = actions.ownerDocument.activeElement;
		if ( focused && actions.contains( focused ) ) {
			return;
		}
		actions.querySelector( 'button:not(:disabled)' )?.focus();
	}, [ state ] );

	const run = ( mutation, variables ) =>
		mutation.mutate( variables, {
			onSuccess: () => {
				acted.current = true;
			},
			onSettled: () => setConfirming( null ),
		} );

	return {
		state,
		description: DESCRIPTION[ state ]( status ),
		unreachable:
			LearningStates.RUNNING === state &&
			'unreachable' === status?.collector,
		nothingCollected:
			LearningStates.RUNNING === state
				? NOTHING_COLLECTED[ policyBlocker( csp ) ]()
				: null,
		durations: LEARNING_DURATIONS.map( ( value ) => ( {
			value,
			label: DURATION_LABEL[ value ](),
		} ) ),
		// No length is shown before the state is known.
		days: LearningStates.IDLE === state ? days : undefined,
		setDays,
		startReason:
			LearningStates.IDLE === state ? START_REASON[ reasonKey ]() : null,
		canStart:
			LearningStates.IDLE === state && 'none' === reasonKey && ! busy,
		busy,
		starting: start.isPending,
		stopping: stop.isPending,
		ending: end.isPending,
		actionsRef,
		onStart: () => {
			if ( csp?.enabled ) {
				setConfirming( 'start' );
				return;
			}
			run( start, days );
		},
		onStop: () => run( stop ),
		onDone: () => {
			if ( ( status?.pending ?? 0 ) > 0 ) {
				setConfirming( 'done' );
				return;
			}
			run( end );
		},
		confirming,
		doneQuestion: sprintf(
			/* translators: %d: how many detected sources were not reviewed. */
			_n(
				'%d source has not been reviewed and will be removed',
				'%d sources have not been reviewed and will be removed',
				status?.pending ?? 0
			),
			status?.pending ?? 0
		),
		onConfirmStart: () => run( start, days ),
		onConfirmDone: () => run( end ),
		onCancelConfirm: () => setConfirming( null ),
		reviewing,
		onReview: () => setReviewing( true ),
		onCloseReview: () => setReviewing( false ),
	};
};
