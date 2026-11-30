/**
 * Series toggles shown in the header (Figma): at most three, the rest behind
 * "+N More" so a long list never crowds out the title.
 */
export const HEADER_SERIES = 3;

/**
 * Which toggles the header draws and which go behind "+N More": the first
 * `HEADER_SERIES`, or fewer when the header is too narrow for them (`fit`, the
 * measured count; `null` while unmeasured). Width only ever lowers the ceiling.
 *
 * @param {Array}   series every series toggle, in order
 * @param {?number} fit    how many fit the header's row
 * @return {{ headerSeries: Array, moreSeries: Array }} drawn and hidden toggles
 */
export const headerSplit = ( series, fit ) => {
	const count = Math.min( HEADER_SERIES, fit ?? HEADER_SERIES );
	return {
		headerSeries: series.slice( 0, count ),
		moreSeries: series.slice( count ),
	};
};
