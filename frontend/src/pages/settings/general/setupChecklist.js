/**
 * The "Getting started" checklist's decisions, pure so they are tested without
 * a render: each step's done flag from wherever it is known, and the count the
 * progress bar shows.
 *
 * Three steps are the onboarding status's own (`GET /onboarding`, one signal
 * per step); four come from `GET /settings/setup` (the account's own 2FA while
 * 2FA is on installation-wide, brute force protection, scan report emails, and
 * the recommended security headers sent); one is a consent (`GET /consent`, the
 * IP reputation layer's `ip_blacklist`, the same switch Privacy and data shows).
 */

export const SetupSteps = {
	TWO_FACTOR: 'two_factor',
	BRUTE_FORCE: 'brute_force',
	FIREWALL: 'firewall',
	IP_DETECTION: 'ip_detection',
	IP_REPUTATION: 'ip_reputation',
	FIRST_SCAN: 'first_scan',
	SCAN_REPORTS: 'scan_reports',
	SECURITY_HEADERS: 'security_headers',
	// `POST /settings/setup/{step}` actions of the setup drawer alone: Getting
	// started lists neither.
	ADMIN_TWO_FACTOR: 'admin_two_factor',
	SITE_HARDENING: 'site_hardening',
};

// Each step in order, and where its done flag is read: an onboarding step key,
// a field of the setup extras or a consent.
const SOURCES = [
	{ key: SetupSteps.TWO_FACTOR, extra: 'two_factor' },
	{ key: SetupSteps.BRUTE_FORCE, extra: 'brute_force' },
	{ key: SetupSteps.FIREWALL, onboarding: 'owasp_block' },
	{ key: SetupSteps.IP_DETECTION, onboarding: 'ip_detection' },
	{ key: SetupSteps.IP_REPUTATION, consent: 'ip_blacklist' },
	{ key: SetupSteps.FIRST_SCAN, onboarding: 'first_scan' },
	{ key: SetupSteps.SCAN_REPORTS, extra: 'scan_reports' },
	{ key: SetupSteps.SECURITY_HEADERS, extra: 'security_headers' },
];

// Whether the step's source has answered at all: a step whose answer has not
// arrived (or whose read failed) is not known, which is not the same as not done.
const isKnown = ( source, onboardingSteps, extras, consents ) => {
	if ( source.consent ) {
		return undefined !== consents && null !== consents;
	}
	return source.extra
		? undefined !== extras && null !== extras
		: Array.isArray( onboardingSteps );
};

const isDone = ( source, onboarding, extras, consents ) => {
	if ( source.consent ) {
		return true === consents?.[ source.consent ]?.granted;
	}
	return source.extra
		? Boolean( extras?.[ source.extra ] )
		: Boolean( onboarding.get( source.onboarding ) );
};

/**
 * @param {Array}  [onboardingSteps] `GET /onboarding`'s `steps`, `{ key, done }`
 * @param {Object} [extras]          `GET /settings/setup`, `{ [field]: boolean }`
 * @param {Object} [consents]        `GET /consent`, `{ [agreement]: { granted } }`
 * @return {{rows: Array<{key: string, done: boolean, known: boolean}>, done: number, total: number, percent: number}}
 *   the checklist — a step whose answer has not arrived is not done, and not
 *   `known` either: the screen offers it no action
 */
export const setupChecklist = ( onboardingSteps, extras, consents ) => {
	const onboarding = new Map(
		( Array.isArray( onboardingSteps ) ? onboardingSteps : [] ).map(
			( step ) => [ step.key, Boolean( step.done ) ]
		)
	);
	const rows = SOURCES.map( ( source ) => ( {
		key: source.key,
		done: isDone( source, onboarding, extras, consents ),
		known: isKnown( source, onboardingSteps, extras, consents ),
	} ) );
	const done = rows.filter( ( row ) => row.done ).length;

	return {
		rows,
		done,
		total: rows.length,
		percent: Math.round( ( done / rows.length ) * 100 ),
	};
};

// How a firewall action here reports: where the Block mode runs, by
// `GET /waf/enforcement`.
export const FirewallOutcomes = {
	APPLIED: 'applied',
	PENDING_EDGE: 'pendingEdge',
	SAVED: 'saved',
};

/**
 * How a confirmed firewall action reports: saved
 * while `GET /waf/enforcement` has not answered (the mode may have gone to the
 * cloud alone), pending edge while the local firewall does not follow the cloud
 * yet (`lib/pendingEdge`'s `isPendingEdge()`), applied otherwise.
 *
 * @param {Object|undefined} enforcement `GET /waf/enforcement`, if it answered
 * @param {boolean}          pendingEdge `isPendingEdge( enforcement )`
 * @return {string} one of `FirewallOutcomes`
 */
