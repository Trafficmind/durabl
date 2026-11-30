/**
 * The names the security header policies share: the policies, the kinds of
 * row and the codes a row is refused with. Apart from the rules
 * (`securityHeaders.js`), because each policy's rows (`policies/*.js`) name
 * the kinds and the rules read those rows.
 *
 * A policy is `{ enabled, fields: { [key]: { send, value } } }`: `enabled` is
 * the card's switch, `send` a row's tick, `value` its value.
 */

// The policies in the order of the cards — the server's
// `SecurityHeaderSettings::POLICIES`.
export const HeaderPolicies = {
	ESSENTIAL: 'essential',
	HSTS: 'hsts',
	PERMISSIONS: 'permissions',
	CSP: 'csp',
	CROSS_ORIGIN: 'cross_origin',
	CORS: 'cors',
};

export const FieldKinds = {
	TEXT: 'text',
	CHOICES: 'choices',
	SWITCH: 'switch',
	SECONDS: 'seconds',
	// One value the row always sends: shown, not edited.
	FIXED: 'fixed',
	// One value picked from a list.
	SELECT: 'select',
	// A directive the tick alone adds; its value is always `true`.
	FLAG: 'flag',
	// A list of sources, one chip each.
	CHIPS: 'chips',
};

export const FieldErrors = {
	REQUIRED: 'required',
	ORIGIN: 'origin',
	SECONDS: 'seconds',
	SEPARATOR: 'separator',
	HEADER_NAME: 'header_name',
	CHARACTER: 'character',
	CREDENTIALS_WILDCARD: 'credentials_wildcard',
	CHOICE: 'choice',
	UNSAFE_REFERRER: 'unsafe_referrer',
	SYNTAX: 'syntax',
	PRELOAD_REQUIREMENTS: 'preload_requirements',
	DUPLICATE_FEATURE: 'duplicate_feature',
	NONE_COMBINED: 'none_combined',
	UNQUOTED_KEYWORD: 'unquoted_keyword',
	TOO_MANY: 'too_many',
	ANCESTOR_SOURCE: 'ancestor_source',
	// A CSP source longer than the server takes. The server has no row code
	// for it: it refuses the whole body as malformed (`accepts()`).
	TOO_LONG: 'too_long',
};
