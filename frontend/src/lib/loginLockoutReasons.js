import { __ } from 'lib/i18n';

// Why a client was locked out — `LoginLimiter::REASON_*`. Shared by Login
// Security → Activity (the failed attempt and Blocked users) and Live Traffic.
export const LOGIN_LOCKOUT_REASON_LABELS = {
	failures: __( 'Too many failed sign-ins' ),
	resets: __( 'Too many password reset requests' ),
	unknown_username: __( 'Unknown or blocked username' ),
	shared_bruteforce: __( 'Shared brute-force intelligence' ),
};

/**
 * The label of a lockout reason: `null` for none, and a neutral label for a
 * reason this build does not know, never the stored text itself.
 *
 * @param {*} reason the reason as the backend stored it
 * @return {string|null} the label
 */
export const loginLockoutReasonLabel = ( reason ) => {
	if ( 'string' !== typeof reason || '' === reason ) {
		return null;
	}
	return (
		LOGIN_LOCKOUT_REASON_LABELS[ reason ] ??
		__( 'Other sign-in protection' )
	);
};
