import classNames from 'classnames';
import styles from './styles.module.css';

/**
 * A field's error in a bubble beside it (Figma's field error state, 8684:75509,
 * and the Plans checkout, 12235:120259): white, 12px in, 14px text on a 16px
 * line, its arrow pointing left at the field. Positioned against the nearest
 * positioned box — by default level with its middle, 12px past its right edge;
 * a caller's class moves it through `--bubble-top` and `--bubble-left`, and
 * `--bubble-max-width` lets a long message wrap where the room beside the
 * field is short.
 *
 * @param {Object}  props
 * @param {string}  props.id            lets the field point at it (`aria-describedby`)
 * @param {string}  [props.className]   the caller's position
 * @param {boolean} [props.stack]       at every width, float under the field, its
 *                                      arrow pointing up, over what follows it and
 *                                      moving nothing — every field in a drawer or
 *                                      a modal (a drawer clips its sides); the
 *                                      field's wrapper must be positioned
 * @param {boolean} [props.above]       at every width, float over the field, its
 *                                      arrow pointing down — where nothing under
 *                                      the field leaves room for it and the box
 *                                      must keep its height, or what is under it
 *                                      must stay in sight (Tools' Whois Lookup
 *                                      panel, Import/Export's token field); the
 *                                      field's wrapper must be positioned
 * @param {boolean} [props.stackNarrow] under 1100px, drop into the flow under the
 *                                      field instead, its arrow pointing up, moving
 *                                      what follows down (the one-column checkout)
 * @param {boolean} [props.scroll]      an error that can run long — a line per
 *                                      refused entry — stops at ten lines and
 *                                      scrolls inside the bubble, which then takes
 *                                      the pointer so the wheel reaches it
 * @param {Node}    props.children      the error
 */
export const FieldBubble = ( {
	id,
	className,
	stack = false,
	above = false,
	stackNarrow = false,
	scroll = false,
	children,
} ) => (
	<span
		id={ id }
		className={ classNames(
			styles.bubble,
			stack && styles.stack,
			above && styles.above,
			stackNarrow && styles.stackNarrow,
			scroll && styles.scroll,
			className
		) }
		role="alert"
	>
		{ /* The scroller is inside the bubble, so its overflow leaves the
		     arrow drawn outside the box alone. */ }
		{ scroll ? (
			<span className={ styles.scroller }>{ children }</span>
		) : (
			children
		) }
	</span>
);
