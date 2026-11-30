import { __ } from 'lib/i18n';
import { PageModal } from 'components/PageModal';
import { FieldBubble } from 'components/FieldBubble';
import { TextInput } from 'components/TextInput';
import { Toggle } from 'components/Toggle';
import {
	CONTENT_FIELD_LABELS_BY_TYPE,
	CONTENT_FIELD_PLACEHOLDERS_BY_TYPE,
	DNS_RECORD_TYPES,
} from '../../constants';
import FlagsDnsRecordField from '../fieldComponents/FlagsDnsRecordField';
import TextDnsRecordField from '../fieldComponents/TextDnsRecordField';
import NumericDnsRecordField from '../fieldComponents/NumericDnsRecordField';
import LocDnsRecordFields from '../fieldComponents/LocDnsRecordFields';
import StringDnsRecordField from '../fieldComponents/StringDnsRecordField';
import SelectDnsRecordField from '../fieldComponents/SelectDnsRecordField';
import { useSaveDnsRecord } from './hooks/useSaveDnsRecord';
import fields from '../fieldComponents/fields.module.css';
import styles from './styles.module.css';

// Looked up, never chosen by a ternary between two `__()` calls, which the
// minifier folds into one call the extractor cannot read.
const TITLE = {
	add: __( 'Add record' ),
	edit: __( 'Edit record' ),
};
const SUBMIT_LABEL = {
	add: __( 'Add record' ),
	edit: __( 'Save changes' ),
};

