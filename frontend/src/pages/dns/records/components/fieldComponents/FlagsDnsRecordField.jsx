import { __ } from 'lib/i18n';
import { TextInput } from 'components/TextInput';
import { FieldBubble } from 'components/FieldBubble';
import { DNS_RECORD_TYPES } from '../../constants';
import fields from './fields.module.css';

const getPlaceholder = ( type ) => {
	switch ( type ) {
		case DNS_RECORD_TYPES.DNSKEY:
			return '0 - 65535';
		case DNS_RECORD_TYPES.NAPTR:
			return 'S, A, U, P';
		default:
			return __( 'Enter flags' );
	}
};

const ERROR_ID = 'formFlags-error';

const FlagsDnsRecordField = ( {
	type,
	value = '',
	onChange,
	isInvalid,
	errorMessage,
} ) => (
	<div className={ fields.field }>
		<label className={ fields.label } htmlFor="formFlags">
			{ __( 'Flags' ) }
		</label>
		<TextInput
			id="formFlags"
			placeholder={ getPlaceholder( type ) }
			disabled={ type === DNS_RECORD_TYPES.CAA }
			value={ value ?? '' }
			onChange={ onChange }
			invalid={ !! isInvalid }
			ariaDescribedBy={ errorMessage ? ERROR_ID : undefined }
			size="xl"
		/>
		{ errorMessage && (
			<FieldBubble id={ ERROR_ID } stack>
				{ errorMessage }
			</FieldBubble>
		) }
	</div>
);

export default FlagsDnsRecordField;
