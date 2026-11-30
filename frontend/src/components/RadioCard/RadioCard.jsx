import classNames from 'classnames';

import { IconTile } from 'components/IconTile';
import styles from './styles.module.css';
import { radioKeyDown } from '../../lib/radioKeys';

/**
 * Selectable option card (Login Security → Sign-in preference, the 2FA tab's method
 * choice): an optional icon tile, title and description on the left, the radio on
 * the right, and an accent border on the chosen card. The whole card is the
 * `<label>`, so a click anywhere selects it.
 *
 * Group several under one `role="radiogroup"` with a shared `name`; the layout
 * of the group (row, gap, stacking) is the caller's. The keyboard works the
 * cards as the other tiles and lists of the app: Tab stops on every card, the
 * arrows move between the group's cards without choosing, and Space or Enter
 * chooses.
 *
 * @param {Object}   props
 * @param {string}   props.name              radio group name
 * @param {*}        props.value             this option's value, handed back to
 *                                           `onChange` as given (the DOM attribute is
 *                                           its string form)
 * @param {boolean}  props.checked           whether this option is selected
 * @param {Function} props.onChange          ( value ) => void
 * @param {string}   props.title             option title
 * @param {string}   [props.description]     secondary line under the title
 * @param {Node}     [props.icon]            glyph for a 48px tile before the text
 * @param {string}   [props.descriptionTone] 'secondary' (default) | 'primary' — the
 *                                           description's text colour
 * @param {string}   [props.size]            'md' (default) | 'lg' — the 2FA tab's Sign-in
 *                                           preference (Figma 8750:79980): 16px corners,
 *                                           16px inside the border, a 500 title, the
 *                                           icon tile's 12px corners and the solid radio;
 *                                           disabled, its text and icon in Text/Disabled
 *                                           rather than a dimmed card
 * @param {string}   [props.iconSize]        'md' (default, the 48px tile) | 'sm' — the
 *                                           40px tile with 8px corners and a 20px icon,
 *                                           4px between the title and the description
 *                                           (Figma 11639:104469, the change-method dialog)
 * @param {boolean}  [props.radioStart]      the radio before the text instead of after
 *                                           it (Tools → Settings' Logging mode)
 * @param {boolean}  [props.disabled]
 */
export const RadioCard = ( {
	name,
	value,
	checked,
	onChange,
	title,
	description,
	icon,
	descriptionTone = 'secondary',
	size = 'md',
	iconSize = 'md',
	radioStart = false,
	disabled = false,
} ) => {
	const large = 'lg' === size;

	// The label wraps the input *and* names it: the wrap makes the whole card the
	// click target, the `htmlFor` is what the lint rule (and some AT) require.
	// Unique within the group because `name` is, and values are within it.
	const inputId = `${ name }-${ String( value ) }`;

	// Every card is a Tab stop of its own: its radio carries its own `name`, the
	// arrows move between the group's cards without choosing, and Enter chooses
	// as Space does (`lib/radioKeys`).
	const radio = (
		<input
			id={ inputId }
			type="radio"
			className={ large ? styles.radioSolid : styles.radio }
			name={ inputId }
			value={ String( value ) }
			checked={ checked }
			disabled={ disabled }
			onChange={ () => onChange( value ) }
			onKeyDown={ radioKeyDown }
		/>
	);

	return (
		<label
			htmlFor={ inputId }
			className={ classNames(
				styles.card,
				checked && styles.checked,
				disabled && styles.disabled,
				icon && styles.withIcon,
				large && styles.lg,
				'sm' === iconSize && styles.iconSm
			) }
		>
			{ radioStart && radio }
			{ icon && (
				<IconTile
					size={ iconSize }
					rounded={ large && 'md' === iconSize }
					tone={ large && disabled ? 'disabled' : 'primary' }
				>
					{ icon }
				</IconTile>
			) }
			<span className={ styles.text }>
				<span className={ styles.title }>{ title }</span>
				{ description && (
					<span
						className={ classNames(
							styles.description,
							'primary' === descriptionTone &&
								styles.descriptionPrimary
						) }
					>
						{ description }
					</span>
				) }
			</span>
			{ ! radioStart && radio }
		</label>
	);
};
