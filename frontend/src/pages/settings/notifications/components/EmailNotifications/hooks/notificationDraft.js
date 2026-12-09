import { __, sprintf } from 'lib/i18n';

/**
 * The editable draft of the Email notifications tab and the pure rules around it,
 * kept out of the business hook so each decision is testable without rendering:
 * what the draft is made of, whether it differs from what is saved, what is wrong
 * with it, and the partial `PUT /notification-settings` a save sends.
 *
 * The draft mirrors the answer: the recipients and the alert limit as they are, and the catalogue as
 * `groups: { id: bool }` and `events: { id: { enabled, params } }`. Parameter
 * bounds and options come from the answer's `schema` (`EventCatalogue::param_schema()`),
 * never from this file, so the screen follows the backend's closed list.
 */

// `NotificationSettingsService::ALERT_LIMIT_MIN` / `ALERT_LIMIT_MAX`; the answer
// does not carry them.
export const ALERT_LIMIT_MIN = 1;
export const ALERT_LIMIT_MAX = 1000;

/* translators: 1: lowest number, 2: highest number */
const NUMBER_RANGE = __( 'Enter a number from %1$d to %2$d.' );
const RECIPIENTS_INVALID = __( 'Enter valid email addresses' );
const ROLE_REQUIRED = __( 'Select at least one role.' );

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

export const isValidEmail = ( value ) =>
	EMAIL_RE.test( String( value ).trim() );

// A whole number typed into a field arrives as a string; anything else is left
// as typed so validation can name it.
const toInteger = ( value ) =>
	/^\d+$/.test( String( value ).trim() )
		? parseInt( String( value ).trim(), 10 )
		: value;

const sortedRoles = ( value ) =>
	Array.isArray( value ) ? [ ...value ].sort() : value;

/**
 * One event's parameters in comparable form: only the parameters the schema
 * declares, a missing one at its default, integers as numbers, roles in a
 * stable order.
 *
 * @param {?Object} params The event's parameters.
 * @param {?Object} schema `{ name: { type, default, … } }` for the event.
 * @return {Object} The normalised parameters.
 */
export const normalizeParams = ( params, schema ) => {
	const out = {};
	Object.keys( schema ?? {} ).forEach( ( name ) => {
		const def = schema[ name ];
		const value = params && name in params ? params[ name ] : def.default;
		if ( 'int' === def.type ) {
			out[ name ] = toInteger( value );
		} else if ( 'role_list' === def.type ) {
			out[ name ] = sortedRoles( value );
		} else {
			out[ name ] = value;
		}
	} );
	return out;
};

/**
 * The draft a snapshot starts from.
 *
 * @param {?Object} settings The `/notification-settings` answer.
 * @return {Object} The draft.
 */
export const toDraft = ( settings ) => {
	const draft = {
		// The whole saved list: the unverified addresses stay on it, marked.
		recipients: settings?.recipients ?? [],
		alert_limit: {
			enabled: Boolean( settings?.alert_limit?.enabled ),
			per_hour: settings?.alert_limit?.per_hour ?? 10,
		},
		groups: {},
		events: {},
	};
	( settings?.groups ?? [] ).forEach( ( group ) => {
		draft.groups[ group.id ] = Boolean( group.enabled );
	} );
	( settings?.events ?? [] ).forEach( ( event ) => {
		draft.events[ event.id ] = {
			enabled: Boolean( event.enabled ),
			// Held as the server sent them: the order of a role list is the
			// administrator's, and only the comparison sorts it.
			params: { ...( event.params ?? {} ) },
		};
	} );
	return draft;
};

const emailKeys = ( list ) =>
	new Set( list.map( ( email ) => String( email ).toLowerCase() ) );

/**
 * The draft's recipients moved onto a newer saved list, compared without letter
 * case. The result is the newer list in its order and spelling, without the
 * addresses the draft removed from the list it was edited against, followed by
 * the addresses only the draft holds, in the draft's order. An address counts
 * as the draft's own only when the earlier saved list did not hold it, so an
 * address another administrator removed meanwhile does not come back.
 *
 * @param {Array<string>} fresh       The newer saved list.
 * @param {Array<string>} savedBefore The saved list the draft was edited against.
 * @param {Array<string>} draft       The draft's recipients.
 * @return {Array<string>} The rebased recipients; `fresh` itself when the draft adds or removes nothing.
 */
export const rebaseRecipients = ( fresh, savedBefore, draft ) => {
	const freshList = fresh ?? [];
	const draftList = draft ?? [];
	const before = emailKeys( savedBefore ?? [] );
	const inDraft = emailKeys( draftList );
	const inFresh = emailKeys( freshList );

	const kept = freshList.filter( ( email ) => {
		const key = String( email ).toLowerCase();
		return ! before.has( key ) || inDraft.has( key );
	} );

	const seen = new Set();
	const added = draftList.filter( ( email ) => {
		const key = String( email ).toLowerCase();
		if ( before.has( key ) || inFresh.has( key ) || seen.has( key ) ) {
			return false;
		}
		seen.add( key );
		return true;
	} );

	if ( kept.length === freshList.length && ! added.length ) {
		return freshList;
	}
	return [ ...kept, ...added ];
};

const sameDelivery = ( a, b ) =>
	JSON.stringify( a.recipients ) === JSON.stringify( b.recipients );

/**
 * Whether the recipients differ from what is saved — what a test send reads,
 * since it is sent to the saved recipients.
 *
 * @param {Object} draft The draft.
 * @param {Object} saved The snapshot's draft ({@see toDraft}).
 * @return {boolean} True when the test would not use what is on screen.
 */
export const isDeliveryDirty = ( draft, saved ) =>
	! sameDelivery( draft, saved );

