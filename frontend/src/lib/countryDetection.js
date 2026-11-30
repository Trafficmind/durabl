import { __ } from './i18n';

// What the "Country detection" consent (`geo_ip`) disarms when it is off. Without
// it `GeoIpResolver::country_for()` resolves no visitor country, so the local
// firewall's country rules never match and the local country reports stay empty.
// `GET /installation/status` carries the consent as `country_detection`.

// Each string in its own `__()` call, never `cond ? __( a ) : __( b )`: Terser
// folds that into `__( cond ? a : b )`, which no extractor can read.
const RULES_MESSAGE = __(
	'Country rules are not enforced while Country detection is off'
);
const PRIVACY_ACTION = __( 'Open Privacy and data' );
const ASK_ADMINISTRATOR = __(
	'Ask your network administrator to turn on Country detection'
);
const REPORTS_TITLE = __( 'Country detection is required' );
const REPORTS_DESCRIPTION = __(
	'Enable Country detection in Settings → General → Privacy and data to see visitor countries'
);
// The Dashboard's Top countries card: the title already names Country detection.
const DASHBOARD_ASK_ADMINISTRATOR = __(
	'Ask your network administrator to enable it'
);
const DASHBOARD_DESCRIPTION = __(
	'Enable it in Settings → General → Privacy and data'
);

/**
 * Whether the consent is known to be off. An absent flag (an older backend or
 * bootstrap) reads as on, which is what the screens showed before it existed.
 *
 * @param {?Object} status `GET /installation/status` body (or its bootstrap).
 * @return {boolean} The consent is off.
 */
export const countryDetectionOff = ( status ) =>
	status?.country_detection === false;

/**
 * Whether a country report on this screen is empty because of the consent rather
 * than for lack of traffic: the consent is off and the reports read the local
 * aggregates. The edge resolves countries itself, so a remote report is unaffected.
 *
 * @param {?Object} status `GET /installation/status` body (or its bootstrap).
 * @return {boolean} The country reports need the consent.
 */
export const countryReportsNeedConsent = ( status ) =>
	countryDetectionOff( status ) && status?.analytics_source === 'local';

/**
 * Whether the country rules on the WAF page are inert: the consent is off and the
 * rules on screen run on this server — the local pipeline enforces (`enforced:
 * local`), or the configuration is the local one (`configured: local`). The page
 * shows one set, mirrored into the local tables once a zone is bound, so that set
 * is the one the local pipeline matches. At the edge countries are resolved
 * there, so the consent does not matter.
 *
 * @param {?Object} status      `GET /installation/status` body (or its bootstrap).
 * @param {?Object} enforcement `GET /waf/enforcement`, undefined while loading.
 * @return {boolean} The country rules on screen are not enforced.
 */
export const countryRulesUnenforced = ( status, enforcement ) =>
	countryDetectionOff( status ) &&
	( enforcement?.enforced === 'local' ||
		enforcement?.configured === 'local' );

/**
 * The warning a country rule surface shows while {@see countryRulesUnenforced}
 * holds. The consent is the network's, so only a screen that manages the network
 * gets the link to it; any other screen is told who can turn it on.
 *
 * @param {boolean} managesNetwork `canManageNetwork()`.
 * @param {string}  settingsUrl    Settings → General, from `adminUrls.settings`.
 * @return {{message: string, hint: ?string, actionLabel: ?string, href: ?string}} Notice copy.
 */
export const countryRulesNotice = ( managesNetwork, settingsUrl ) => ( {
	message: RULES_MESSAGE,
	hint: managesNetwork ? null : ASK_ADMINISTRATOR,
	actionLabel: managesNetwork ? PRIVACY_ACTION : null,
	// Settings → General's Privacy and data card scrolls itself into view.
	href: managesNetwork ? `${ settingsUrl }#privacy` : null,
} );

/**
 * The empty state a country report shows while {@see countryReportsNeedConsent}
 * holds, worded for who can act on it.
 *
 * @param {boolean} managesNetwork `canManageNetwork()`.
 * @return {{title: string, description: string}} Empty-state copy.
 */
export const countryReportsEmptyCopy = ( managesNetwork ) => ( {
	title: REPORTS_TITLE,
	description: managesNetwork ? REPORTS_DESCRIPTION : ASK_ADMINISTRATOR,
} );

/**
 * {@see countryReportsEmptyCopy} for the Dashboard's Top countries card, whose
 * shorter description refers to the title instead of repeating it.
 *
 * @param {boolean} managesNetwork `canManageNetwork()`.
 * @return {{title: string, description: string}} Empty-state copy.
 */
export const countryDashboardEmptyCopy = ( managesNetwork ) => ( {
	title: REPORTS_TITLE,
	description: managesNetwork
		? DASHBOARD_DESCRIPTION
		: DASHBOARD_ASK_ADMINISTRATOR,
} );
