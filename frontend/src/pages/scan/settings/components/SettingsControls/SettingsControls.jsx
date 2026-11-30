import classNames from 'classnames';
import { Checkbox } from 'components/Checkbox';
import { FieldBubble } from 'components/FieldBubble';
import { NumberInput } from 'components/NumberInput';
import { TruncatedLabel } from 'components/TruncatedLabel';
import {
	keepWordsUnselected,
	rowClickHandler,
} from '../../../../../lib/rowClick';
import styles from '../../settings.module.css';

/**
 * Settings-form field primitives shared by the Performance / Advanced sections
 * and the schedule (Figma 11887:126292 fields, 11887:126375 controls). Numeric
 * fields reuse the shared `NumberInput` so they match the create-rule forms
 * exactly.
 */

// A labelled number field reusing the shared NumberInput stepper.
export const NumberStepperField = ( {
	id,
	label,
	value,
	min = 0,
	max,
	step = 1,
	onChange,
} ) => (
	<div className={ styles.field }>
		<TruncatedLabel
			bare
			as="label"
			className={ styles.fieldLabel }
			htmlFor={ id }
			text={ label }
		/>
		<NumberInput
			id={ id }
			value={ value }
			min={ min }
			max={ max }
			step={ step }
			onChange={ onChange }
		/>
	</div>
);

// A labelled multi-line field. `invalid` frames it in the critical colour; the
// lines in `errors` (the server's reasons) sit under it, and it points at them.
export const TextAreaField = ( {
	id,
	label,
	value,
	placeholder,
	onChange,
	invalid = false,
	errors = null,
} ) => (
	<div className={ styles.field }>
		<TruncatedLabel
			bare
			as="label"
			className={ styles.fieldLabel }
			htmlFor={ id }
			text={ label }
		/>
		<textarea
			id={ id }
			className={ classNames(
				styles.fieldTextarea,
				invalid && styles.fieldTextareaInvalid
			) }
			value={ value }
			placeholder={ placeholder }
			aria-invalid={ invalid || undefined }
			aria-describedby={ errors?.length ? `${ id }-error` : undefined }
			onChange={ ( e ) => onChange( e.target.value ) }
		/>
		{ errors?.length > 0 && (
			// A line per refused entry: a long list scrolls in the bubble.
			<FieldBubble id={ `${ id }-error` } stack scroll>
				{ errors.map( ( line ) => (
					<span key={ line } className={ styles.fieldErrorLine }>
						{ line }
					</span>
				) ) }
			</FieldBubble>
		) }
	</div>
);

/**
 * @param {Object}   props
 * @param {string}   props.id
 * @param {string}   props.label
 * @param {boolean}  props.checked
 * @param {Function} props.onChange
 * @param {boolean}  [props.disabled]
 * @param {boolean}  [props.unknown]   the value was never read: a dash, never a
 *                                     confirmed "off", and no click is taken.
 * @param {string}   [props.warning]   what the ticked option will not do.
 * @param {string}   [props.className]
 */
export const SettingsCheckbox = ( {
	id,
	label,
	checked,
	onChange,
	disabled = false,
	unknown = false,
	warning = '',
	className = '',
} ) => {
	const inert = disabled || unknown;
	const describedBy = warning ? `${ id }-warning` : undefined;

	return (
		<div
			className={ `${ styles.checkField } ${
				inert ? styles.checkFieldLocked : styles.checkFieldClickable
			} ${ className }` }
			onClick={ rowClickHandler(
				inert ? undefined : () => onChange( ! checked )
			) }
			onMouseDown={ keepWordsUnselected }
			data-check-row={ inert ? undefined : '' }
			role="presentation"
		>
			<div className={ styles.controlRow }>
				{ /* `indeterminate` is the checkbox form of Toggle's neutral
				     `unknown` state: a dash, never a confirmed "off". */ }
				<Checkbox
					filled
					id={ id }
					checked={ ! unknown && checked }
					indeterminate={ unknown }
					disabled={ inert }
					aria-describedby={ describedBy }
					onChange={ ( e ) => onChange( e.target.checked ) }
				/>
				<label htmlFor={ id } className={ styles.checkLabel }>
					{ label }
				</label>
			</div>
			{ warning && (
				<p id={ `${ id }-warning` } className={ styles.checkWarning }>
					{ warning }
				</p>
			) }
		</div>
	);
};
