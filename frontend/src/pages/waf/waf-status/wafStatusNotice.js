import { __, _n, sprintf } from 'lib/i18n';
import { WafHandoverState, WafSource } from 'lib/wafSource';
import { OWASP_PROTECTION_MODE_LABELS } from 'lib/owaspModes';

export const WafStatusKind = {
	// The move to the bound zone is scheduled or running.
	PENDING: 'pending',
	// Some items failed to move; the local tables still hold the set they held
	// before the move.
	PARTIAL: 'partial',
	// The zone owns the rules, something still runs locally, and the local tables
	// are not a copy of the zone's: the move never ran, or the installation runs
	// several networks and keeps no copy at all.
	SEPARATE: 'separate',
	// The rules on the page run on this server (all or some sites) until the
	// edge serves the traffic.
	LOCAL: 'local',
	// The rules on the page run at the edge.
	EDGE: 'edge',
	// The `edge` capability was lost (the subscription ended, or the plan no
	// longer includes Edge Protection) and the local set took over.
	LAPSED: 'lapsed',
};

// What the line offers beside its sentence.
export const WafStatusAction = {
	// A partial move: try again, or finish it without the failed items.
	RETRY: 'retry',
	DOMAIN: 'domain',
	DISMISS: 'dismiss',
};

// Every sentence in its own `__()` call and chosen by key: a ternary between two
// `__()` calls is folded by the minifier into one call the extractor cannot read.
const COPY = {
	pending: __( 'Moving your firewall rules to your Trafficmind account…' ),
	partialUnnamed: __(
		'Some firewall rules could not be moved to your Trafficmind account. Until they are, this server keeps running the rules it ran before the move.'
	),
	separateSite: __(
		'The rules listed here take effect once your domain goes through Trafficmind. Until then, this server keeps running its own firewall rules, which are not the ones listed here.'
	),
	separateNetwork: __(
		"The rules listed here take effect on each site once it goes through Trafficmind. Sites not served through Trafficmind yet keep running this server's own firewall rules, which are not the ones listed here."
	),
	localSite: __(
		'Your rules run on this server until your domain goes through Trafficmind, then at the edge'
	),
	localNetwork: __(
		'Your rules run on this server until your sites go through Trafficmind, then at the edge'
	),
	edge: __( 'Your rules run at the Trafficmind edge' ),
	lapsed: __(
		'Your plan no longer includes the edge network. Your rules keep running on this server.'
	),
};

// The lapse line naming the add-on that grants `edge`, when the catalog is known.
const lapsedText = ( addonName ) =>
	addonName
		? sprintf(
				/* translators: %s: add-on name, e.g. "Edge Protection". */
				__(
					'Your plan no longer includes %s. Your rules keep running on this server.'
				),
				addonName
		  )
		: COPY.lapsed;

// A failed item with no name of its own (a whole section failed, e.g. the zone
// could not be read) is listed under its section. Keyed by `handover.failed[].section`.
const SECTION_LABELS = {
	custom_rules: __( 'Custom rules' ),
	rate_limits: __( 'Rate limits' ),
	access_rules: __( 'Access rules' ),
	owasp_settings: __( 'OWASP settings' ),
	owasp_rules: __( 'OWASP rules' ),
	captcha: __( 'Under Attack Mode' ),
	blocked_crawlers: __( 'Blocked AI crawlers' ),
};

// At most this many names in the sentence; the rest are counted. A move can
// fail for hundreds of items at once, and a sentence must stay one.
const NAMES_SHOWN = 5;

const trimmed = ( value ) => ( typeof value === 'string' ? value.trim() : '' );

/**
 * An item's reason as it sits inside parentheses: without its closing period.
 *
 * @param {string} message `handover.failed[].message`, trimmed.
 * @return {string} The reason.
 */
const reasonOf = ( message ) => message.replace( /[.\s]+$/, '' );

/**
 * The failed items as the sentence names them: each item's own name, its
 * section's label when it has none, with the item's reason beside it — the
 * panel's own sentence for a refusal, a fixed one otherwise — once each. An item
 * with neither name nor label (a section this build does not know, or the whole
 * move refused) is left out of the list; its reason is returned on its own.
 *
 * @param {Array} failed `handover.failed`.
 * @return {{names: string[], reasons: string[]}} Display entries, and the reasons of the unnamed items.
 */
const failedEntries = ( failed ) => {
	const names = new Set();
	const reasons = new Set();

	( Array.isArray( failed ) ? failed : [] ).forEach( ( item ) => {
		const label =
			trimmed( item?.name ) || SECTION_LABELS[ item?.section ] || '';
		const message = trimmed( item?.message );

		if ( ! label ) {
			if ( message ) {
				reasons.add( message );
			}
			return;
		}

		names.add(
			message
				? sprintf(
						/* translators: 1: name of a firewall rule or setting, 2: why it could not be moved. */
						__( '%1$s (%2$s)' ),
						label,
						reasonOf( message )
				  )
				: label
		);
	} );

	return { names: [ ...names ], reasons: [ ...reasons ] };
};