const sameAlertLimit = ( a, b ) =>
	a.alert_limit.enabled === b.alert_limit.enabled &&
	toInteger( a.alert_limit.per_hour ) === toInteger( b.alert_limit.per_hour );

const sameParams = ( a, b, schema ) =>
	JSON.stringify( normalizeParams( a, schema ) ) ===
	JSON.stringify( normalizeParams( b, schema ) );

/**
 * Whether the draft differs from what is saved.
 *
 * @param {Object} draft  The draft.
 * @param {Object} saved  The snapshot's draft ({@see toDraft}).
 * @param {Object} schema The answer's `schema`, per event id.
 * @return {boolean} True when a save would change something.
 */
export const isDirty = ( draft, saved, schema ) =>
	! sameDelivery( draft, saved ) ||
	! sameAlertLimit( draft, saved ) ||
	Object.keys( saved.groups ).some(
		( id ) => draft.groups[ id ] !== saved.groups[ id ]
	) ||
	Object.keys( saved.events ).some(
		( id ) =>
			draft.events[ id ]?.enabled !== saved.events[ id ].enabled ||
			! sameParams(
				draft.events[ id ]?.params,
				saved.events[ id ].params,
				schema?.[ id ]
			)
	);

/**
 * What is wrong with the draft, by field. Parameter bounds are the schema's;
 * the server refuses the same values, this only says so before the request.
 *
 * @param {Object} draft  The draft.
 * @param {Object} schema The answer's `schema`, per event id.
 * @return {{recipients: ?string, alertLimit: ?string, params: Object, valid: boolean}} Messages
 */
export const validateDraft = ( draft, schema ) => {
	const errors = { recipients: null, alertLimit: null, params: {} };

	if ( draft.recipients.some( ( email ) => ! isValidEmail( email ) ) ) {
		errors.recipients = RECIPIENTS_INVALID;
	}

	const perHour = toInteger( draft.alert_limit.per_hour );
	if (
		! Number.isInteger( perHour ) ||
		perHour < ALERT_LIMIT_MIN ||
		perHour > ALERT_LIMIT_MAX
	) {
		errors.alertLimit = sprintf(
			NUMBER_RANGE,
			ALERT_LIMIT_MIN,
			ALERT_LIMIT_MAX
		);
	}

	Object.keys( draft.events ).forEach( ( id ) => {
		const eventSchema = schema?.[ id ] ?? {};
		const params = normalizeParams(
			draft.events[ id ].params,
			eventSchema
		);
		Object.keys( eventSchema ).forEach( ( name ) => {
			const def = eventSchema[ name ];
			let message = null;
			if ( 'int' === def.type ) {
				if (
					! Number.isInteger( params[ name ] ) ||
					params[ name ] < def.min ||
					params[ name ] > def.max
				) {
					message = sprintf( NUMBER_RANGE, def.min, def.max );
				}
			} else if (
				'role_list' === def.type &&
				( ! Array.isArray( params[ name ] ) || ! params[ name ].length )
			) {
				message = ROLE_REQUIRED;
			}
			if ( message ) {
				errors.params[ id ] = {
					...errors.params[ id ],
					[ name ]: message,
				};
			}
		} );
	} );

	return {
		...errors,
		valid:
			! errors.recipients &&
			! errors.alertLimit &&
			0 === Object.keys( errors.params ).length,
	};
};

/**
 * The partial `PUT /notification-settings` body for a save: only the delivery
 * fields, the group switches and the events that differ from the snapshot, so a
 * save never rewrites what another administrator changed meanwhile.
 *
 * @param {Object} draft  The draft.
 * @param {Object} saved  The snapshot's draft ({@see toDraft}).
 * @param {Object} schema The answer's `schema`, per event id.
 * @return {Object} The request body; empty when nothing changed.
 */
export const toPayload = ( draft, saved, schema ) => {
	const payload = {};

	if (
		JSON.stringify( draft.recipients ) !==
		JSON.stringify( saved.recipients )
	) {
		payload.recipients = draft.recipients;
	}
	if ( ! sameAlertLimit( draft, saved ) ) {
		payload.alert_limit = {
			enabled: draft.alert_limit.enabled,
			per_hour: toInteger( draft.alert_limit.per_hour ),
		};
	}

	const groups = Object.keys( saved.groups )
		.filter( ( id ) => draft.groups[ id ] !== saved.groups[ id ] )
		.map( ( id ) => ( { id, enabled: draft.groups[ id ] } ) );
	if ( groups.length ) {
		payload.groups = groups;
	}

	const events = [];
	Object.keys( saved.events ).forEach( ( id ) => {
		const change = { id };
		if ( draft.events[ id ]?.enabled !== saved.events[ id ].enabled ) {
			change.enabled = draft.events[ id ].enabled;
		}
		if (
			! sameParams(
				draft.events[ id ]?.params,
				saved.events[ id ].params,
				schema?.[ id ]
			)
		) {
			change.params = normalizeParams(
				draft.events[ id ].params,
				schema?.[ id ]
			);
		}
		if ( Object.keys( change ).length > 1 ) {
			events.push( change );
		}
	} );
	if ( events.length ) {
		payload.events = events;
	}

	return payload;
};

/**
 * Where one event's catalogue entry sits: the events of a group in the answer's
 * order, for a screen that draws group by group.
 *
 * @param {?Object} settings The `/notification-settings` answer.
 * @param {string}  groupId  A group id.
 * @return {Array<Object>} The group's events, `{ id, group, enabled, params }`.
 */
export const eventsOfGroup = ( settings, groupId ) =>
	( settings?.events ?? [] ).filter( ( event ) => groupId === event.group );
