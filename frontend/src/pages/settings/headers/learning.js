/**
 * CSP (Content Security Policy) learning mode on Settings → Security headers:
 * the decisions behind the learning mode row and the "Detected sources" panel,
 * pure so they are tested without rendering. The server decides every
 * transition and every source's status (`Hardening\CspLearning`); these only
 * read its answers.
 */
import { __, sprintf } from 'lib/i18n';
import { FieldKinds, HeaderPolicies } from './headerKinds';
import { CSP_FIELDS, EMBEDDING_DOMAINS_KEY } from './policies/csp';
import { fieldError } from './securityHeaders';

// How long a session runs, in days, the default second — the server's
// `CspLearning::DURATIONS` and `DEFAULT_DURATION`, pinned by `CspLearningTest`.
export const LEARNING_DURATIONS = [ 1, 7, 30 ];
export const DEFAULT_LEARNING_DURATION = 7;

// The most pages a source keeps (`CspLearning::MAX_PAGES_PER_SOURCE`), pinned
// by `CspLearningTest`: a source at it may have been seen on more.
export const PAGES_LIMIT = 100;

// How often a running session's status and its sources are read again.
export const LEARNING_POLL_MS = 30000;

// What the learning mode row shows: `unknown` until the status and the
// policies are read, `unavailable` while either read failed, otherwise the
// session's own state.
export const LearningStates = {
	UNKNOWN: 'unknown',
	UNAVAILABLE: 'unavailable',
	IDLE: 'idle',
	RUNNING: 'running',
	FINISHED: 'finished',
};

// A detected source's review status, also the panel's tabs in their order.
export const SourceStatuses = {
	PENDING: 'pending',
	ALLOWED: 'allowed',
	DISMISSED: 'dismissed',
};

export const SOURCE_TABS = [
	SourceStatuses.PENDING,
	SourceStatuses.ALLOWED,
	SourceStatuses.DISMISSED,
];

export const SourceActions = {
	ALLOW: 'allow',
	DISMISS: 'dismiss',
};

// The actions a source offers, in the order they are drawn.
export const STATUS_ACTIONS = {
	[ SourceStatuses.PENDING ]: [ SourceActions.DISMISS, SourceActions.ALLOW ],
	[ SourceStatuses.DISMISSED ]: [ SourceActions.ALLOW ],
	[ SourceStatuses.ALLOWED ]: [ SourceActions.DISMISS ],
};

// The refusals the row answers by reading the status again: the session moved
// on (another administrator, another tab) since this screen read it.
const STATE_CONFLICTS = [ 'csp_learning_running', 'csp_learning_not_running' ];

// The CSP rows a session learns: the source lists, not Embedding domains.
const SOURCE_FIELDS = CSP_FIELDS.filter(
	( field ) =>
		FieldKinds.CHIPS === field.kind && EMBEDDING_DOMAINS_KEY !== field.key
);

/**
 * The learning mode row's state from the status read and the policies read.
 *
 * A failed read is `unavailable` even while an earlier answer is still cached:
 * a polled status that stopped answering is not shown as current.
 *
 * @param {{data: ?Object, isError: boolean}} status   the status query
 * @param {{data: ?Object, isError: boolean}} policies the policies query
 * @return {string} one of `LearningStates`
 */
export const learningState = ( status, policies ) => {
	if ( status?.isError || policies?.isError ) {
		return LearningStates.UNAVAILABLE;
	}
	const state = status?.data?.state;
	if (
		undefined === policies?.data ||
		! Object.values( LearningStates ).includes( state )
	) {
		return LearningStates.UNKNOWN;
	}
	return state;
};

/**
 * How often the status is read again: every `LEARNING_POLL_MS` while the
 * session the last answer named runs and the tab is open, otherwise never.
 * A failed read keeps the last answer, so the polling goes on through it.
 *
 * @param {?Object} data   the last status answer
 * @param {boolean} active whether the Security headers tab is open
 * @return {number|false} the interval, or false
 */
export const learningPollInterval = ( data, active ) =>
	active && LearningStates.RUNNING === data?.state ? LEARNING_POLL_MS : false;

/**
 * Whether the saved CSP policy has a ticked, valid source row — what Start
 * needs, as the server checks it (`csp_learning_nothing_to_learn`).
 *
 * @param {?Object} csp the saved CSP policy, `{ enabled, fields }`
 * @return {boolean} true when a session has something to learn
 */