const nameList = ( names ) => {
	const shown = names.slice( 0, NAMES_SHOWN ).join( ', ' );
	const rest = names.length - NAMES_SHOWN;

	return rest > 0
		? sprintf(
				/* translators: 1: comma-separated names of firewall rules or settings, 2: how many further ones there are. */
				_n( '%1$s and %2$d more', '%1$s and %2$d more', rest ),
				shown,
				rest
		  )
		: shown;
};

const partialText = ( failed ) => {
	const { names, reasons } = failedEntries( failed );

	const text =
		names.length > 0
			? sprintf(
					/* translators: %s: comma-separated names of the firewall rules or settings that could not be moved, each with its reason. */
					__(
						'Some firewall rules could not be moved to your Trafficmind account: %s. Until they are, this server keeps running the rules it ran before the move.'
					),
					nameList( names )
			  )
			: COPY.partialUnnamed;

	return [ text, ...reasons ].join( ' ' );
};

const mixedText = ( localSites ) =>
	sprintf(
		/* translators: %d: number of sites in this network not served through Trafficmind yet. */
		_n(
			'Rules run at the Trafficmind edge for proxied sites and on this server for the other %d site',
			'Rules run at the Trafficmind edge for proxied sites and on this server for the other %d sites',
			localSites
		),
		localSites
	);

const edgeOnlyText = ( count ) =>
	sprintf(
		/* translators: %d: number of cloud firewall rules the local firewall cannot run. */
		__( 'Edge-only rules not active on this server: %d' ),
		count
	);

const withEdgeOnly = ( text, count, runsLocally ) =>
	count > 0 && runsLocally
		? sprintf(
				/* translators: 1: where the rules run, 2: how many edge-only rules this server does not run. */
				__( '%1$s. %2$s.' ),
				text,
				edgeOnlyText( count )
		  )
		: text;

/**
 * The one line above the WAF tabs: where the rules on the page run, or how far
 * their move to the Trafficmind account has got. Null when there is nothing to
 * say. Pure, so the whole decision is the table below and its test.
 *
 * | `configured` | `handover.state` | `enforced` | line |
 * |---|---|---|---|
 * | `local` | — | — | lapse notice when `show_lapse_notice`, else nothing |
 * | `remote` | `pending` (or a run in flight) | any | moving… |
 * | `remote` | `partial` | any | the failed names + Try again / Use Trafficmind rules |
 * | `remote` | `complete` | `local` | runs on this server until proxied (+ link) |
 * | `remote` | `complete` | `remote` | runs at the edge |
 * | `remote` | `none` / unknown | `remote` | runs at the edge |
 * | `remote` | `none` / unknown | `local` | the local rules are not the ones listed (+ link) |
 *
 * `none` with something running locally is the state where the local tables are
 * not a copy of the zone's: the move never ran, or the installation runs several
 * networks, where the backend always reports `none` because no copy is kept. The
 * sites the edge does not serve run rules the page does not show, and the line
 * says so rather than nothing.
 *
 * The local wording is per site or per network, chosen by `network` and never by
 * a count: `local_pipeline_sites` is `1` both on an unproxied single site and on
 * a network with one site left behind. A network part-way through (`edge_sites >
 * 0`) names how many sites still run the local copy. Wherever something still
 * runs locally, cloud rules the local engine cannot run (`edge_only`) are counted.
 * A partial line names each failed item with its reason.
 *
 * The lapse line follows the `edge` capability, not the subscription: a plan
 * change that drops Edge Protection while another add-on stays paid raises it
 * too, so it names the add-on that is missing (`edgeAddonName`, from the panel's
 * catalog) and never says the subscription ended.
 *
 * @param {Object|undefined} enforcement             `GET /waf/enforcement`.
 * @param {Object}           [options]
 * @param {boolean}          [options.running]       A handover run started from this page is in flight.
 * @param {string}           [options.edgeAddonName] Name of the add-on granting `edge`, when the catalog is known.
 * @return {?{kind: string, tone: string, text: string, action: ?string}} The line.
 */
