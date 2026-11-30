// What marks a field invalid: `aria-invalid` on a text field, a checkbox or a
// listbox's input, `data-invalid` where ARIA does not allow `aria-invalid` (a
// select's trigger button, the WAF expression preview).
const INVALID = '[aria-invalid="true"], [data-invalid="true"]';

const FOCUSABLE =
	'input:not([type="hidden"]):not([disabled]), textarea:not([disabled]), select:not([disabled]), button:not([disabled]), [tabindex]';

// Where the user is busy: typing in a field, or choosing in an open menu or
// list.
const BUSY =
	'input, textarea, select, [contenteditable=""], [contenteditable="true"]';
const OPEN_LIST = '[role="menu"], [role="listbox"]';

/**
 * The focused element as the form's own tree sees it: on a shadow-DOM page
 * `document.activeElement` is the shadow host while the focus is inside the
 * page, and the element outside it while it is not.
 *
 * @param {Element} container the form
 * @return {Element|null} the focused element
 */
const activeElementFor = ( container ) => {
	const root = container.getRootNode();
	const doc = container.ownerDocument;
	if ( root !== doc && doc.activeElement !== root.host ) {
		return doc.activeElement;
	}
	return root.activeElement;
};

/**
 * Whether the user has gone on to something else outside the form while its
 * save was on its way: typing in another field, or choosing in an open menu
 * or list — or whether another form's refused field already holds the focus
 * (one save bar's Save refusing several forms: the first keeps it, even on a
 * select's trigger, which is a button). A button outside the form is not that
 * otherwise — it is where a save bar's Save sits — and neither is the surface
 * around the form (a `Dialog` or `Drawer` holds the focus itself on opening,
 * and Safari leaves it there on a button click) or the page (a button
 * disabled while its save runs drops the focus there).
 *
 * @param {Element} container the form
 * @return {boolean} whether the focus is busy elsewhere
 */
const focusIsBusyElsewhere = ( container ) => {
	const active = activeElementFor( container );
	if (
		! active ||
		container.contains( active ) ||
		active.contains( container )
	) {
		return false;
	}
	return (
		active.matches( BUSY ) ||
		!! active.closest( INVALID ) ||
		!! active.closest( OPEN_LIST )
	);
};

/**
 * Moves the focus to the first invalid field of a form, in document order,
 * after a submit the form refused: its own check, or a server refusal naming
 * the field. Keyboard and screen-reader users land on the field and hear its
 * label and message (`aria-describedby`), and a field scrolled out of a drawer
 * comes into view. A field that cannot take the focus itself (a tag input's
 * shell) passes it to its first control. Nothing moves while the user is busy
 * outside the form — a server's answer arrives late — or once the form is
 * gone.
 *
 * @param {Element|null} container the form, the element holding its fields, or
 *                                 the one field
 * @return {boolean} whether a field took the focus
 */
export const focusFirstInvalid = ( container ) => {
	if ( ! container?.isConnected || focusIsBusyElsewhere( container ) ) {
		return false;
	}
	// The container may be the field itself (a lone text input's own ref).
	const marked = container.matches( INVALID )
		? [ container ]
		: container.querySelectorAll( INVALID );
	for ( const field of marked ) {
		const target = field.matches( FOCUSABLE )
			? field
			: field.querySelector( FOCUSABLE );
		if ( target ) {
			target.focus();
			return true;
		}
	}
	return false;
};