export const hasSourceRow = ( csp ) =>
	SOURCE_FIELDS.some( ( field ) => {
		const entry = csp?.fields?.[ field.key ];
		return Boolean(
			entry?.send && ! fieldError( HeaderPolicies.CSP, field, entry )
		);
	} );

// The sandbox tokens the collector needs while the enforced `sandbox` covers a
// page — the server's `CspLearning::COLLECTOR_SANDBOX_TOKENS`, pinned by
// `CspLearningTest`.
export const COLLECTOR_SANDBOX_TOKENS = [
	'allow-scripts',
	'allow-same-origin',
];

/**
 * Whether the saved CSP policy's sandbox stops the collector: the card is on
 * and the sandbox row is ticked without every `COLLECTOR_SANDBOX_TOKENS`
 * token, as the server checks it (`csp_learning_sandbox_blocks_collector`).
 * The sandbox stays enforced while a session runs.
 *
 * @param {?Object} csp the saved CSP policy, `{ enabled, fields }`
 * @return {boolean} true when Start would be refused for the sandbox
 */
export const sandboxBlocksCollector = ( csp ) => {
	const sandbox = csp?.fields?.sandbox;
	if ( ! csp?.enabled || ! sandbox?.send ) {
		return false;
	}
	const tokens = Array.isArray( sandbox.value ) ? sandbox.value : [];
	return COLLECTOR_SANDBOX_TOKENS.some(
		( token ) => ! tokens.includes( token )
	);
};

/**
 * Whether a refusal says the session is not in the state this screen read.
 *
 * @param {Object} error the mutation's error
 * @return {boolean} true for `csp_learning_running` and `csp_learning_not_running`
 */
export const isLearningConflict = ( error ) =>
	STATE_CONFLICTS.includes( error?.code );

/**
 * Whether a session's end is shown with its time of day: a session of one day
 * ends on the day it started, so its date alone says little.
 *
 * @param {?Object} status `{ started_at, ends_at }`, UTC ISO 8601
 * @return {boolean} true for a session of one day or less
 */
export const endsWithTime = ( status ) => {
	const span =
		Date.parse( status?.ends_at ) - Date.parse( status?.started_at );
	return ! Number.isNaN( span ) && span <= 86400000;
};

// How much of a source's page list its row shows: as many paths as fit in this
// many characters, at least one and at most `PAGE_LIST_MAX`.
export const PAGE_LIST_CHARACTERS = 32;
export const PAGE_LIST_MAX = 4;

/**
 * A source's page paths as one list, each path added by a translated pattern,
 * so a language can use its own list separator.
 *
 * @param {string[]} pages the paths, in their order
 * @return {string} the list, empty for no path
 */
export const joinPages = ( pages ) => {
	/* translators: 1: a list of page paths, e.g. "/, /shop/", 2: the next page path in the list, e.g. "/cart/" */
	const pattern = __( '%1$s, %2$s' );
	return ( pages ?? [] ).reduce(
		( list, page, index ) =>
			0 === index ? page : sprintf( pattern, list, page ),
		''
	);
};

/**
 * The pages a source's row lists, and how many are left for its "others"
 * link: the first paths, as `joinPages()` joins them, within
 * `PAGE_LIST_CHARACTERS`.
 *
 * @param {string[]} pages the first pages the listing holds
 * @param {number}   count how many pages the source was reported on
 * @return {{shown: string[], others: number}} the listed paths and the rest
 */
export const pageList = ( pages, count ) => {
	const separator = joinPages( [ '', '' ] ).length;
	const shown = [];
	let length = 0;
	for ( const page of pages ?? [] ) {
		const next = length + ( shown.length ? separator : 0 ) + page.length;
		if (
			PAGE_LIST_MAX === shown.length ||
			( shown.length && next > PAGE_LIST_CHARACTERS )
		) {
			break;
		}
		shown.push( page );
		length = next;
	}
	const total = Math.max( count ?? 0, shown.length );
	return { shown, others: total - shown.length };
};

/**
 * The listing's groups as one tab shows them: each group's sources of that
 * status, and only the groups that have one.
 *
 * @param {?Object} listing the sources answer, `{ groups }`
 * @param {string}  tab     one of `SourceStatuses`
 * @return {Array<{directive: string, sources: Array}>} the groups to draw
 */