export const wafStatusNotice = (
	enforcement,
	{ running = false, edgeAddonName = '' } = {}
) => {
	if ( ! enforcement ) {
		return null;
	}

	const { configured, enforced } = enforcement;

	if ( configured !== WafSource.REMOTE ) {
		// Gated on the local owner as well, so a marker a missed grant
		// announcement left behind cannot label a cloud-owned page as lapsed.
		return enforcement.show_lapse_notice && configured === WafSource.LOCAL
			? {
					kind: WafStatusKind.LAPSED,
					tone: 'info',
					text: lapsedText( edgeAddonName ),
					action: WafStatusAction.DISMISS,
			  }
			: null;
	}

	const handover = enforcement.handover ?? {};

	if ( running || handover.state === WafHandoverState.PENDING ) {
		return {
			kind: WafStatusKind.PENDING,
			tone: 'info',
			text: COPY.pending,
			action: null,
		};
	}

	if ( handover.state === WafHandoverState.PARTIAL ) {
		return {
			kind: WafStatusKind.PARTIAL,
			tone: 'caution',
			text: partialText( handover.failed ),
			action: WafStatusAction.RETRY,
		};
	}

	const network = Boolean( enforcement.network );
	const localSites = Number( enforcement.local_pipeline_sites ?? 0 );
	const edgeOnly = Number( enforcement.edge_only ?? 0 );
	const complete = handover.state === WafHandoverState.COMPLETE;

	if ( enforced === WafSource.REMOTE ) {
		return {
			kind: WafStatusKind.EDGE,
			tone: 'success',
			text: withEdgeOnly(
				COPY.edge,
				edgeOnly,
				complete && network && localSites > 0
			),
			action: null,
		};
	}

	if ( ! complete ) {
		return {
			kind: WafStatusKind.SEPARATE,
			tone: 'caution',
			text: network ? COPY.separateNetwork : COPY.separateSite,
			action: WafStatusAction.DOMAIN,
		};
	}

	let text = COPY.localSite;
	if ( network ) {
		text =
			Number( enforcement.edge_sites ?? 0 ) > 0
				? mixedText( localSites )
				: COPY.localNetwork;
	}

	return {
		kind: WafStatusKind.LOCAL,
		tone: 'info',
		text: withEdgeOnly( text, edgeOnly, true ),
		action: WafStatusAction.DOMAIN,
	};
};

// The values a settings difference names, each in its own `__()` call and chosen by
// key. The OWASP mode takes the WAF mode select's labels (`lib/owaspModes`); an
// unknown mode is shown raw.
const SWITCH_LABELS = {
	on: __( 'On' ),
	off: __( 'Off' ),
};

const REVIEW_SECTION_LABELS = {
	owasp_settings: __( 'OWASP' ),
	captcha: __( 'Under Attack Mode' ),
};

const owaspValue = ( value ) =>
	sprintf(
		/* translators: 1: OWASP mode (Off, Detection Only or Blocking), 2: paranoia level, 3: anomaly threshold. */
		__( '%1$s, paranoia level %2$d, anomaly threshold %3$d' ),
		OWASP_PROTECTION_MODE_LABELS[ value?.mode ] ??
			String( value?.mode ?? '' ),
		Number( value?.paranoia_level ?? 0 ),
		Number( value?.anomaly_threshold ?? 0 )
	);

const settingValue = ( section, value ) =>
	section === 'owasp_settings'
		? owaspValue( value )
		: SWITCH_LABELS[ value ? 'on' : 'off' ];

/**
 * The line beside the status line while the local copy keeps back zone settings
 * weaker than this server's (`GET /waf/enforcement`'s `settings_review`, see
 * `WafLocalMirror::settings_divergence()`): which settings, with both values, and the
 * fact that this server keeps its own until the operator chooses. Null when there is
 * nothing to choose, or the zone does not own the configuration. Pure, like
 * `wafStatusNotice`.
 *
 * @param {Object|undefined} enforcement `GET /waf/enforcement`.
 * @return {?{text: string}} The line.
 */
export const wafSettingsReviewNotice = ( enforcement ) => {
	const review = enforcement?.settings_review;
	if (
		enforcement?.configured !== WafSource.REMOTE ||
		! review ||
		typeof review !== 'object'
	) {
		return null;
	}

	const items = Object.keys( REVIEW_SECTION_LABELS )
		.filter( ( section ) => review[ section ] )
		.map( ( section ) =>
			sprintf(
				/* translators: 1: a firewall setting (OWASP or Under Attack Mode), 2: its value in the Trafficmind account, 3: its value on this server. */
				__(
					'%1$s (your Trafficmind account: %2$s; this server: %3$s)'
				),
				REVIEW_SECTION_LABELS[ section ],
				settingValue( section, review[ section ].zone ),
				settingValue( section, review[ section ].local )
			)
		);

	if ( items.length === 0 ) {
		return null;
	}

	return {
		text: sprintf(
			/* translators: %s: the firewall settings that differ, each with both values. */
			__(
				"Your Trafficmind account has weaker firewall settings than this server: %s. This server keeps its own until you choose which to use; using this server's settings also applies them in your Trafficmind account."
			),
			items.join( ', ' )
		),
	};
};
