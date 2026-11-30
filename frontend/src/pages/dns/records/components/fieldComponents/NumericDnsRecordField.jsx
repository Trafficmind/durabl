import { NumberInput } from 'components/NumberInput';
import { FieldBubble } from 'components/FieldBubble';
import { NUMERIC_FIELD_CONFIG_BY_NAME } from '../../constants';
import fields from './fields.module.css';

const NumericDnsRecordField = ( {
	fieldName,
	controlId,
	value = '',
	onChange,
	isInvalid,
	errorMessage,
} ) => {
	const errorId = `${ controlId }-error`;
	// Every numeric field the form renders has a config; the fallback only
	// keeps an unknown one labelled.
	const config = NUMERIC_FIELD_CONFIG_BY_NAME[ fieldName ] || {
		label: fieldName.charAt( 0 ).toUpperCase() + fieldName.slice( 1 ),
	};
	const min = config.validation?.min?.value;

	return (
		<div className={ fields.field }>
			<label className={ fields.label } htmlFor={ controlId }>
				{ config.label }
			</label>
			<NumberInput
				id={ controlId }
				placeholder={ config.placeholder }
				// The steppers stay inside the range the field validates, so a
				// decrement on an empty Priority or Port gives 0, not -1. Floored:
				// the native input steps from `min`, so a LOC size's 0.01 would
				// make the arrow keys go 2 → 2.01; validation still holds 0.01.
				min={ undefined === min ? undefined : Math.floor( min ) }
				max={ config.validation?.max?.value }
				value={ value ?? '' }
				onChange={ onChange }
				invalid={ !! isInvalid }
				ariaDescribedBy={ errorMessage ? errorId : undefined }
				className={ fields.number }
			/>
			{ errorMessage && (
				<FieldBubble id={ errorId } stack>
					{ errorMessage }
				</FieldBubble>
			) }
		</div>
	);
};

export default NumericDnsRecordField;
