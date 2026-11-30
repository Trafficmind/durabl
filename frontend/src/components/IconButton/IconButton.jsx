import { forwardRef } from '@wordpress/element';
import classNames from 'classnames';
import s from './styles.module.css';

/**
 * Square icon-only action (rule-card edit/delete, condition-row trash,
 * drawer close). 4px padding around an 18px glyph, 8px radius; hover paints
 * the Figma hover wash. `danger` tints the hover state critical (delete).
 * `outlined` is the 36×36 bordered form — the button set's neutral outline with
 * an icon alone (Figma 8660:71130; Tools → Database's Rescan folder,
 * 10479:122344) — a sibling of the 36px Select and buttons it sits beside.
 *
 * @param {Object}   props
 * @param {Node}     props.children    the icon element
 * @param {Function} [props.onClick]
 * @param {boolean}  [props.danger]    critical hover tint (delete actions)
 * @param {boolean}  [props.outlined]  36×36 with a border, on no ground
 * @param {boolean}  [props.disabled]
 * @param {string}   props.label       accessible label
 * @param {string}   [props.className]
 * @param {Object}   ref               forwarded to the `<button>` (Caching → Cache
 *                                     headers gives its row's focus back to it)
 */
export const IconButton = forwardRef( function IconButton(
	{
		children,
		onClick,
		danger = false,
		outlined = false,
		disabled = false,
		label,
		className,
	},
	ref
) {
	return (
		<button
			ref={ ref }
			type="button"
			aria-label={ label }
			className={ classNames(
				s.iconButton,
				danger && s.danger,
				outlined && s.outlined,
				className
			) }
			disabled={ disabled }
			onClick={ onClick }
		>
			{ children }
		</button>
	);
} );
