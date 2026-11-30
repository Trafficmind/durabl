import { __, sprintf } from './i18n';
import { WafHandoverState, WafSource } from './wafSource';

/**
 * Whether a WAF value written now lands in the cloud alone, while the local
 * firewall keeps running a value of its own: the zone owns the configuration
 * (`configured: remote`), something still runs locally (`enforced: local`), and
 * the local tables do not follow the cloud — the move has not completed
 * (`pending`, `partial`), never ran (`none`), or the installation runs several
 * networks, where the backend reports `none` because there is no local copy at
 * all. Only once the move is `complete` is every write applied locally too.
 *
 * @param {Object|undefined} enforcement `GET /waf/enforcement`.
 * @return {boolean} The written value is not yet the one running locally.
 */
export const isPendingEdge = ( enforcement ) =>
	enforcement?.configured === WafSource.REMOTE &&
	enforcement?.enforced === WafSource.LOCAL &&
	enforcement?.handover?.state !== WafHandoverState.COMPLETE;

// Looked up, never chosen by a ternary between two `__()` calls, which the
// minifier folds into one call the extractor cannot read. `network` is the
// enforcement answer's own flag: on a network `enforced` is every site's answer,
// so "your domain" would name only one of them.
const APPLIES = {
	site: __( 'Applies once your domain is proxied' ),
	network: __( 'Applies to each site once its domain is proxied' ),
};

/**
 * The line a WAF control outside the WAF page adds under a value it wrote, while
 * that value is not the one the local firewall runs (`isPendingEdge()`). Null
 * otherwise, and while the answer is unknown.
 *
 * @param {Object|undefined} enforcement `GET /waf/enforcement`.
 * @return {?string} The note, or null.
 */
export const pendingEdgeNote = ( enforcement ) =>
	isPendingEdge( enforcement )
		? APPLIES[ enforcement.network ? 'network' : 'site' ]
		: null;

// Mirrors `LocalPipelineSites::PROTECTION_*`, the verdict `GET /firewall/status`
// reports as `protection`.
const PROTECTION_MIXED = 'mixed';

const NONE_PROXIED = {
	site: __( 'Settings on this tab take effect once your domain is proxied' ),
	network: __(
		"Settings on this tab take effect once a site's domain is proxied. No site in this network is proxied yet."
	),
};

const PARTLY_PROXIED = __( 'These settings apply only to proxied sites.' );

const partlyProxiedWithCount = ( count ) =>
	sprintf(
		/* translators: %d: number of sites in this network whose domain is not proxied yet. */
		__(
			'These settings apply only to proxied sites. Sites not proxied: %d.'
		),
		count
	);

/**
 * The notice the edge-settings tabs (Crawl Control and AI Bot Detection
 * Settings, SSL/TLS, Caching Configuration and Rules) show while those settings
 * are stored on a zone the edge does not serve for every site yet. Null once it
 * does, while the zone is not bound (nothing is written to it), and while the
 * answer is unknown.
 *
 * Two states, because the zone's settings apply per host from the moment the edge
 * serves it: with no site proxied they take effect later, and on a network part of
 * the way through (`mixed`) they already apply to the proxied sites — saying "once
 * your domain is proxied" there would be untrue for those. An unrecognised
 * `protection` beside `edge: false` reads as none proxied, the safe direction.
 *
 * Null too while the coverage behind `edge` is not known (`coverage_known:
 * false`): past `wp_is_large_network()` with no edge index the backend answers a
 * fallback `edge: false` that walked no blog, and on a fully proxied network the
 * notice would then claim no site is proxied. Only an explicit `false` suppresses
 * it, so a response without the field keeps the notice.
 *
 * @param {Object|undefined} status `GET /firewall/status`.
 * @return {?string} The notice text, or null.
 */
export const edgeSettingsNotice = ( status ) => {
	if (
		status?.configured !== WafSource.REMOTE ||
		status?.edge !== false ||
		status?.coverage_known === false
	) {
		return null;
	}

	if ( status.protection === PROTECTION_MIXED ) {
		const count = Number( status.local_pipeline_sites );

		return count > 0 ? partlyProxiedWithCount( count ) : PARTLY_PROXIED;
	}

	return NONE_PROXIED[ status.network ? 'network' : 'site' ];
};

/**
 * The empty state of an edge report while the edge serves none of the sites yet
 * (`GET /ai-bot-detection/analytics` → `edge_state: not_proxied`): every figure
 * would be a zero that reads as "no traffic". The `title`/`description` pair a
 * `ChartPlaceholder` takes (the Dashboard's Requests Trend); AI Bot Detection
 * Analytics and Caching → Overview keep their cards as unavailable under a
 * `DomainLinkNotice` instead.
 */
export const EDGE_NOT_PROXIED_COPY = {
	title: __( 'Domain not proxied' ),
	description: __( 'Edge statistics will appear after proxying is enabled' ),
};
