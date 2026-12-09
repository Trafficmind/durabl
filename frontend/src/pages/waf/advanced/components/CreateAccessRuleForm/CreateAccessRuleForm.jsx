import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { Drawer } from 'components/Drawer';
import { Select } from 'components/Select';
import { TextInput } from 'components/TextInput';
import { SearchableSelect } from 'components/SearchableSelect';
import { FieldBubble } from 'components/FieldBubble';
import { Flag } from 'components/Flag';
import { getCountryOptions } from 'lib/countries';
import { RULE_TYPES } from '../../../constants';
import { CountryRulesNotice } from '../../../common/CountryRulesNotice';
import { useCreateAccessRuleForm } from './hooks/useCreateAccessRuleForm';
import editorStyles from '../../../common/ruleEditor.module.css';
import styles from './create-access-rule-form.module.css';

// The width of the other rule drawers (Custom Rules, Rate Limiting).
const EDITOR_WIDTH = 680;

// Country picker options with flag icons — same shape as the Custom Rules
// ConditionBuilder so the searchable country dropdown is consistent.
const COUNTRY_OPTIONS = getCountryOptions().map( ( c ) => ( {
	value: c.value,
	label: c.label,
	icon: <Flag code={ c.value } size={ 20 } round />,
} ) );

/**
 * Create Rule drawer — Type / Value / Action / Notes in the shared right-side
 * `Drawer`, laid out as the other rule drawers (Custom Rules, Rate Limiting:
 * `ruleEditor.module.css`). Pure render; all state/validation/submit live in
 * useCreateAccessRuleForm.
 *
 * A native `<form>`, so Enter in the Value field still creates the rule.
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
		close,
		handleSubmit,
		ruleTypeOptions,
		ruleActionOptions,
	} = useCreateAccessRuleForm( { onRuleCreated, onClose } );

	const isCountry = configurationType === RULE_TYPES.COUNTRY;

	return (
		<Drawer
			open={ open }
			onClose={ close }
			title={ __( 'Create rule' ) }
			spacious
			className={ editorStyles.drawer }
			minWidth={ EDITOR_WIDTH }
			maxWidth={ EDITOR_WIDTH }
		>
			<form
				ref={ formRef }
				className={ editorStyles.form }
				noValidate
				onSubmit={ handleSubmit }
			>
				<div className={ editorStyles.field }>
					<span className={ editorStyles.fieldLabel }>
						{ __( 'Type' ) }
					</span>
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

				<div className={ editorStyles.field }>
					<span className={ editorStyles.fieldLabel }>
						{ __( 'Value' ) }
					</span>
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
						<>
							<TextInput
								size="xl"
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
						</>
					) }
				</div>

				{ isCountry && <CountryRulesNotice /> }

				<div className={ editorStyles.field }>
					<span className={ editorStyles.fieldLabel }>
						{ __( 'Action' ) }
					</span>
					<Select
						size="lg"
						options={ ruleActionOptions }
						value={ action }
						onChange={ setAction }
					/>
				</div>

				<div className={ editorStyles.field }>
					<span className={ editorStyles.fieldLabel }>
						{ __( 'Notes' ) }
					</span>
					<TextInput
						size="xl"
						ariaLabel={ __( 'Notes' ) }
						value={ notes }
						onChange={ setNotes }
						placeholder={ __( 'Optional notes' ) }
					/>
				</div>
				<div className={ editorStyles.footer }>
					<Button
						variant="secondary"
						size="lg"
						onClick={ onClose }
						disabled={ isPending }
					>
						{ __( 'Cancel' ) }
					</Button>
					<Button
						size="lg"
						type="submit"
						disabled={ isPending }
						className={ styles.submit }
					>
						{ SUBMIT_LABEL[ isPending ? 'pending' : 'idle' ] }
					</Button>
				</div>
			</form>
		</Drawer>
	);
};

export default CreateAccessRuleForm;