export const tabGroups = ( listing, tab ) =>
	( listing?.groups ?? [] )
		.map( ( group ) => ( {
			directive: group.directive,
			sources: group.sources.filter(
				( source ) => tab === source.status
			),
		} ) )
		.filter( ( group ) => group.sources.length );

/**
 * The sources a bulk Allow takes: the pending ones, never a sensitive one,
 * which is allowed only one at a time and after a confirmation.
 *
 * @param {Array} sources a group's sources, or every listed source
 * @return {number[]} their ids
 */
export const bulkAllowIds = ( sources ) =>
	( sources ?? [] )
		.filter(
			( source ) =>
				SourceStatuses.PENDING === source.status && ! source.sensitive
		)
		.map( ( source ) => source.id );

/**
 * Every source of the listing, across its groups.
 *
 * @param {?Object} listing the sources answer
 * @return {Array} the sources
 */
export const listedSources = ( listing ) =>
	( listing?.groups ?? [] ).flatMap( ( group ) => group.sources );

/**
 * Whether an action changes the saved CSP policy, so it waits while the
 * CSP form holds an edit: every Allow, and the Dismiss of an allowed source.
 *
 * @param {string} action one of `SourceActions`
 * @param {string} status the source's status
 * @return {boolean} true when the action writes the policy
 */
export const changesPolicy = ( action, status ) =>
	SourceActions.ALLOW === action || SourceStatuses.ALLOWED === status;

/**
 * Where the focus goes once sources leave the tab after an action, decided on
 * the groups as the tab showed them: the next row of their group, else the
 * group's heading while the group keeps a row, else the next group's heading,
 * else the previous one's, else the tabs.
 *
 * @param {Array}    groups the tab's groups before the action (`tabGroups()`)
 * @param {number[]} ids    the sources the action took
 * @return {{id: number}|{directive: string}|{tabs: true}} the focus target
 */
export const focusAfter = ( groups, ids ) => {
	const taken = new Set( ids );
	const at = groups.findIndex( ( group ) =>
		group.sources.some( ( source ) => taken.has( source.id ) )
	);
	if ( at < 0 ) {
		return { tabs: true };
	}
	const { sources } = groups[ at ];
	const last = sources.reduce(
		( found, source, index ) => ( taken.has( source.id ) ? index : found ),
		-1
	);
	const next = sources
		.slice( last + 1 )
		.find( ( source ) => ! taken.has( source.id ) );
	if ( next ) {
		return { id: next.id };
	}
	if ( sources.some( ( source ) => ! taken.has( source.id ) ) ) {
		return { directive: groups[ at ].directive };
	}
	const neighbour = groups[ at + 1 ] ?? groups[ at - 1 ];
	return neighbour ? { directive: neighbour.directive } : { tabs: true };
};

/**
 * Where the focus goes once an Allow or Dismiss answered: `focusAfter()` over
 * the sources it took (the answer's `done`, else every source it named). When
 * it took none, every row stays, so the first source it named keeps the focus.
 *
 * @param {Array}     groups the tab's groups before the action (`tabGroups()`)
 * @param {number[]}  ids    the sources the action named
 * @param {?number[]} done   the sources the answer says it took
 * @return {{id: number}|{directive: string}|{tabs: true}} the focus target
 */
export const focusAfterAnswer = ( groups, ids, done ) => {
	const taken = Array.isArray( done ) ? done : ids;
	if ( taken.length ) {
		return focusAfter( groups, taken );
	}
	return undefined === ids[ 0 ] ? { tabs: true } : { id: ids[ 0 ] };
};

// Marks where a node goes in a formatted text (`withSlot()`): a character no
// translated text and no reported page holds.
export const SLOT = '\u0000';

/**
 * A translated text with a node in place of `SLOT`: `[ before, node, after ]`,
 * for a pattern whose placeholder is a link or a styled part.
 *
 * @param {string} text the text, formatted with `SLOT` in the node's place
 * @param {*}      node what goes in the marker's place
 * @return {Array} the parts, the node between them
 */
export const withSlot = ( text, node ) => {
	const at = text.indexOf( SLOT );
	return at < 0
		? [ text ]
		: [ text.slice( 0, at ), node, text.slice( at + SLOT.length ) ];
};
