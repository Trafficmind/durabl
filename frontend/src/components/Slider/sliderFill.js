/**
 * How far along its track a slider's value sits, as a fraction from 0 to 1.
 *
 * The slider paints its fill up to the thumb's centre from this number, so it
 * is clamped to the track (a value outside `min`–`max` would otherwise paint
 * past either end) and an empty or unreadable range reads as an empty track.
 *
 * @param {number|string} value
 * @param {number}        min
 * @param {number}        max
 * @return {number} 0 at `min`, 1 at `max`
 */
export const sliderFill = ( value, min, max ) => {
	const span = Number( max ) - Number( min );
	const fraction = ( Number( value ) - Number( min ) ) / span;
	if ( ! Number.isFinite( fraction ) || span <= 0 ) {
		return 0;
	}
	return Math.min( 1, Math.max( 0, fraction ) );
};
