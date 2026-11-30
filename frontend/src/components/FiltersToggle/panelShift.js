/**
 * Space kept between an open panel and the edge of the screen: the 16px side
 * gutter of the admin pages on a phone.
 */
export const PANEL_GUTTER = 16;

/**
 * How far a panel must move sideways so it stays on screen. The panel hangs
 * from one side of its toggle (`align`), so on a phone a toggle near the
 * left edge pushes a right-anchored panel past it, and the other way round;
 * in a narrow desktop window a panel centred under a toggle near the right
 * edge overhangs it. A panel wider than the space between the gutters starts
 * at the left gutter.
 *
 * @param {Object}                  geometry
 * @param {number}                  geometry.anchorLeft    toggle's left edge, in px
 * @param {number}                  geometry.anchorRight   toggle's right edge, in px
 * @param {number}                  geometry.width         panel width, in px
 * @param {number}                  geometry.viewportWidth viewport width, in px
 * @param {'left'|'right'|'center'} geometry.align         side the panel hangs from,
 *                                                         or centred under the toggle
 * @param {number}                  [geometry.gutter]      space kept from each edge
 * @return {number} Offset in whole px; positive moves the panel right.
 */
export const panelShift = ( {
	anchorLeft,
	anchorRight,
	width,
	viewportWidth,
	align,
	gutter = PANEL_GUTTER,
} ) => {
	let left = anchorRight - width;
	if ( 'left' === align ) {
		left = anchorLeft;
	} else if ( 'center' === align ) {
		left = ( anchorLeft + anchorRight - width ) / 2;
	}
	const right = left + width;
	let shift = 0;

	if ( left < gutter || width > viewportWidth - 2 * gutter ) {
		shift = gutter - left;
	} else if ( right > viewportWidth - gutter ) {
		shift = viewportWidth - gutter - right;
	}

	return Math.round( shift );
};
