import { __ } from 'lib/i18n';
import { TextArea } from 'components/TextArea';
import { FieldBubble } from 'components/FieldBubble';
import { DNS_RECORD_TYPES } from '../../constants';
import fields from './fields.module.css';

const getLabel = ( type, fieldName ) => {
	switch ( type ) {
		case DNS_RECORD_TYPES.CERT:
			return __( 'Certificate (Base64)' );
		case DNS_RECORD_TYPES.DNSKEY:
			return __( 'Public Key (Base64)' );
		case DNS_RECORD_TYPES.DS:
			return __( 'Digest (hexadecimal)' );
		case DNS_RECORD_TYPES.SMIMEA:
		case DNS_RECORD_TYPES.TLSA:
			return __( 'Certificate (hexadecimal)' );
		case DNS_RECORD_TYPES.SSHFP:
			return __( 'Fingerprint (hexadecimal)' );
		case DNS_RECORD_TYPES.TXT:
			return __( 'Content' );
		default:
			return fieldName.charAt( 0 ).toUpperCase() + fieldName.slice( 1 );
	}
};

const getPlaceholder = ( type ) => {
	switch ( type ) {
		case DNS_RECORD_TYPES.CERT:
		case DNS_RECORD_TYPES.DNSKEY:
			return 'E.g. TEpBNFYyTGtWUVpsTHpaa0htQXVPd0...wxREdCM3BRTTNWbUwyVlRNNERKWg==';
		case DNS_RECORD_TYPES.DS:
		case DNS_RECORD_TYPES.SMIMEA:
		case DNS_RECORD_TYPES.SSHFP:
		case DNS_RECORD_TYPES.TLSA:
			return 'E.g. 436c6f7564666c...61726520444e53';
		default:
			return '';
	}
};

const TextDnsRecordField = ( {
	fieldName,
	type,
	controlId,
	value = '',
	onChange,
	isInvalid,
	errorMessage,
} ) => (
	<div className={ fields.field }>
		<label className={ fields.label } htmlFor={ controlId }>
			{ getLabel( type, fieldName ) }
		</label>
		<TextArea
			id={ controlId }
			rows={ 3 }
			placeholder={ getPlaceholder( type ) }
			value={ value }
			onChange={ onChange }
			invalid={ !! isInvalid }
			ariaDescribedBy={
				errorMessage ? `${ controlId }-error` : undefined
			}
		/>
		{ errorMessage && (
			<FieldBubble id={ `${ controlId }-error` } stack>
				{ errorMessage }
			</FieldBubble>
		) }
	</div>
);

export default TextDnsRecordField;
