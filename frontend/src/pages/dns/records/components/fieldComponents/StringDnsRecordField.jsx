import { __, sprintf } from 'lib/i18n';
import { TextInput } from 'components/TextInput';
import { FieldBubble } from 'components/FieldBubble';
import { DNS_RECORD_TYPES, STRING_FIELD_CONFIG_BY_NAME } from '../../constants';
import fields from './fields.module.css';

// The labels and placeholders a record type gives a field in place of its own.
const CAA_VALUE = {
	label: __( 'CA domain name' ),
	placeholder: __( 'Enter CA domain name' ),
};
const MX_TARGET = {
	label: __( 'Mail server' ),
	placeholder: sprintf(
		/* translators: %s: an example mail server hostname. */
		__( 'E.g. %s' ),
		'mx1.example.com'
	),
};

const fieldConfig = ( fieldName, type ) => {
	if ( fieldName === 'value' && type === DNS_RECORD_TYPES.CAA ) {
		return CAA_VALUE;
	}
	if ( fieldName === 'target' && type === DNS_RECORD_TYPES.MX ) {
		return MX_TARGET;
	}
	return STRING_FIELD_CONFIG_BY_NAME[ fieldName ] || { label: fieldName };
};

const StringDnsRecordField = ( {
	fieldName,
	controlId,
	type,
	value = '',
	onChange,
	isInvalid,
	errorMessage,
} ) => {
	const { label, placeholder } = fieldConfig( fieldName, type );
	const errorId = `${ controlId }-error`;

	return (
		<div className={ fields.field }>
			<label className={ fields.label } htmlFor={ controlId }>
				{ label }
			</label>
			<TextInput
				id={ controlId }
				placeholder={ placeholder }
				value={ value }
				onChange={ onChange }
				invalid={ !! isInvalid }
				ariaDescribedBy={ errorMessage ? errorId : undefined }
				size="xl"
			/>
			{ errorMessage && (
				<FieldBubble id={ errorId } stack>
					{ errorMessage }
				</FieldBubble>
			) }
		</div>
	);
};

export default StringDnsRecordField;
