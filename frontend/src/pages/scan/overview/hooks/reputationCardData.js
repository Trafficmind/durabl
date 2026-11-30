import { __ } from 'lib/i18n';
import { PillTone } from '../../common/ReputationCard/pillTone';

const isPositiveInteger = ( value ) => Number.isInteger( value ) && value > 0;
const isValidScore = ( value ) =>
	Number.isFinite( value ) && value >= 0 && value <= 100;

/**
 * Card verdict over a list of rows: `listed` when any row is listed, `clean`
 * when at least one row was evaluated and none is listed, nothing while no row
 * has a verdict. A row that could not be checked (`failed`) is
 * shown on its own row and neither adds to nor withholds the verdict, so a
 * card whose every provider failed states none.
 *
 * @param {Array} rows Projected rows.
 * @return {{verdict: ?string, listedCount: number}} The card's verdict.
 */
const verdictOf = ( rows ) => {
	const listedCount = rows.filter( ( row ) => row.tone === 'listed' ).length;
	if ( listedCount > 0 ) {
		return { verdict: 'listed', listedCount };
	}
	const evaluated = rows.some(
		( row ) => row.tone === 'clean' || row.tone === 'suspicious'
	);
	return { verdict: evaluated ? 'clean' : null, listedCount };
};

// Every fixed category id the panel sends, named in words: the domain gateway's
// listing categories (`internal/gateway/blocklist`) and the IP DNSBLs' answer
// codes (`plugin_dnsbl_specs.go`). Any other id — a blacklist-sync list's
// free-text category — is shown as the panel spells it, capitalised. Translated
// once (frontend/CLAUDE.md → i18n).
const CATEGORY_LABELS = {
	phishing: __( 'Phishing' ),
	malware: __( 'Malware' ),
	spam: __( 'Spam' ),
	botnet: __( 'Botnet' ),
	abuse: __( 'Abuse' ),
	suspicious: __( 'Suspicious' ),
	compromised: __( 'Compromised' ),
	scam: __( 'Scam' ),
	dangerous: __( 'Dangerous' ),
	untrusted: __( 'Untrusted' ),
	questionable: __( 'Questionable' ),
	exploit: __( 'Exploit' ),
	'hijacked network': __( 'Hijacked network' ),
	'irc drone': __( 'IRC drone' ),
	bottler: __( 'Bottler' ),
	spambot: __( 'Spambot' ),
	'ddos drone': __( 'DDoS drone' ),
	'socks proxy': __( 'SOCKS proxy' ),
	'http proxy': __( 'HTTP proxy' ),
	'proxy chain': __( 'Proxy chain' ),
	'web proxy': __( 'Web proxy' ),
	'open resolver': __( 'Open resolver' ),
	'brute force': __( 'Brute force' ),
	'wingate proxy': __( 'WinGate proxy' ),
	'compromised router': __( 'Compromised router' ),
	'autorooting worm': __( 'Autorooting worm' ),
	'abused vpn': __( 'Abused VPN' ),
};

// A match without a penalty has its own wording, never a category's: the
// `suspicious` category is a penalised listing, and two pills reading alike
// would differ by colour alone.
const PILL_TEXT = {
	listed: __( 'Listed' ),
	suspicious: __( 'Matched, no penalty' ),
	failed: __( 'Couldn’t check' ),
};

// Own keys only: the id comes from the panel, and a plain object would also
// answer `__proto__` or `constructor` with what it inherits.
const categoryLabel = ( category ) => {
	const key = category.toLowerCase();
	return Object.prototype.hasOwnProperty.call( CATEGORY_LABELS, key )
		? CATEGORY_LABELS[ key ]
		: category.charAt( 0 ).toUpperCase() + category.slice( 1 );
};

/**
 * The category names a listed row carries, in the stored order, without blanks
 * or repeats. The snapshot is a wp_options row that can predate this build
 * (an IP source once stored a single `category` string, a domain provider no
 * `categories` at all), so anything but an array of strings reads as none.
 *
 * @param {*} categories Stored `categories`.
 * @return {Array<string>} Display labels.
 */
const categoryLabels = ( categories ) => {
	if ( ! Array.isArray( categories ) ) {
		return [];
	}
	const labels = categories
		.filter( ( name ) => typeof name === 'string' && '' !== name.trim() )
		.map( ( name ) => categoryLabel( name.trim() ) );
	return [ ...new Set( labels ) ];
};

