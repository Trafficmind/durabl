// Kept free of `lib/i18n` so the settings draft, which Jest loads without the
// webpack aliases, can import it.
export const RATE_LIMIT_ACTION = 'rate_limit';

export const RATE_LIMIT_DEFAULTS = { threshold: 20, intervalMs: 10000 };

export const RATE_LIMIT_THRESHOLD = { min: 1, max: 10000 };

/**
 * The requests limit the panel accepts: a whole number capped at the maximum,
 * or 0, its default, for anything empty, negative or not a number.
 *
 * @param {*} value The draft value.
 * @return {number} The limit to send.
 */
export const toRateLimitThreshold = ( value ) => {
	const threshold = Math.trunc( Number( value ) ) || 0;

	return threshold > 0 ? Math.min( threshold, RATE_LIMIT_THRESHOLD.max ) : 0;
};

/**
 * Whether a draft requests limit can be saved as typed: a whole number from
 * {@link RATE_LIMIT_THRESHOLD}.min to {@link RATE_LIMIT_THRESHOLD}.max. Any
 * other value would be changed by {@link toRateLimitThreshold} on the way out,
 * so the screen marks it instead of saving it.
 *
 * @param {*} value The draft value.
 * @return {boolean} True when the value is within the accepted range.
 */
export const isValidRateLimitThreshold = ( value ) => {
	const threshold = '' === value || null === value ? NaN : Number( value );

	return (
		Number.isInteger( threshold ) &&
		threshold >= RATE_LIMIT_THRESHOLD.min &&
		threshold <= RATE_LIMIT_THRESHOLD.max
	);
};
