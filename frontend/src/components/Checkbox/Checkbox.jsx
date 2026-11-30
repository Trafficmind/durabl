import { useEffect, useRef } from '@wordpress/element';
import classNames from 'classnames';
import {
	CheckboxIcon,
	CheckboxCheckedIcon,
	CheckboxCheckIcon,
} from 'assets/icons';
import styles from './Checkbox.module.css';
import { clickOnEnter } from '../../lib/clickOnEnter';

/**
 * The 20px box drawn as markup rather than an icon — drawn like `DataTable`'s
 * own `SelectBox` (a separate control), for the two states the icons have no
 * form of. Indeterminate is the
 * neutral dash of the Vulnerability Scanner's settings: no answer, never a
 * confirmed "on". `color` fills a ticked box with a series colour and a white
 * tick, the legend checkbox of a multi-series chart. `filled` is the newer
 * designs' form of the same box: a darker empty frame, an accent fill ticked;
 * `invalid` draws that empty frame in the critical colour; `error` draws the
 * frame in that colour ticked or not.
 *
 * @param {Object}  props
 * @param {boolean} props.checked
 * @param {boolean} props.indeterminate
 * @param {string}  [props.color]
 * @param {boolean} [props.filled]
 * @param {boolean} [props.invalid]
 * @param {boolean} [props.error]
 */
const DrawnBox = ( {
	checked,
	indeterminate,
	color,
	filled,
	invalid,
	error,
} ) => {
	if ( indeterminate ) {
		return (
			<span
				className={ classNames(
					styles.box,
					filled && styles.boxFilled
				) }
				aria-hidden="true"
			>
				<span className={ styles.dash } />
			</span>
		);
	}

	return (
		<span
			className={ classNames(
				styles.box,
				filled && styles.boxFilled,
				invalid && ! checked && styles.boxInvalid,
				checked && styles.boxChecked,
				error && styles.boxError
			) }
			style={
				checked && color
					? { borderColor: color, background: color }
					: undefined
			}
			aria-hidden="true"
		>
			{ checked && <CheckboxCheckIcon /> }
		</span>
	);
};

/**
 * Shared checkbox: a native, invisible `<input type="checkbox">` over a 20px
 * box, so a click, the keyboard and assistive technology all reach the real
 * control. Every other prop (`id`, `aria-label`, `name`, …) goes on the input.
 *
 * @param {Object}   props
 * @param {boolean}  [props.checked]
 * @param {Function} [props.onChange]      the input's change event
 * @param {boolean}  [props.disabled]
 * @param {boolean}  [props.indeterminate] neither on nor off (a partial
 *                                         selection, a value not read yet): a
 *                                         neutral dash, and the input's DOM
 *                                         `indeterminate`, which assistive
 *                                         technology announces as "mixed"
 * @param {string}   [props.color]         fill of the ticked box, white tick on
 *                                         it — a series colour (`lib/colors`
 *                                         `token()`/`getColorByIndex()`), never
 *                                         a literal
 * @param {boolean}  [props.solid]         the 18px box filled with the accent
 *                                         when checked, a white tick inside
 *                                         (the newer designs, e.g. Tools →
 *                                         Database); the default is the 20px
 *                                         outlined box
 * @param {boolean}  [props.filled]        the 20px box with a `border-neutral-high`
 *                                         frame, filled with the accent and a
 *                                         white tick when checked (the DNS
 *                                         import modal); disabled, a grey box
 *                                         with no frame and a neutral tick (the
 *                                         Vulnerability Scanner's settings)
 * @param {boolean}  [props.invalid]       a tick the next step waits for (the 2FA
 *                                         backup codes' "I’ve saved my codes"):
 *                                         while unticked, the `filled` box's frame
 *                                         in the critical colour and `aria-invalid`
 *                                         on the input; ticked, the usual box
 * @param {boolean}  [props.error]         a tick the rules refuse (Settings →
 *                                         Security headers' `preload`): the
 *                                         box's frame in the critical colour,
 *                                         ticked or not, and `aria-invalid` on
 *                                         the input
 * @param {boolean}  [props.inTile]        the box is the control of a tile drawn
 *                                         as its label (CDN Settings' file types):
 *                                         the tile draws the keyboard focus ring
 *                                         round itself, so the box draws none
 * @param {string}   [props.className]     on the wrapper
 * @param {Function} [props.onKeyDown]     the input's key handler; Enter then
 *                                         ticks the box as Space does, unless it
 *                                         prevents the key's default
 */
export const Checkbox = ( {
	checked = false,
	onChange,
	disabled = false,
	indeterminate = false,
	color,
	solid = false,
	filled = false,
	invalid = false,
	error = false,
	inTile = false,
	className,
	onKeyDown,
	...rest
} ) => {
	const input = useRef( null );

	// `indeterminate` is a DOM property with no React attribute. A click clears
	// it natively, so it is re-applied after every render, not only on change.
	useEffect( () => {
		if ( input.current ) {
			input.current.indeterminate = indeterminate;
		}
	} );

	const handleChange = ( event ) => {
		onChange?.( event );
		// A parent that keeps the box indeterminate does not re-render, so the
		// state the click cleared is put back here.
		if ( indeterminate ) {
			event.target.indeterminate = true;
		}
	};

	// Enter ticks the box as Space does (`lib/clickOnEnter`).
	const handleKeyDown = ( event ) => {
		onKeyDown?.( event );
		clickOnEnter( event );
	};

	const drawn =
		! solid && ( indeterminate || color || filled || invalid || error );

	return (
		<span
			className={ classNames(
				styles.checkbox,
				solid && styles.solid,
				solid && checked && styles.solidChecked,
				inTile && styles.inTile,
				className
			) }
		>
			<input
				ref={ input }
				type="checkbox"
				className={ styles.input }
				checked={ checked }
				disabled={ disabled }
				aria-invalid={ ( invalid && ! checked ) || error || undefined }
				onChange={ indeterminate ? handleChange : onChange }
				onKeyDown={ handleKeyDown }
				{ ...rest }
			/>
			{ drawn && (
				<DrawnBox
					checked={ checked }
					indeterminate={ indeterminate }
					color={ color }
					filled={ filled }
					invalid={ invalid }
					error={ error }
				/>
			) }
			{ solid && checked && <CheckboxCheckIcon size={ 12 } /> }
			{ ! solid &&
				! drawn &&
				( checked ? <CheckboxCheckedIcon /> : <CheckboxIcon /> ) }
		</span>
	);
};

export default Checkbox;