/**
 * A row's pills, by its tone — the four answers a provider can give:
 * clean (no pill, a green check), `failed` (it gave no answer: a grey
 * "Couldn't check"), `suspicious` (it matched with no penalty: an amber
 * "Matched, no penalty")
 * and `listed` (a red pill per matched category, or one "Listed" when the
 * provider names none). Rows without a verdict (`pending`, `locked`, `off`)
 * carry none.
 *
 * @param {string} tone         Row tone.
 * @param {*}      [categories] The row's stored `categories`.
 * @return {Array<{label: string, tone: string}>} Pills, in display order.
 */
const pillsFor = ( tone, categories ) => {
	if ( 'listed' === tone ) {
		const labels = categoryLabels( categories );
		return ( labels.length > 0 ? labels : [ PILL_TEXT.listed ] ).map(
			( label ) => ( { label, tone: PillTone.CRITICAL } )
		);
	}
	if ( 'suspicious' === tone ) {
		return [ { label: PILL_TEXT.suspicious, tone: PillTone.CAUTION } ];
	}
	if ( 'failed' === tone ) {
		return [ { label: PILL_TEXT.failed, tone: PillTone.NEUTRAL } ];
	}
	return [];
};

const EMPTY = { rows: [], verdict: null, listedCount: 0 };
const EMPTY_DOMAIN = { ...EMPTY, hasLocked: false };

/**
 * One domain-reputation provider as stored by `SpamvertisingCheck`
 * (`{ id, name, evaluated, penalty, matched_lists, locked }`). The snapshot is a
 * wp_options row that can predate this build, so an entry of another shape is
 * dropped rather than rendered.
 *
 * @param {*} provider Raw entry.
 * @return {boolean} Whether the entry can be shown.
 */
const isProvider = ( provider ) =>
	!! provider &&
	typeof provider.name === 'string' &&
	'' !== provider.name &&
	typeof provider.evaluated === 'boolean';

/**
 * A provider's verdict. Only a penalty makes it listed — the same rule that
 * turns a match into a finding (`SpamvertisingCheck`); a match the gateway
 * gave no penalty (its `matched_lists` name every listed list, penalised or
 * not) is `suspicious` — no finding, but not clean either; a provider that was
 * not reached is `failed` — neither clean nor listed, shown as a failed check.
 *
 * @param {Object} provider Stored provider.
 *                          A `locked` provider is one the plan does not cover: the gateway did not
 *                          check it, so it has no verdict at all.
 *
 * @return {string} `clean` | `suspicious` | `listed` | `failed` | `locked`.
 */
const providerTone = ( provider ) => {
	if ( true === provider.locked ) {
		return 'locked';
	}
	if ( ! provider.evaluated ) {
		return 'failed';
	}
	if ( Number.isInteger( provider.penalty ) && provider.penalty > 0 ) {
		return 'listed';
	}
	return matchedNames( provider ).length > 0 ? 'suspicious' : 'clean';
};

const matchedNames = ( provider ) =>
	Array.isArray( provider.matched_lists )
		? provider.matched_lists.filter(
				( name ) => typeof name === 'string' && '' !== name
		  )
		: [];

/**
 * How many blocklists a listed provider matched: its distinct `matched_lists`,
 * or one when it names none. The scan finding counts source/list pairs, so the
 * header pill counts lists too instead of providers.
 *
 * @param {Object} provider Stored provider.
 * @return {number} At least one.
 */
const listedLists = ( provider ) =>
	Math.max( 1, new Set( matchedNames( provider ) ).size );

/**
 * The tone of a provider the shown run has no verdict for: `locked` when the
 * plan does not cover it, otherwise `pending` (an empty circle) — still to be
 * checked by the running scan, or never checked at all — or `failed` when the
 * shown run included the check and got no result from it.
 *
 * @param {boolean} locked Whether the plan covers the provider.
 * @param {string}  state  `pending` | `failed`.
 * @return {string} Row tone.
 */
const uncheckedTone = ( locked, state ) => ( locked ? 'locked' : state );

/**
 * A domain provider's id, for `ProviderMark` to pick its logo by: the panel's
 * own id in a snapshot entry, the name-derived one in a `catalogue` entry.
 * Empty when the entry carries none.
 *
 * @param {Object} provider Stored provider or catalogue entry.
 * @return {string} The id, or ''.
 */
