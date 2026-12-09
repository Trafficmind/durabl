import { ErrorKind } from 'lib/apiError';
import { __ } from 'lib/i18n';

const isBool = ( value ) => 'boolean' === typeof value;
const isStringList = ( value ) =>
	Array.isArray( value ) &&
	value.every( ( item ) => 'string' === typeof item );

const isRole = ( row ) =>
	'string' === typeof row?.role &&
	'string' === typeof row.title &&
	'string' === typeof row.policy &&
	isStringList( row.allowed_policies );

const isMethod = ( data ) =>
	isBool( data.enabled ) &&
	isBool( data.grace_period_supported ) &&
	Array.isArray( data.roles ) &&
	data.roles.every( isRole ) &&
	isStringList( data.current_user_roles );

// `GET`/`PUT /login-security/settings`: which sign-in methods the installation offers.
export const isMethodSwitches = ( data ) =>
	isBool( data?.passkeys_enabled ) && isBool( data?.two_factor_enabled );

// Mirrors PublicSuffixListService::summary(); the list itself is never sent.
const isSuffixListSummary = ( value ) =>
	'string' === typeof value?.source &&
	( null === value.list_version || 'string' === typeof value.list_version ) &&
	( null === value.updated_at || 'string' === typeof value.updated_at );

export const isPasskeysSettings = ( data ) =>
	isMethod( data ) &&
	isBool( data.has_passkeys ) &&
	'string' === typeof data.automatic_rp_id &&
	'string' === typeof data.effective_rp_id &&
	'string' === typeof data.rp_id_override &&
	( null === data.rp_id_override_warning ||
		'string' === typeof data.rp_id_override_warning ) &&
	isStringList( data.allowed_hostnames ) &&
	'string' === typeof data.sign_count_mode &&
	isSuffixListSummary( data.public_suffix_list );

export const isTwoFactorSettings = ( data ) =>
	isMethod( data ) &&
	isBool( data.remember_device ) &&
	isBool( data.xmlrpc_requires_2fa );

const isRequiredRoles = ( value ) => null === value || isStringList( value );

export const isGeneralSettings = ( data ) =>
	Number.isInteger( data.grace_period_days ) &&
	isStringList( data.allowlist ) &&
	isBool( data.xmlrpc_auth_disabled ) &&
	isBool( data.last_login_column ) &&
	isBool( data.new_device_alert ) &&
	isRequiredRoles( data.required_roles?.passkeys ) &&
	isRequiredRoles( data.required_roles?.two_factor ) &&
	'object' === typeof data.role_titles &&
	null !== data.role_titles;

export const isIntegrationsSettings = ( data ) =>
	isBool( data?.woocommerce ) &&
	isBool( data.account_menus ) &&
	isBool( data.stacked_layout ) &&
	isBool( data.shortcodes );

// Mirrors CustomLoginSettings::OLD_ADDRESS_BEHAVIORS.
export const OLD_ADDRESS_BEHAVIORS = [ 'not_found', 'home', 'redirect' ];

const isStringOrNull = ( value ) => null === value || 'string' === typeof value;

// `GET`/`PUT /login-security/settings/custom-login` (`CustomLoginService::state()`).
export const isCustomLoginSettings = ( data ) =>
	isBool( data?.enabled ) &&
	'string' === typeof data.login_path &&
	'string' === typeof data.registration_path &&
	OLD_ADDRESS_BEHAVIORS.includes( data.old_address_behavior ) &&
	'string' === typeof data.redirect_url &&
	'string' === typeof data.address_prefix &&
	isStringOrNull( data.login_url ) &&
	isStringOrNull( data.registration_url ) &&
	isBool( data.registration_open ) &&
	isBool( data.multisite ) &&
	isBool( data.disabled_by_constant ) &&
	isBool( data.host_mismatch );
// Mirrors LoginHardening::COMPROMISED_MODES.
export const COMPROMISED_PASSWORD_MODES = [ 'off', 'admins', 'publishers' ];

// Mirrors LoginHardening::STRONG_MODES.
export const STRONG_PASSWORD_MODES = [
	'off',
	'admins',
	'admins_publishers',
	'all',
];

const LOGIN_LIMIT_BOOLEANS = [
	'enabled',
	'lock_invalid_usernames',
	'mask_login_errors',
	'prevent_user_enumeration',
	'reserve_admin_username',
	'disable_application_passwords',
	'block_missing_headers',
	'check_passwords_on_update',
	'share_login_failures',
	'block_page_branding',
	'always_show_login_security',
];

const LOGIN_LIMIT_INTEGERS = [
	'max_attempts',
	'max_resets',
	'count_window_minutes',
	'lockout_minutes',
];

// `GET`/`PUT /login-limit`: the brute force settings.
export const isLoginLimitSettings = ( data ) =>
	LOGIN_LIMIT_BOOLEANS.every( ( key ) => isBool( data?.[ key ] ) ) &&
	LOGIN_LIMIT_INTEGERS.every( ( key ) =>
		Number.isInteger( data?.[ key ] )
	) &&
	isStringList( data?.blocked_usernames ) &&
	COMPROMISED_PASSWORD_MODES.includes( data.block_compromised_passwords ) &&
	COMPROMISED_PASSWORD_MODES.includes( data.check_compromised_on_login ) &&
	STRONG_PASSWORD_MODES.includes( data.enforce_strong_passwords ) &&
	'string' === typeof data.block_message;

const isCount = ( value ) => Number.isInteger( value ) && value >= 0;

export const isRecaptchaSettings = ( data ) =>
	isBool( data?.enabled ) &&
	'string' === typeof data.site_key &&
	isBool( data.secret_key_set ) &&
	'number' === typeof data.threshold &&
	data.threshold >= 0.1 &&
	data.threshold <= 1 &&
	isBool( data.test_mode ) &&
	isBool( data.active );

export const isRecaptchaStats = ( data ) =>
	Array.isArray( data?.buckets ) &&
	11 === data.buckets.length &&
	data.buckets.every(
		( bucket ) =>
			'string' === typeof bucket?.score && isCount( bucket.hits )
	);

/**
 * Passes an answer of the expected shape through and throws for anything else, so
 * a malformed 200 reads as a failed request and never as a plausible
 * "protection off".
 *
 * @param {Function} isValid the shape check
 * @return {Function} the check, for a `.then()`
 */
export const requireShape = ( isValid ) => ( data ) => {
	if ( ! isValid( data ) ) {
		throw {
			code: 'invalid_login_security_response',
			message: __( 'Unexpected server response' ),
			data: { status: 500, kind: ErrorKind.INTERNAL },
		};
	}
	return data;
};

/**
 * A section's `queryFn`: the read through {@see requireShape}. Anything but an
 * available, well-formed answer — a missing route included — fails the read,
 * so the page banner reports it instead of the tab waiting on it for good.
 *
 * @param {Function} request the API call
 * @param {Function} isValid the shape check for an available answer
 * @return {Function} the query function
 */
export const readSettings = ( request, isValid ) => async () =>
	requireShape(
		( answer ) => true === answer?.available && isValid( answer )
	)( await request() );
