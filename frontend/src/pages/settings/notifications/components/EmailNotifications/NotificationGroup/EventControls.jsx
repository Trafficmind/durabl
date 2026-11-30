import { useId } from '@wordpress/element';
import { Select } from 'components/Select';
import { NumberInput } from 'components/NumberInput';
import s from './styles.module.css';

/**
 * A number parameter with its refusal said under it: the field's red border alone
 * would leave a save that does nothing unexplained, so the message is shown and the
 * field points at it.
 *
 * @param {Object}  props
 * @param {Object}  props.control  `{ label, suffix, value, error, onChange }`
 * @param {boolean} props.disabled
 */
const NumberControl = ( { control, disabled } ) => {
	const errorId = useId();

	return (
		<span className={ s.numberControl }>
			<NumberInput
				className={ s.number }
				value={ control.value ?? '' }
				onChange={ control.onChange }
				min={ 1 }
				suffix={ control.suffix }
				invalid={ Boolean( control.error ) }
				disabled={ disabled }
				ariaLabel={ control.label }
				ariaDescribedBy={ control.error ? errorId : undefined }
			/>
			{ control.error && (
				<span id={ errorId } className={ s.fieldError } role="alert">
					{ control.error }
				</span>
			) }
		</span>
	);
};

/**
 * One event's inline parameter controls, in the design's reading order — "Notify
 * when [Administrators] sign in on [a new device]". Pure: every value, option,
 * error and handler arrives bound by the business hook.
 *
 * @param {Object}        props
 * @param {string}        [props.lead]   the bold label before the controls
 * @param {Array<Object>} props.controls `{ key, kind, label, options, suffix, text, value, error, onChange }`
 * @param {boolean}       props.disabled the event's group is off, or the settings are unread
 */
export const EventControls = ( { lead, controls, disabled } ) => (
	// The fields' frames, units and words are the event's controls, not its row:
	// a click on them never toggles the event (`lib/rowClick`).
	<div className={ s.controls } data-row-control>
		{ lead && <span className={ s.lead }>{ lead }</span> }
		{ controls.map( ( control ) => {
			if ( control.text ) {
				return (
					<span key={ control.key } className={ s.joiner }>
						{ control.text }
					</span>
				);
			}
			if ( 'number' === control.kind ) {
				return (
					<NumberControl
						key={ control.key }
						control={ control }
						disabled={ disabled }
					/>
				);
			}
			return (
				<Select
					key={ control.key }
					className={ 'roles' === control.kind ? s.roles : s.select }
					options={ control.options ?? [] }
					value={ control.value }
					onChange={ control.onChange }
					multiple={ 'roles' === control.kind }
					error={ control.error || false }
					disabled={ disabled }
					ariaLabel={ control.label }
					menuWidth="max-content"
					align="right"
				/>
			);
		} ) }
	</div>
);
