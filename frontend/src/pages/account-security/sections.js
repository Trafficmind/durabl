/**
 * The sections `LoginSecurity\CustomerSurface` prints a mount point for, by their
 * `data-section` value.
 */
export const ACCOUNT_SECTIONS = {
	PASSKEYS: 'passkeys',
	TWO_FACTOR: 'two_factor',
};

/**
 * The section a container names, or null for anything this build does not draw.
 *
 * @param {string|undefined} value the container's `data-section`
 * @return {?string} an `ACCOUNT_SECTIONS` value
 */
export const accountSection = ( value ) =>
	Object.values( ACCOUNT_SECTIONS ).includes( value ) ? value : null;
