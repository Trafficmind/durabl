// `data-row-control` marks a group of a row's own controls whose gaps and
// texts (a field's frame, a unit, an inline label) are not the row's either.
const OWN_CONTROLS =
	'button, a, input, select, textarea, label, [data-row-control]';

/**
 * Whether a click on a row belongs to the row: not to one of its own controls
 * (a switch, a button, a link, a field), and not the end of a text selection.
 *
 * @param {MouseEvent} event the click on the row
 * @return {boolean} true when the row should act on it
 */
export const isRowClick = ( event ) =>
	! event.target.closest( OWN_CONTROLS ) &&
	! event.currentTarget.ownerDocument.defaultView.getSelection().toString();

/**
 * A row's `onClick`: calls `action` only for a click the row owns.
 *
 * @param {Function} [action] what the row does, e.g. flip its switch
 * @return {Function|undefined} the handler, or nothing without an action
 */
export const rowClickHandler = ( action ) =>
	action
		? ( event ) => {
				if ( isRowClick( event ) ) {
					action( event );
				}
		  }
		: undefined;

/**
 * A row's `onMouseDown`: a double or triple click outside the row's own
 * controls toggles the row again instead of selecting a word or a line.
 *
 * @param {MouseEvent} event the mouse-down on the row
 */
export const keepWordsUnselected = ( event ) => {
	if ( event.detail > 1 && ! event.target.closest( OWN_CONTROLS ) ) {
		event.preventDefault();
	}
};

/**
 * The props that make an element a clickable row: the click, the double-click
 * guard and the `data-switch-row` marker the shared `Toggle` lights its hover
 * from. Spread them on the row; nothing is added without an action.
 *
 * @param {Function} [action] what the row does
 * @return {Object} props for the row element
 */
export const clickableRowProps = ( action ) =>
	action
		? {
				onClick: rowClickHandler( action ),
				onMouseDown: keepWordsUnselected,
				'data-switch-row': '',
		  }
		: {};
