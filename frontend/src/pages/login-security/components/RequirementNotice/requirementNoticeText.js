import { __, sprintf } from 'lib/i18n';

import { PANEL_METHODS, PANEL_STATE } from '../../accountPolicy';

// The sentences `Admin\MethodRequirementNotice` prints in wp-admin, so the notice and
// these tabs say the same thing about the same account. Looked up from tables, never
// chosen by a ternary: the extractor reads the minified bundle, where a folded choice
// between two `__()` calls loses both strings.
const LOCKED_TEXT = {
	[ PANEL_METHODS.PASSKEYS ]: __(
		'Your role requires a passkey to sign in, and this account does not have one. You will not be able to sign in again until you add one.'
	),
	[ PANEL_METHODS.TWO_FACTOR ]: __(
		'Your role requires two-factor authentication, and this account does not have it. You will not be able to sign in again until you set it up.'
	),
	[ PANEL_METHODS.EITHER ]: __(
		'Your role requires two-factor authentication, or a passkey with password sign-in turned off, and this account has neither. You will not be able to sign in again until you set one up.'
	),
};

const OWED_TEXT = {
	[ PANEL_METHODS.PASSKEYS ]: __(
		'Your role requires a passkey to sign in, and this account does not have one'
	),
	[ PANEL_METHODS.TWO_FACTOR ]: __(
		'Your role requires two-factor authentication, and this account does not have it set up'
	),
	[ PANEL_METHODS.EITHER ]: __(
		'Your role requires two-factor authentication, or a passkey with password sign-in turned off, and this account has neither'
	),
};

// One formatter per method, each a `sprintf` over its own literal (`%s`: the deadline).
const GRACE_TEXT = {
	[ PANEL_METHODS.PASSKEYS ]: ( when ) =>
		sprintf(
			/* translators: %s: date and time the requirement starts, in the site's format. */
			__(
				'Your role will require a passkey to sign in from %s. This account does not have one yet.'
			),
			when
		),
	[ PANEL_METHODS.TWO_FACTOR ]: ( when ) =>
		sprintf(
			/* translators: %s: date and time the requirement starts, in the site's format. */
			__(
				'Your role will require two-factor authentication from %s. This account does not have it set up yet.'
			),
			when
		),
	[ PANEL_METHODS.EITHER ]: ( when ) =>
		sprintf(
			/* translators: %s: date and time the requirement starts, in the site's format. */
			__(
				'Your role will require two-factor authentication, or a passkey with password sign-in turned off, from %s. This account has neither yet.'
			),
			when
		),
};

const FIXED_TEXT = {
	[ PANEL_STATE.LOCKED ]: LOCKED_TEXT,
	[ PANEL_STATE.OWED ]: OWED_TEXT,
};

// Red only where the next sign-in is refused, as in wp-admin.
const VARIANT = {
	[ PANEL_STATE.LOCKED ]: 'danger',
	[ PANEL_STATE.GRACE ]: 'warning',
	[ PANEL_STATE.OWED ]: 'warning',
};

/**
 * The sentence for a requirement panel — `Admin\MethodRequirementNotice`'s, with the
 * deadline exactly as the server words it there (the site's format and time zone).
 *
 * @param {{state: string, methods: string, deadline: ?string}} panel from `requirementPanel()`
 * @return {string} the sentence, or '' for a panel this build cannot word
 */
export const requirementNoticeText = ( panel ) => {
	// Both branches read a table, so no `__()` call sits in a conditional.
	const text =
		PANEL_STATE.GRACE === panel.state
			? GRACE_TEXT[ panel.methods ]?.( panel.deadline )
			: FIXED_TEXT[ panel.state ]?.[ panel.methods ];

	return text ?? '';
};

/**
 * @param {{state: string}} panel from `requirementPanel()`
 * @return {'danger'|'warning'} the banner's colour
 */
export const requirementNoticeVariant = ( panel ) =>
	VARIANT[ panel.state ] ?? 'warning';
