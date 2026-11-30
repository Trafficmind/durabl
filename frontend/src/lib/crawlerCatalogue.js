import { __ } from 'lib/i18n';

/**
 * The AI-crawler catalogue's reserved row: every automated client no signature
 * names. Matches `UserAgentParser::UNKNOWN_CRAWLER_CODE` and the panel's
 * `ai_crawlers` entry, so the row is recognised the same way in local and bound
 * mode.
 *
 * This module lives in `lib/` rather than under Crawl Control because two pages
 * list the catalogue and both can block from it — the Crawl Control table and the
 * Dashboard's Crawl Control card. A copy per page is how the confirmation below
 * ended up guarding only one of them.
 */
export const UNKNOWN_BOT_CODE = 'unknown_bot';

/**
 * Whether a catalogue row is the reserved unnamed-bot bucket.
 *
 * @param {Object} [crawler] catalogue row.
 * @return {boolean} true for the reserved row.
 */
export const isUnknownBots = ( crawler ) => crawler?.code === UNKNOWN_BOT_CODE;

// Reserved group row for every crawler not listed on its own; same code as
// `CrawlerSignatures::OTHER_CRAWLERS_CODE` and the panel's catalogue.
export const OTHER_CRAWLERS_CODE = 'other_crawlers';

export const isOtherCrawlers = ( crawler ) =>
	crawler?.code === OTHER_CRAWLERS_CODE;

// A row standing for many agents: no single User-Agent or robots.txt directive.
export const isGroupRow = ( crawler ) =>
	isUnknownBots( crawler ) || isOtherCrawlers( crawler );

/**
 * Display labels for a catalogue row.
 *
 * Only the reserved rows are localised — the rest are proper nouns (GPTBot,
 * OpenAI) that no locale renames. These are **display only**: `name`, `company`
 * and `category` are also the filter values the backend matches against its
 * untranslated catalogue, so a filter must keep carrying `crawler.name`, never
 * the label below.
 *
 * @param {Object} [crawler] catalogue row.
 * @return {string} the label, or an empty string when the field is missing.
 */
const RESERVED_LABELS = {
	[ UNKNOWN_BOT_CODE ]: {
		name: __( 'Unknown Bots' ),
		company: __( 'Unknown' ),
		category: __( 'Unknown' ),
	},
	[ OTHER_CRAWLERS_CODE ]: {
		name: __( 'Other Crawlers' ),
		company: __( 'Other' ),
		category: __( 'Other' ),
	},
};

const reservedLabel = ( crawler, field ) =>
	isGroupRow( crawler )
		? RESERVED_LABELS[ crawler.code ][ field ]
		: crawler?.[ field ] ?? '';

export const crawlerName = ( crawler ) => reservedLabel( crawler, 'name' );

export const crawlerCompany = ( crawler ) =>
	reservedLabel( crawler, 'company' );

export const crawlerCategory = ( crawler ) =>
	reservedLabel( crawler, 'category' );

/**
 * The two confirmation bodies for blocking the reserved row, keyed by which layer
 * will enforce the block.
 *
 * **A map of literals, not a ternary inside `__()`.** Terser merges
 * `c ? __( 'A' ) : __( 'B' )` into `__( c ? 'A' : 'B' )`, and `wp i18n make-pot`
 * extracts a literal argument only — so the ternary form compiles, renders and
 * silently ships both sentences untranslatable in every locale. Nothing fails:
 * the strings are in the bundle, just not in the catalogue. Keep each string a
 * literal in its own `__()` call, the way `useConnectionStatus`'s `STATUS_TEXT`
 * does. Module scope is safe — WordPress loads a script's translations before the
 * script runs.
 *
 * @type {{local: string, upstream: string}}
 */
const UNKNOWN_BOTS_HINTS = {
	local: __(
		'Blocks scripts, HTTP libraries such as curl, and requests without a User-Agent. WordPress cron keeps working.'
	),
	upstream: __(
		'Blocks scripts, HTTP libraries such as curl, and requests without a User-Agent, including WordPress cron called over HTTP'
	),
};