const providerId = ( provider ) =>
	typeof provider.id === 'string' ? provider.id : '';

/**
 * The well-formed entries of the backend's provider `catalogue`.
 *
 * @param {*} catalogue `{ id, name, locked? }` list, or anything else.
 * @return {Array} Entries with a name.
 */
const namedProviders = ( catalogue ) =>
	( Array.isArray( catalogue ) ? catalogue : [] ).filter(
		( provider ) =>
			typeof provider?.name === 'string' && '' !== provider.name
	);

/**
 * Whether a domain-reputation snapshot is a usable result of the current run.
 *
 * @param {Object|null} snap    Server-side snapshot (may be from a prior run).
 * @param {boolean}     matched Whether the snapshot belongs to the current run.
 * @return {boolean} True when the card can show its verdicts.
 */
export const hasDomainResult = ( snap, matched ) =>
	matched &&
	isValidScore( snap?.score ) &&
	isPositiveInteger( snap?.sources_checked ) &&
	Array.isArray( snap?.providers ) &&
	snap.providers.some( isProvider );

/**
 * Whether a domain-reputation snapshot is the current run's own answer: a
 * result with verdicts, or one whose plan covered none of the providers
 * (`SpamvertisingCheck` stores those rows, every one `locked`, with no score).
 * The latter is a completed check with nothing to verdict, so the card shows
 * its padlocks — never the catalogue, and never as a check that failed.
 *
 * @param {Object|null} snap    Server-side snapshot (may be from a prior run).
 * @param {boolean}     matched Whether the snapshot belongs to the current run.
 * @return {boolean} True when the snapshot's rows answer for the current run.
 */
export const hasDomainRunRows = ( snap, matched ) => {
	if ( hasDomainResult( snap, matched ) ) {
		return true;
	}
	const rows = Array.isArray( snap?.providers )
		? snap.providers.filter( isProvider )
		: [];
	return (
		matched &&
		rows.length > 0 &&
		rows.every( ( provider ) => true === provider.locked )
	);
};

/**
 * Project a domain-reputation snapshot into the Domain Status card: one row
 * per provider with its verdict, and the card's verdict pill.
 *
 * The stored snapshot is never cleared when a new scan starts (it carries its
 * own `run_id`); the caller passes whether it belongs to the page's current
 * run. A matching, well-formed snapshot shows real verdicts, and the pill
 * counts each listed provider's distinct matched lists (at least one) — the
 * scan finding's source/list figure, not the number of providers.
 *
 * Otherwise the current run has no fresh result, and the card still names its
 * providers so it never stands empty: the backend's `catalogue` — the providers
 * the panel consults for this installation now, read without a check — or,
 * when the panel could not name them, the prior snapshot's. They carry no verdict
 * (`pending` while a scan runs or before any check, `failed` when the shown run
 * included the check and got no result — `options.failed`), so a previous
 * run's verdict never reads as current. With neither list the card falls back
 * to its empty state.
 *
 * Providers the plan does not cover (`locked`) follow the others as `locked`
 * rows, outside the verdict and the count.
 *
 * Without the consent (`options.off`) the check does not run, so the card
 * names the same providers as `pending`, never with a stored verdict or as a
 * failed check.
 *
 * @param {Object|null} snap                Server-side snapshot (may be from a prior run).
 * @param {boolean}     matched             Whether the snapshot belongs to the current run.
 * @param {boolean}     scanActive          Whether a scan is currently running.
 * @param {Object}      [options]
 * @param {?Array}      [options.catalogue] `{ id, name, locked }` the panel names now.
 * @param {boolean}     [options.failed]    The shown run included the check and got no result.
 * @param {boolean}     [options.off]       The checks are off for want of their consent.
 * @return {{rows: Array, verdict: ?string, listedCount: number, hasLocked: boolean}} Card values.
 */