const SaveDnsRecord = ( { domainName, dnsRecord, onClose, isAddRecord } ) => {
	const {
		formRef,
		form,
		errors,
		type,
		proxyStatus,
		isSubmitDisabled,
		currentFields,
		updateField,
		handleTypeChange,
		handleProxyStatusChange,
		handleSubmit,
	} = useSaveDnsRecord( {
		domainName,
		dnsRecord,
		onClose,
		isAddRecord,
	} );

	return (
		<PageModal
			open
			onClose={ onClose }
			title={ TITLE[ isAddRecord ? 'add' : 'edit' ] }
			submitLabel={ SUBMIT_LABEL[ isAddRecord ? 'add' : 'edit' ] }
			onSubmit={ handleSubmit }
			submitDisabled={ isSubmitDisabled }
			submitClassName={ styles.submit }
			footerAlign="stretch"
			buttonSize="lg"
			closeButton
			divided
			asForm
			width="100%"
			maxWidth={ 420 }
			className={ styles.dialog }
		>
			<div ref={ formRef } className={ styles.fields }>
				<SelectDnsRecordField
					fieldName="type"
					value={ type }
					onChange={ handleTypeChange }
				/>

				<StringDnsRecordField
					fieldName="record_name"
					controlId="formRecordName"
					value={ form.record_name ?? '' }
					onChange={ ( val ) => updateField( 'record_name', val ) }
					isInvalid={ !! errors.record_name }
					errorMessage={ errors.record_name }
				/>

				{ currentFields.includes( 'priority' ) &&
					type === DNS_RECORD_TYPES.SRV && (
						<NumericDnsRecordField
							fieldName="priority"
							controlId="formPriority"
							value={ form.priority ?? '' }
							onChange={ ( val ) =>
								updateField( 'priority', val )
							}
							isInvalid={ !! errors.priority }
							errorMessage={ errors.priority }
						/>
					) }

				{ currentFields.includes( 'target' ) &&
					type === DNS_RECORD_TYPES.MX && (
						<StringDnsRecordField
							fieldName="target"
							controlId="formTarget"
							type={ type }
							value={ form.target ?? '' }
							onChange={ ( val ) => updateField( 'target', val ) }
							isInvalid={ !! errors.target }
							errorMessage={ errors.target }
						/>
					) }

				{ currentFields.includes( 'priority' ) &&
					type === DNS_RECORD_TYPES.MX && (
						<NumericDnsRecordField
							fieldName="priority"
							controlId="formPriority"
							value={ form.priority ?? '' }
							onChange={ ( val ) =>
								updateField( 'priority', val )
							}
							isInvalid={ !! errors.priority }
							errorMessage={ errors.priority }
						/>
					) }

				{ currentFields.includes( 'content' ) &&
					type !== DNS_RECORD_TYPES.TXT && (
						<div className={ fields.field }>
							<label
								className={ fields.label }
								htmlFor="formContent"
							>
								{ CONTENT_FIELD_LABELS_BY_TYPE[ type ] }
							</label>
							<TextInput
								id="formContent"
								placeholder={
									CONTENT_FIELD_PLACEHOLDERS_BY_TYPE[ type ]
								}
								value={ form.content ?? '' }
								onChange={ ( val ) =>
									updateField( 'content', val )
								}
								invalid={ !! errors.content }
								ariaDescribedBy={
									errors.content
										? 'formContent-error'
										: undefined
								}
								size="xl"
							/>
							{ errors.content && (
								<FieldBubble id="formContent-error" stack>
									{ errors.content }
								</FieldBubble>
							) }
						</div>
					) }

				{ currentFields.includes( 'flags' ) &&
					type === DNS_RECORD_TYPES.CAA && (
						<FlagsDnsRecordField
							type={ type }
							value={ form.flags ?? '' }
							onChange={ ( val ) => updateField( 'flags', val ) }
							isInvalid={ !! errors.flags }
							errorMessage={ errors.flags }
						/>
					) }

				{ currentFields.includes( 'weight' ) &&
					type !== DNS_RECORD_TYPES.URI && (
						<NumericDnsRecordField
							fieldName="weight"
							controlId="formWeight"
							value={ form.weight ?? '' }
							onChange={ ( val ) => updateField( 'weight', val ) }
							isInvalid={ !! errors.weight }
							errorMessage={ errors.weight }
						/>
					) }

				<SelectDnsRecordField
					fieldName="ttl"
					value={ form.ttl ?? 0 }
					onChange={ ( val ) => updateField( 'ttl', val ) }
					disabled={ proxyStatus }
				/>

				{ currentFields.includes( 'proxy_status' ) && (
					<div className={ styles.toggleRow }>
						<Toggle
							active={ proxyStatus }
							onClick={ () =>
								handleProxyStatusChange(
									'proxy_status',
									! proxyStatus
								)
							}
							label={ __( 'Proxy status' ) }
						/>
						<span className={ styles.toggleLabel }>
							{ __( 'Proxy status' ) }
						</span>
					</div>
				) }

				{ currentFields.includes( 'port' ) && (
					<NumericDnsRecordField
						fieldName="port"
						controlId="formPort"
						value={ form.port ?? '' }
						onChange={ ( val ) => updateField( 'port', val ) }
						isInvalid={ !! errors.port }
						errorMessage={ errors.port }
					/>
				) }

				{ currentFields.includes( 'flags' ) &&
					type === DNS_RECORD_TYPES.DNSKEY && (
						<FlagsDnsRecordField
							type={ type }
							value={ form.flags ?? '' }
							onChange={ ( val ) => updateField( 'flags', val ) }
							isInvalid={ !! errors.flags }
							errorMessage={ errors.flags }
						/>
					) }

				{ currentFields.includes( 'order' ) && (
					<NumericDnsRecordField
						fieldName="order"
						controlId="formOrder"
						value={ form.order ?? '' }
						onChange={ ( val ) => updateField( 'order', val ) }
						isInvalid={ !! errors.order }
						errorMessage={ errors.order }
					/>
				) }

				{ currentFields.includes( 'preference' ) && (
					<NumericDnsRecordField
						fieldName="preference"
						controlId="formPreference"
						value={ form.preference ?? '' }
						onChange={ ( val ) => updateField( 'preference', val ) }
						isInvalid={ !! errors.preference }
						errorMessage={ errors.preference }
					/>
				) }

				{ currentFields.includes( 'flags' ) &&
					type === DNS_RECORD_TYPES.NAPTR && (
						<FlagsDnsRecordField
							type={ type }
							value={ form.flags ?? '' }
							onChange={ ( val ) => updateField( 'flags', val ) }
							isInvalid={ !! errors.flags }
							errorMessage={ errors.flags }
						/>
					) }

				{ currentFields.includes( 'usage' ) && (
					<NumericDnsRecordField
						fieldName="usage"
						controlId="formUsage"
						value={ form.usage ?? '' }
						onChange={ ( val ) => updateField( 'usage', val ) }
						isInvalid={ !! errors.usage }
						errorMessage={ errors.usage }
					/>
				) }

				{ currentFields.includes( 'selector' ) && (
					<NumericDnsRecordField
						fieldName="selector"
						controlId="formSelector"
						value={ form.selector ?? '' }
						onChange={ ( val ) => updateField( 'selector', val ) }
						isInvalid={ !! errors.selector }
						errorMessage={ errors.selector }
					/>
				) }

				{ currentFields.includes( 'matching_type' ) && (
					<NumericDnsRecordField
						fieldName="matching_type"
						controlId="formMatchingType"
						value={ form.matching_type ?? '' }
						onChange={ ( val ) =>
							updateField( 'matching_type', val )
						}
						isInvalid={ !! errors.matching_type }
						errorMessage={ errors.matching_type }
					/>
				) }

				{ currentFields.includes( 'protocol' ) && (
					<SelectDnsRecordField
						fieldName="protocol"
						value={ form.protocol ?? 3 }
						onChange={ ( val ) => updateField( 'protocol', val ) }
						disabled={ type === DNS_RECORD_TYPES.DNSKEY }
					/>
				) }

				{ currentFields.includes( 'tag' ) && (
					<SelectDnsRecordField
						fieldName="tag"
						value={ form.tag ?? 'issue' }
						onChange={ ( val ) => updateField( 'tag', val ) }
					/>
				) }

				{ currentFields.includes( 'priority' ) &&
					type !== DNS_RECORD_TYPES.SRV &&
					type !== DNS_RECORD_TYPES.MX && (
						<NumericDnsRecordField
							fieldName="priority"
							controlId="formPriority"
							value={ form.priority ?? '' }
							onChange={ ( val ) =>
								updateField( 'priority', val )
							}
							isInvalid={ !! errors.priority }
							errorMessage={ errors.priority }
						/>
					) }

				{ currentFields.includes( 'weight' ) &&
					type === DNS_RECORD_TYPES.URI && (
						<NumericDnsRecordField
							fieldName="weight"
							controlId="formWeight"
							value={ form.weight ?? '' }
							onChange={ ( val ) => updateField( 'weight', val ) }
							isInvalid={ !! errors.weight }
							errorMessage={ errors.weight }
						/>
					) }

				{ currentFields.includes( 'cert_type' ) && (
					<NumericDnsRecordField
						fieldName="cert_type"
						controlId="formCertType"
						value={ form.cert_type ?? '' }
						onChange={ ( val ) => updateField( 'cert_type', val ) }
						isInvalid={ !! errors.cert_type }
						errorMessage={ errors.cert_type }
					/>
				) }

				{ currentFields.includes( 'key_tag' ) && (
					<NumericDnsRecordField
						fieldName="key_tag"
						controlId="formKeyTag"
						value={ form.key_tag ?? '' }
						onChange={ ( val ) => updateField( 'key_tag', val ) }
						isInvalid={ !! errors.key_tag }
						errorMessage={ errors.key_tag }
					/>
				) }

				{ currentFields.includes( 'algorithm' ) && (
					<NumericDnsRecordField
						fieldName="algorithm"
						controlId="formAlgorithm"
						value={ form.algorithm ?? '' }
						onChange={ ( val ) => updateField( 'algorithm', val ) }
						isInvalid={ !! errors.algorithm }
						errorMessage={ errors.algorithm }
					/>
				) }

				{ currentFields.includes( 'fingerprint_type' ) && (
					<NumericDnsRecordField
						fieldName="fingerprint_type"
						controlId="formFingerPrintType"
						value={ form.fingerprint_type ?? '' }
						onChange={ ( val ) =>
							updateField( 'fingerprint_type', val )
						}
						isInvalid={ !! errors.fingerprint_type }
						errorMessage={ errors.fingerprint_type }
					/>
				) }

				{ currentFields.includes( 'digest_type' ) && (
					<SelectDnsRecordField
						fieldName="digest_type"
						value={ form.digest_type ?? 1 }
						onChange={ ( val ) =>
							updateField( 'digest_type', val )
						}
					/>
				) }

				{ currentFields.includes( 'target' ) &&
					type !== DNS_RECORD_TYPES.MX && (
						<StringDnsRecordField
							fieldName="target"
							controlId="formTarget"
							type={ type }
							value={ form.target ?? '' }
							onChange={ ( val ) => updateField( 'target', val ) }
							isInvalid={ !! errors.target }
							errorMessage={ errors.target }
						/>
					) }

				{ currentFields.includes( 'value' ) && (
					<StringDnsRecordField
						fieldName="value"
						controlId="formValue"
						type={ type }
						value={ form.value ?? '' }
						onChange={ ( val ) => updateField( 'value', val ) }
						isInvalid={ !! errors.value }
						errorMessage={ errors.value }
					/>
				) }

				{ currentFields.includes( 'service' ) && (
					<StringDnsRecordField
						fieldName="service"
						controlId="formService"
						value={ form.service ?? '' }
						onChange={ ( val ) => updateField( 'service', val ) }
						isInvalid={ !! errors.service }
						errorMessage={ errors.service }
					/>
				) }

				{ currentFields.includes( 'regex' ) && (
					<StringDnsRecordField
						fieldName="regex"
						controlId="formRegex"
						value={ form.regex ?? '' }
						onChange={ ( val ) => updateField( 'regex', val ) }
						isInvalid={ !! errors.regex }
						errorMessage={ errors.regex }
					/>
				) }

				{ currentFields.includes( 'replacement' ) && (
					<StringDnsRecordField
						fieldName="replacement"
						controlId="formReplacement"
						value={ form.replacement ?? '' }
						onChange={ ( val ) =>
							updateField( 'replacement', val )
						}
						isInvalid={ !! errors.replacement }
						errorMessage={ errors.replacement }
					/>
				) }

				{ currentFields.includes( 'certificate' ) && (
					<TextDnsRecordField
						fieldName="certificate"
						type={ type }
						controlId="formCertificate"
						value={ form.certificate ?? '' }
						onChange={ ( val ) =>
							updateField( 'certificate', val )
						}
						isInvalid={ !! errors.certificate }
						errorMessage={ errors.certificate }
					/>
				) }

				{ currentFields.includes( 'public_key' ) && (
					<TextDnsRecordField
						fieldName="public_key"
						type={ type }
						controlId="formPublicKey"
						value={ form.public_key ?? '' }
						onChange={ ( val ) => updateField( 'public_key', val ) }
						isInvalid={ !! errors.public_key }
						errorMessage={ errors.public_key }
					/>
				) }

				{ currentFields.includes( 'digest' ) && (
					<TextDnsRecordField
						fieldName="digest"
						type={ type }
						controlId="formDigest"
						value={ form.digest ?? '' }
						onChange={ ( val ) => updateField( 'digest', val ) }
						isInvalid={ !! errors.digest }
						errorMessage={ errors.digest }
					/>
				) }

				{ currentFields.includes( 'fingerprint' ) && (
					<TextDnsRecordField
						fieldName="fingerprint"
						type={ type }
						controlId="formFingerprint"
						value={ form.fingerprint ?? '' }
						onChange={ ( val ) =>
							updateField( 'fingerprint', val )
						}
						isInvalid={ !! errors.fingerprint }
						errorMessage={ errors.fingerprint }
					/>
				) }

				{ currentFields.includes( 'content' ) &&
					type === DNS_RECORD_TYPES.TXT && (
						<TextDnsRecordField
							fieldName="content"
							type={ type }
							controlId="formContent"
							value={ form.content ?? '' }
							onChange={ ( val ) =>
								updateField( 'content', val )
							}
							isInvalid={ !! errors.content }
							errorMessage={ errors.content }
						/>
					) }

				{ currentFields.includes( 'loc_fields' ) && (
					<LocDnsRecordFields
						form={ form }
						errors={ errors }
						updateField={ updateField }
					/>
				) }
			</div>
		</PageModal>
	);
};

export default SaveDnsRecord;