/**
 * What the reserved row covers, and what blocking it costs. Shown in the
 * confirmation every surface must put in front of that block.
 *
 * **Two texts, because two different layers enforce the block and they do not
 * behave the same.** Unbound, the block is the plugin's own `AiCrawlerFirewall`,
 * which early-returns on `wp_doing_cron()` — an externally triggered
 * `wp-cron.php` hit is exactly the browserless request this code catches, so
 * without that carve-out an operator blocking unknown bots would stop their own
 * heartbeat, log trim, scan and rollups. Bound, the write goes upstream
 * (`AccessGate::domain_linked()` is the mode selector, mirrored onto
 * `installationStatus.domain_linked`) and the edge enforces it, where no such
 * carve-out exists and none could be added: the edge sees an HTTP request, not a
 * WordPress constant.
 *
 * The **reassurance is the conditional half**, not the warning. Saying "WordPress
 * cron keeps working" is a guarantee, and a guarantee may only be printed
 * where it is known to hold — so it takes a positive `enforcedLocally`, and every
 * other state, including "the status has not loaded", gets the text that promises
 * nothing.
 *
 * @param {Object}  [options]                 options.
 * @param {boolean} [options.enforcedLocally] true only when this plugin, not the
 *                                            edge, will enforce the block.
 * @return {string} translated explanation.
 */
export const unknownBotsHint = ( { enforcedLocally = false } = {} ) =>
	enforcedLocally ? UNKNOWN_BOTS_HINTS.local : UNKNOWN_BOTS_HINTS.upstream;

const OTHER_CRAWLERS_HINT = __(
	'Blocks several hundred search engines, SEO tools and monitors that are not listed separately'
);

// The escape hatch both group rows share, printed once however many are blocked:
// an allow rule is resolved before the crawler verdict, locally and at the edge.
const ALLOW_RULE_HINT = __( 'To keep one working, allow its IP address' );

// Literal per key, for the same extraction reason as UNKNOWN_BOTS_HINTS.
const BLOCK_TITLES = {
	unknown: __( 'Block unknown bots?' ),
	other: __( 'Block other crawlers?' ),
	both: __( 'Block unknown bots and other crawlers?' ),
};

/**
 * Title and body paragraphs of the confirmation for blocking the given rows.
 *
 * @param {Array}   [crawlers]                rows being blocked.
 * @param {Object}  [options]                 options.
 * @param {boolean} [options.enforcedLocally] see `unknownBotsHint`.
 * @return {{title: string, body: string[]}} the confirmation text.
 */
export const blockConfirmation = (
	crawlers = [],
	{ enforcedLocally = false } = {}
) => {
	const unknown = crawlers.some( isUnknownBots );
	const other = crawlers.some( isOtherCrawlers );
	const body = [];

	if ( unknown ) {
		body.push( unknownBotsHint( { enforcedLocally } ) );
	}
	if ( other ) {
		body.push( OTHER_CRAWLERS_HINT );
	}
	if ( body.length ) {
		body.push( ALLOW_RULE_HINT );
	}

	let title = BLOCK_TITLES.unknown;
	if ( unknown && other ) {
		title = BLOCK_TITLES.both;
	} else if ( other ) {
		title = BLOCK_TITLES.other;
	}

	return { title, body };
};

/**
 * Whether a status change needs the confirmation.
 *
 * The one decision both blocking surfaces share: only a *block*, and only of a
 * reserved row (Unknown Bots or Other Crawlers). Unblocking needs no warning,
 * and a named crawler is one the operator recognised before switching it off.
 *
 * @param {Object} [crawler] catalogue row.
 * @param {string} status    the status being applied.
 * @return {boolean} true when the caller must confirm first.
 */
export const shouldConfirmBlock = ( crawler, status ) =>
	'blocked' === status && isGroupRow( crawler );
