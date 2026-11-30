import { __ } from 'lib/i18n';
import { PageModal } from 'components/PageModal';
import { Select } from 'components/Select';
import { TextInput } from 'components/TextInput';
import { SearchableSelect } from 'components/SearchableSelect';
import { FieldBubble } from 'components/FieldBubble';
import { Flag } from 'components/Flag';
import { getCountryOptions } from 'lib/countries';
import { RULE_TYPES } from '../../../constants';
import { CountryRulesNotice } from '../../../common/CountryRulesNotice';
import { useCreateAccessRuleForm } from './hooks/useCreateAccessRuleForm';
import styles from './create-access-rule-form.module.css';

// Country picker options with flag icons — same shape as the Custom Rules
// ConditionBuilder so the searchable country dropdown is consistent.
const COUNTRY_OPTIONS = getCountryOptions().map( ( c ) => ( {
	value: c.value,
	label: c.label,
	icon: <Flag code={ c.value } size={ 20 } round />,
} ) );

/**
 * Create Rule modal (Figma 10595:230072) — Type / Value / Action / Notes in a
 * `PageModal`, which owns the title and the Cancel + Create Rule footer. Pure
 * render; all state/validation/submit live in useCreateAccessRuleForm.
 *
 * `asForm` keeps the native submit, so Enter in the Value field still creates
 * the rule.
 *
 * @param {Object}   props
 * @param {boolean}  props.open
 * @param {Function} props.onRuleCreated
 * @param {Function} props.onClose
 */
// Looked up, never chosen by a ternary between two `__()` calls, which the
// minifier folds into one call the extractor cannot read.
const SUBMIT_LABEL = {
	idle: __( 'Create Rule' ),
	pending: __( 'Creating…' ),
};

const VALUE_ERROR_ID = 'create-access-rule-value-error';

const CreateAccessRuleForm = ( { open, onRuleCreated, onClose } ) => {
	const {
		formRef,
		configurationType,
		setConfigurationType,
		configurationValue,
		setConfigurationValue,
		action,
		setAction,
		notes,
		setNotes,
		valueInvalid,
		valueError,
		valuePlaceholder,
		isPending,
		handleSubmit,
		ruleTypeOptions,
		ruleActionOptions,
	} = useCreateAccessRuleForm( { onRuleCreated, onClose } );

	const isCountry = configurationType === RULE_TYPES.COUNTRY;

	return (
		<PageModal
			open={ open }
			onClose={ onClose }
			title={ __( 'Create rule' ) }
			submitLabel={ SUBMIT_LABEL[ isPending ? 'pending' : 'idle' ] }
			onSubmit={ handleSubmit }
			busy={ isPending }
			submitClassName={ styles.submit }
			footerAlign="stretch"
			buttonSize="lg"
			closeButton
			divided
			asForm
			width="100%"
			maxWidth={ 420 }
		>
			<div ref={ formRef } className={ styles.fields }>
				<div className={ styles.field }>
					<span className={ styles.label }>{ __( 'Type' ) }</span>
					<Select
						size="lg"
						options={ ruleTypeOptions }
						value={ configurationType }
						onChange={ ( value ) => {
							setConfigurationType( value );
							setConfigurationValue( '' );
						} }
					/>
				</div>

				<div className={ styles.field }>
					<span className={ styles.label }>{ __( 'Value' ) }</span>
					{ isCountry ? (
						<SearchableSelect
							size="lg"
							options={ COUNTRY_OPTIONS }
							value={ configurationValue }
							onChange={ setConfigurationValue }
							placeholder={ __( 'Select country' ) }
							error={ valueError ?? valueInvalid }
						/>
					) : (
						<div className={ styles.inputBox }>
							<TextInput
								size="lg"
								ariaLabel={ __( 'Value' ) }
								value={ configurationValue }
								onChange={ setConfigurationValue }
								invalid={ valueInvalid }
								ariaDescribedBy={
									valueError ? VALUE_ERROR_ID : undefined
								}
								placeholder={ valuePlaceholder }
							/>
							{ valueError && (
								<FieldBubble id={ VALUE_ERROR_ID } stack>
									{ valueError }
								</FieldBubble>
							) }
						</div>
					) }
				</div>

				{ isCountry && <CountryRulesNotice /> }

				<div className={ styles.field }>
					<span className={ styles.label }>{ __( 'Action' ) }</span>
					<Select
						size="lg"
						options={ ruleActionOptions }
						value={ action }
						onChange={ setAction }
					/>
				</div>

				<div className={ styles.field }>
					<span className={ styles.label }>{ __( 'Notes' ) }</span>
					<TextInput
						size="lg"
						ariaLabel={ __( 'Notes' ) }
						value={ notes }
						onChange={ setNotes }
						placeholder={ __( 'Optional notes' ) }
					/>
				</div>
			</div>
		</PageModal>
	);
};

export default CreateAccessRuleForm;
