import classNames from 'classnames';
import s from './styles.module.css';

/**
 * Labelled form-field wrapper (Figma "Create Custom Rule"): a 15px/500 label
 * 8px above the control. The control (input / Select / textarea) is passed as
 * children and stretches to the wrapper width. `variant="section"` keeps the
 * label and puts 12px under it, for a section label over its content (the
 * drawer's "When a request matches").
 *
 * @param {Object} props
 * @param {string} [props.label]
 * @param {string} [props.htmlFor]   id of the labelled control
 * @param {string} [props.labelId]   id of the label itself, for a control named
 *                                   through `aria-labelledby` (a Select)
 * @param {string} [props.variant]   'default' | 'section'
 * @param {Node}   props.children
 * @param {string} [props.className] set width/flex here
 */
export const Field = ( {
	label,
	htmlFor,
	labelId,
	variant = 'default',
	children,
	className,
} ) => (
	<div
		className={ classNames(
			s.field,
			'section' === variant && s.section,
			className
		) }
	>
		{ label && (
			<label id={ labelId } className={ s.label } htmlFor={ htmlFor }>
				{ label }
			</label>
		) }
		{ children }
	</div>
);
