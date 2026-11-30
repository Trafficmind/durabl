/**
 * What the account's roles make of a sign-in method, as the Passkeys and 2FA answers
 * report it (`policy`, `requirement` — see `MethodRequirement::describe()`). Pure, so
 * both tabs read the facts the same way and the decisions are testable without
 * rendering.
 */

export const METHOD_POLICY = {
	DISABLED: 'disabled',
	OPTIONAL: 'optional',
	REQUIRED: 'required',
};

/** The method keys `requirement.methods` carries (`EnrollmentStatsProvider`). */
export const REQUIRED_METHOD = {
	PASSKEYS: 'passkeys',
	TWO_FACTOR: 'two_factor',
};

/** Which method(s) a requirement panel speaks of. */
export const PANEL_METHODS = {
	PASSKEYS: 'passkeys',
	TWO_FACTOR: 'two_factor',
	EITHER: 'either',
};

/** What a requirement panel says. */
export const PANEL_STATE = {
	// Inside the grace period: the absolute deadline is known.
	GRACE: 'grace',
	// Owed, with no date to plan around (never started, or past and not enforced).
	OWED: 'owed',
	// Past the deadline and enforced: the next sign-in is refused.
	LOCKED: 'locked',
};

/**
 * Whether the account's roles withdraw this method. Strictly `disabled`: an answer
 * still in flight, one that failed, or one from a backend that does not report the
 * field must never take controls away.
 *
 * Withdrawn closes only what creates a credential — what is on file stays listable
 * and removable, exactly as the routes have it.
 *
 * @param {Object|undefined} data the tab's GET answer
 * @return {boolean} true when the role policy is `disabled`
 */
export const methodWithdrawn = ( data ) =>
	METHOD_POLICY.DISABLED === data?.policy;

/**
 * The requirement panel a tab shows for its own method, or null.
 *
 * Shown only while something is owed **and** this tab's method is one the role
 * requires — a passkey-only requirement is not the 2FA tab's to announce. Where the role
 * requires both, two-factor authentication settles it, or a passkey once the account's
 * password sign-in is off (`MethodRequirement::for_user()`), and the panel says so on
 * both tabs.
 *
 * The deadline is the server's own wording of it (`deadline_text`: the site's date and
 * time format, in the site's time zone), so the panel names the date
 * `Admin\MethodRequirementNotice` prints rather than the browser's reading of it. An
 * answer without one has no date to announce.
 *
 * @param {Object|undefined} requirement `requirement` from the GET answer
 * @param {string}           method      a `REQUIRED_METHOD` value
 * @return {{state: string, methods: string, deadline: ?string}|null} the panel
 */
export const requirementPanel = ( requirement, method ) => {
	if ( true !== requirement?.owed ) {
		return null;
	}

	const methods = Array.isArray( requirement.methods )
		? requirement.methods
		: [];

	if ( ! methods.includes( method ) ) {
		return null;
	}

	const both =
		methods.includes( REQUIRED_METHOD.PASSKEYS ) &&
		methods.includes( REQUIRED_METHOD.TWO_FACTOR );
	const deadline =
		Number.isFinite( requirement.deadline ) &&
		requirement.deadline > 0 &&
		'string' === typeof requirement.deadline_text &&
		'' !== requirement.deadline_text
			? requirement.deadline_text
			: null;

	let state = PANEL_STATE.OWED;
	if ( true === requirement.locks_out ) {
		state = PANEL_STATE.LOCKED;
	} else if ( null !== deadline ) {
		state = PANEL_STATE.GRACE;
	}

	return {
		state,
		methods: both ? PANEL_METHODS.EITHER : method,
		deadline: PANEL_STATE.GRACE === state ? deadline : null,
	};
};