export const projectDomainStatus = (
	snap,
	matched,
	scanActive,
	{ catalogue = null, failed = false, off = false } = {}
) => {
	const valid = Array.isArray( snap?.providers )
		? snap.providers.filter( isProvider )
		: [];
	const listed = namedProviders( catalogue );
	const named =
		( ! off && hasDomainRunRows( snap, matched ) ) || 0 === listed.length
			? valid
			: listed;
	const providers = [
		...named.filter( ( provider ) => true !== provider.locked ),
		...named.filter( ( provider ) => true === provider.locked ),
	];
	const hasLocked = providers.some(
		( provider ) => true === provider.locked
	);

	if ( ! off && hasDomainResult( snap, matched ) ) {
		const rows = providers.map( ( provider ) => {
			const tone = providerTone( provider );
			return {
				id: providerId( provider ),
				name: provider.name,
				tone,
				pills: pillsFor( tone, provider.categories ),
			};
		} );
		const { verdict } = verdictOf( rows );
		const listedCount = providers
			.filter( ( provider ) => providerTone( provider ) === 'listed' )
			.reduce( ( sum, provider ) => sum + listedLists( provider ), 0 );
		return { rows, verdict, listedCount, hasLocked };
	}

	if ( providers.length > 0 ) {
		const state = ! off && ! scanActive && failed ? 'failed' : 'pending';
		return {
			rows: providers.map( ( provider ) => {
				const tone = uncheckedTone( true === provider.locked, state );
				return {
					id: providerId( provider ),
					name: provider.name,
					tone,
					pills: pillsFor( tone ),
				};
			} ),
			verdict: null,
			listedCount: 0,
			hasLocked,
		};
	}

	return EMPTY_DOMAIN;
};

// A provider that gave no answer is neither clean nor listed.
const sourceTone = ( source ) => {
	if ( source.listed ) {
		return 'listed';
	}
	return true === source.failed ? 'failed' : 'clean';
};

/**
 * Whether an IP blacklist snapshot is a usable result of the current run.
 *
 * @param {Object|null} snap    Server-side snapshot (may be from a prior run).
 * @param {boolean}     matched Whether the snapshot belongs to the current run.
 * @return {boolean} True when the card can show its verdicts.
 */
export const hasIpResult = ( snap, matched ) =>
	matched && !! snap && ( snap.sources_total ?? 0 ) > 0;

/**
 * Project an IP blacklist snapshot into the Server IP Reputation card.
 *
 * A snapshot matching the current run shows real per-source verdicts (listed,
 * clean, or failed when the provider gave no answer).
 * Otherwise the current run has no fresh result, and the card still names its
 * providers: the backend's `catalogue` — the providers the panel consults now —
 * or, when the panel could not name them, the prior snapshot's sources, every one without a verdict (`pending`, an
 * empty circle, while a scan runs or before any check; `failed` when the shown
 * run included the check and got no result — `options.failed`). With neither
 * list the card falls back to its empty state. Without the consent
 * (`options.off`) every named provider is `pending`, whatever the snapshot says.
 *
 * @param {Object|null} snap                Server-side snapshot (may be from a prior run).
 * @param {boolean}     matched             Whether the snapshot belongs to the current run.
 * @param {boolean}     scanActive          Whether a scan is currently running.
 * @param {Object}      [options]
 * @param {?Array}      [options.catalogue] `{ id, name }` the panel names now.
 * @param {boolean}     [options.failed]    The shown run included the check and got no result.
 * @param {boolean}     [options.off]       The checks are off for want of their consent.
 * @return {{rows: Array, verdict: ?string, listedCount: number}} Card values.
 */
export const projectIpStatus = (
	snap,
	matched,
	scanActive,
	{ catalogue = null, failed = false, off = false } = {}
) => {
	const rawSources = Array.isArray( snap?.sources ) ? snap.sources : [];

	if ( ! off && hasIpResult( snap, matched ) ) {
		// A listed source's `categories` are every category it matched, ordered
		// and de-duplicated by the gateway; the card shows them as pills.
		const rows = rawSources.map( ( source ) => {
			const tone = sourceTone( source );
			return {
				name: source.name,
				tone,
				pills: pillsFor( tone, source.categories ),
			};
		} );
		return { rows, ...verdictOf( rows ) };
	}

	const listed = namedProviders( catalogue );
	const named =
		listed.length > 0
			? listed
			: rawSources.filter(
					( source ) =>
						typeof source?.name === 'string' && '' !== source.name
			  );

	if ( named.length > 0 ) {
		const state = ! off && ! scanActive && failed ? 'failed' : 'pending';
		return {
			rows: named.map( ( source ) => ( {
				name: source.name,
				tone: state,
				pills: pillsFor( state ),
			} ) ),
			verdict: null,
			listedCount: 0,
		};
	}

	return EMPTY;
};