export const firewallOutcome = ( enforcement, pendingEdge ) => {
	if ( ! enforcement ) {
		return FirewallOutcomes.SAVED;
	}
	return pendingEdge
		? FirewallOutcomes.PENDING_EDGE
		: FirewallOutcomes.APPLIED;
};

/**
 * Whether the security headers step was refused by the essential policy's rules
 * (`400 security_headers_invalid`): on a policy already on, a ticked row the step
 * does not touch — X-XSS-Protection — holds a value the server refuses. Only the
 * Security headers tab can correct it, so this failure leads there; any other
 * one is the shared error toast's.
 *
 * @param {Object} [error] the failed action's error
 * @return {boolean} the refusal leads to the Security headers tab
 */
export const securityHeadersRefused = ( error ) =>
	'security_headers_invalid' === error?.code;

// Mirrors `OnboardingService::DETECTION_*`: what a detection round-trip found.
export const DetectionOutcomes = {
	DETECTED: 'detected',
	NOT_FOUND: 'not_found',
	UNAVAILABLE: 'unavailable',
};

/**
 * Whether the visitor-IP step leads to its page instead of running the detection
 * here: the detection run here found no header or could not run, or one run
 * earlier found none — the onboarding status then reports the pending step as not
 * `applicable` (`OnboardingService::applicable()`), since another run gives the
 * same answer until the proxy setup changes.
 *
 * @param {Array}   [onboardingSteps] `GET /onboarding`'s `steps`
 * @param {?string} [outcome]         the detection run on this screen, if any
 * @return {boolean} the step offers the IP Detection page
 */
export const ipDetectionNeedsPage = ( onboardingSteps, outcome ) => {
	if (
		DetectionOutcomes.NOT_FOUND === outcome ||
		DetectionOutcomes.UNAVAILABLE === outcome
	) {
		return true;
	}
	const step = Array.isArray( onboardingSteps )
		? onboardingSteps.find( ( item ) => 'ip_detection' === item.key )
		: undefined;

	return Boolean( step && ! step.done && false === step.applicable );
};

/**
 * Whether a scan is running, by the scan status the app polls: `is_locked` is
 * the backend's authoritative signal, the raw status can lag behind it.
 *
 * @param {Object} [scanStatus] `GET /scanner/status`
 * @return {boolean} a scan is running
 */
export const scanRunning = ( scanStatus ) =>
	Boolean( scanStatus?.is_locked ) || 'running' === scanStatus?.status;

// What a step's mark says: done, still to do, or not known yet.
export const StepStatuses = {
	DONE: 'done',
	TODO: 'todo',
	UNKNOWN: 'unknown',
};

// The control at the end of a step's row.
export const StepControls = {
	NONE: 'none',
	CHEVRON_BUTTON: 'chevron_button',
	CHEVRON_LINK: 'chevron_link',
	TOGGLE: 'toggle',
};

/**
 * @param {{done: boolean, known: boolean}} step a checklist row
 * @return {string} one of `StepStatuses`
 */
export const stepStatus = ( step ) =>
	( ! step.known && StepStatuses.UNKNOWN ) ||
	( step.done ? StepStatuses.DONE : StepStatuses.TODO );

/**
 * Which control a step's row ends with (Settings design, Figma 11057:272157). A
 * step with a switch (`toggle`) always shows it, done or not, since the switch
 * both does and undoes the step; it draws its own unknown state while its read
 * has not answered. Every other step, done or still to do, ends with a chevron
 * to where it is done: its Settings tab (`onClick`) or its page (`href`).
 * Nothing is offered for a step whose source has not answered, nor for a step
 * whose page this screen does not have.
 *
 * @param {Object}   step           a checklist row with its copy and handlers
 * @param {boolean}  step.known     its source has answered
 * @param {string}   [step.href]    its page
 * @param {Function} [step.onClick] opens its tab
 * @param {Object}   [step.toggle]  its switch
 * @return {string} one of `StepControls`
 */
export const stepControl = ( step ) => {
	if ( step.toggle ) {
		return StepControls.TOGGLE;
	}
	if ( ! step.known ) {
		return StepControls.NONE;
	}
	if ( step.onClick ) {
		return StepControls.CHEVRON_BUTTON;
	}
	return step.href ? StepControls.CHEVRON_LINK : StepControls.NONE;
};
