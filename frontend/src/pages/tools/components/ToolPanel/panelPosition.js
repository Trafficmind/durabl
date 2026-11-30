// Kept clear of the viewport edges, and below the fixed wp-admin bar.
export const EDGE = 8;
export const ADMIN_BAR = 32;
// Enough of the header always stays on screen to drag the panel back.
export const HEADER_GRIP = 56;

/**
 * Where a dragged panel may sit: its left edge inside the viewport (as far as
 * its width allows) and its header never above the admin bar or below the
 * bottom of the screen.
 *
 * @param {{left: number, top: number}}     position the wanted top-left corner
 * @param {{width: number}}                 panel    the panel's size
 * @param {{width: number, height: number}} viewport the window's size
 * @return {{left: number, top: number}} the corner it may take
 */
export const clampPosition = ( position, panel, viewport ) => {
	const maxLeft = Math.max( EDGE, viewport.width - panel.width - EDGE );
	const maxTop = Math.max( ADMIN_BAR + EDGE, viewport.height - HEADER_GRIP );
	return {
		left: Math.round(
			Math.min( Math.max( position.left, EDGE ), maxLeft )
		),
		top: Math.round(
			Math.min( Math.max( position.top, ADMIN_BAR + EDGE ), maxTop )
		),
	};
};

/**
 * Where a panel first opens: against the right edge, below the page header,
 * each later one stepped down and left so none hides another completely.
 *
 * @param {number} order    how many panels were already open (0 for the first)
 * @param {number} width    the panel's width
 * @param {Object} viewport the window's size
 * @return {{left: number, top: number}} the corner it opens at
 */
export const initialPosition = ( order, width, viewport ) =>
	clampPosition(
		{
			left: viewport.width - width - 24 - order * 32,
			top: 120 + order * 32,
		},
		{ width },
		viewport
	);
