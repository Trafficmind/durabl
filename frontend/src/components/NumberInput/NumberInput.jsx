import { forwardRef, useState, useEffect, useRef } from '@wordpress/element';
import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { ChevronDownIcon } from 'assets/icons';
import styles from './styles.module.css';

// Strip leading zeros ("04" → "4", "007" → "7") while keeping a lone "0" and
// not touching a decimal like "0.5".
const stripLeadingZeros = ( raw ) => raw.replace( /^0+(?=\d)/, '' );

/**
 * Shared number field with custom up/down steppers (Figma rate-limit /
 * scan-settings fields): a 36px, 8px-radius box with the native spinners hidden.
 *
 * Holds a local draft string so the user can freely clear the field or type
 * across intermediate states; the controlled `value` prop only re-syncs the
 * display while the input is NOT focused (steppers, reset, external changes),
 * so a parent that coerces the value — e.g. clamping "" back to a default —
 * can't snap the field back mid-edit. `onChange` emits the cleaned string.
 * A change while the field is not focused is not typing — a password manager
 * writing a saved username — and is dropped, so the value stays.
 *
 * @param {Object}        props
 * @param {string}        [props.id]
 * @param {string|number} props.value
 * @param {Function}      props.onChange          `(value: string) => void`
 * @param {number}        [props.min]
 * @param {number}        [props.max]
 * @param {number}        [props.step]            stepper increment (default 1)
 * @param {boolean}       [props.invalid]         red border for validation errors
 * @param {boolean}       [props.disabled]        locks the field and its steppers
 * @param {string}        [props.size]            'md' (default, 36px/14px) or 'lg' (44px/16px,
 *                                                the height of a `size="lg"` Select beside it
 *                                                — Tools → Settings' Log retention)
 * @param {string}        [props.suffix]          unit shown right after the number ("days")
 * @param {boolean}       [props.steppers]        the up/down chevrons (default true); false
 *                                                leaves a plain field whose arrow keys still
 *                                                step the value natively
 * @param {string}        [props.placeholder]
 * @param {string}        [props.ariaLabel]       accessible name when no `<label>` points at it
 * @param {string}        [props.ariaDescribedBy] id of the element describing the field (its error)
 * @param {string}        [props.className]
 * @param {Function}      [props.onBlur]          `(event) => void`, after the field re-syncs
 *                                                its display (Email notifications puts the
 *                                                saved alert limit back into an emptied field)
 * @param {Function}      [props.onKeyDown]       the field's own keydown (Enter saving a
 *                                                row editor that is no form: Caching →
 *                                                Cache headers)
 * @param {Object}        ref                     forwarded to the `<input>` (a caller that
 *                                                focuses the field: Caching → Cache
 *                                                headers' row editor)
 */
export const NumberInput = forwardRef( function NumberInput(
	{
		id,
		value,
		onChange,
		min,
		max,
		step = 1,
		invalid = false,
		disabled = false,
		size = 'md',
		suffix,
		steppers = true,
		placeholder,
		ariaLabel,
		ariaDescribedBy,
		className,
		onBlur,
		onKeyDown,
	},
	ref
) {
	const [ draft, setDraft ] = useState( () => String( value ?? '' ) );
	const focused = useRef( false );

	// Adopt external value changes (steppers/reset/parent) only when the field
	// isn't being edited, so the parent's coercion echo doesn't clobber typing.
	useEffect( () => {
		if ( ! focused.current ) {
			setDraft( String( value ?? '' ) );
		}
	}, [ value ] );

	const emit = ( raw ) => {
		const cleaned = stripLeadingZeros( raw );
		setDraft( cleaned );
		onChange( cleaned );
	};

	const nudge = ( delta ) => {
		const parsed = parseInt( value, 10 );
		let next = ( Number.isNaN( parsed ) ? 0 : parsed ) + delta * step;
		if ( min !== undefined ) {
			next = Math.max( min, next );
		}
		if ( max !== undefined ) {
			next = Math.min( max, next );
		}
		const asString = String( next );
		setDraft( asString );
		onChange( asString );
	};

	return (
		<div
			className={ classNames(
				styles.numberField,
				{
					[ styles.numberFieldInvalid ]: invalid,
					[ styles.numberFieldDisabled ]: disabled,
					[ styles.numberFieldPlain ]: ! steppers,
					[ styles.numberFieldLg ]: 'lg' === size,
				},
				className
			) }
		>
			<input
				ref={ ref }
				id={ id }
				type="number"
				min={ min }
				max={ max }
				disabled={ disabled }
				className={ classNames( styles.numberInput, {
					[ styles.numberInputSized ]: suffix,
				} ) }
				// With a unit after it, the field is only as wide as its digits (or
				// its placeholder while empty) so the unit sits right next to them.
				style={
					suffix
						? {
								width: `${ Math.max(
									1,
									( draft || placeholder || '' ).length
								) }ch`,
						  }
						: undefined
				}
				value={ draft }
				placeholder={ placeholder }
				aria-label={ ariaLabel }
				aria-invalid={ invalid || undefined }
				aria-describedby={ ariaDescribedBy }
				onKeyDown={ onKeyDown }
				onFocus={ () => {
					focused.current = true;
				} }
				onBlur={ ( event ) => {
					focused.current = false;
					setDraft( String( value ?? '' ) );
					onBlur?.( event );
				} }
				onChange={ ( e ) => {
					// A change while nobody is in the field is a script or an
					// extension, not typing — LastPass writes a saved username
					// into it (dropped to empty, or a number when the name is
					// digits). Keep the value; the steppers go through nudge().
					if ( ! focused.current ) {
						setDraft( String( value ?? '' ) );
						return;
					}
					emit( e.target.value );
				} }
			/>
			{ suffix && <span className={ styles.suffix }>{ suffix }</span> }
			{ steppers && (
				<span className={ styles.stepper }>
					<button
						type="button"
						className={ `${ styles.stepBtn } ${ styles.stepUp }` }
						onClick={ () => nudge( 1 ) }
						disabled={ disabled }
						aria-label={ __( 'Increase' ) }
						tabIndex={ -1 }
					>
						<ChevronDownIcon size={ 12 } />
					</button>
					<button
						type="button"
						className={ styles.stepBtn }
						onClick={ () => nudge( -1 ) }
						disabled={ disabled }
						aria-label={ __( 'Decrease' ) }
						tabIndex={ -1 }
					>
						<ChevronDownIcon size={ 12 } />
					</button>
				</span>
			) }
		</div>
	);
} );
