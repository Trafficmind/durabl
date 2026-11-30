import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { Select } from 'components/Select';
import { TextInput } from 'components/TextInput';
import { FieldBubble } from 'components/FieldBubble';
import { ExpressionParseErrorModal } from 'components/ExpressionParseErrorModal';
import { NumberInput } from 'components/NumberInput';
import ConditionBuilder from '../../../custom-rules/components/ConditionBuilder/ConditionBuilder';
import { ExpressionField } from '../../../common/ExpressionField';
import { RULE_ACTION_ICONS } from '../../../common/ruleActionIcons';
import { useEditRateLimitRule } from './hooks/useEditRateLimitRule';
import {
	RATE_LIMIT_WAF_TYPES,
	RATE_LIMIT_WAF_TYPE_LABELS,
	RATE_LIMIT_FIELD_OPERATORS,
	LIMIT_RULE_ACTIONS,
	LIMIT_RULE_ACTION_LABELS,
} from '../../../constants';
import styles from '../../../common/ruleEditor.module.css';

// The messages the Name and Requests fields point at.
const NAME_ERROR_ID = 'rl-name-error';
const REQUESTS_ERROR_ID = 'rl-requests-error';

// The drawer's title and submit label per mode, looked up rather than chosen by
// a ternary between two `__()` calls (see frontend/CLAUDE.md → i18n). The title
// also names the drawer itself (`RateLimiting`).
export const EDITOR_TITLE = {
	create: __( 'Create Rate Limit Rule' ),
	edit: __( 'Edit Rate Limit Rule' ),
};

const SUBMIT_LABEL = {
	create: __( 'Create Rule' ),
	edit: __( 'Save' ),
};

const SCOPE_OPTIONS = Object.values( RATE_LIMIT_WAF_TYPES ).map( ( t ) => ( {
	value: t,
	label: RATE_LIMIT_WAF_TYPE_LABELS[ t ],
} ) );

// No resource type picked means every type: said in the value's colour, not
// a placeholder's (Figma 10595:224024).
const ANY_RESOURCE_TYPE = __( 'Any' );

const ACTION_OPTIONS = Object.values( LIMIT_RULE_ACTIONS ).map( ( a ) => ( {
	value: a,
	label: LIMIT_RULE_ACTION_LABELS[ a ],
} ) );

/**
 * Create/Edit Rate Limit Rule drawer body (Figma 10595:224000). Pure render over
 * useEditRateLimitRule — the name, the scope and resource type, an optional
 * condition builder for the Custom Expression scope, then the trigger (requests
 * per period) and the response (action and duration) and the footer actions.
 * @param root0
 * @param root0.rule
 * @param root0.isCreating
 * @param root0.onClose
 */
const EditRateLimitRule = ( { rule, isCreating, onClose } ) => {
	const {
		formRef,
		name,
		setName,
		nameError,
		scopeType,
		setScopeType,
		action,
		setAction,
		threshold,
		setThreshold,
		thresholdError,
		thresholdInterval,
		setThresholdInterval,
		actionDuration,
		setActionDuration,
		contentTypes,
		setContentTypes,
		groups,
		expression,
		expressionEditMode,
		parseErrorVisible,
		setParseErrorVisible,
		expressionInvalid,
		conditionsError,
		isPending,
		canSave,
		handleToggleExpressionEdit,
		handleExpressionChange,
		handleDiscard,
		handleAddGroup,
		handleRemoveCondition,
		handleAddCondition,
		handleConditionChange,
		handleSubmit,
		contentTypeOptions,
		requestsIntervalTimeOptions,
		actionTimeOptions,
	} = useEditRateLimitRule( { rule, isCreating, onClose } );

	const isExpression = scopeType === RATE_LIMIT_WAF_TYPES.EXPRESSION;
	const mode = isCreating ? 'create' : 'edit';

	return (
		<form
			ref={ formRef }
			className={ styles.form }
			noValidate
			onSubmit={ handleSubmit }
		>
			<div className={ styles.field }>
				<label className={ styles.fieldLabel } htmlFor="rl-name">
					{ __( 'Name' ) }
				</label>
				<TextInput
					id="rl-name"
					size="xl"
					value={ name }
					onChange={ setName }
					invalid={ !! nameError }
					ariaDescribedBy={ nameError ? NAME_ERROR_ID : undefined }
					placeholder={ __( 'Rule Name' ) }
				/>
				{ /* Under the field: the drawer clips what sticks out beside it. */ }
				{ nameError && (
					<FieldBubble id={ NAME_ERROR_ID } stack>
						{ nameError }
					</FieldBubble>
				) }
			</div>

			<div className={ styles.fieldsRow }>
				<div className={ styles.field }>
					<span className={ styles.fieldLabel }>
						{ __( 'Scope' ) }
					</span>
					<Select
						size="lg"
						ariaLabel={ __( 'Scope' ) }
						options={ SCOPE_OPTIONS }
						value={ scopeType }
						onChange={ setScopeType }
					/>
				</div>
				<div className={ styles.field }>
					<span className={ styles.fieldLabel }>
						{ __( 'Resource Type' ) }
					</span>
					<Select
						size="lg"
						multiple
						ariaLabel={ __( 'Resource Type' ) }
						options={ contentTypeOptions }
						value={ contentTypes }
						onChange={ setContentTypes }
						valueLabel={
							contentTypes.length ? undefined : ANY_RESOURCE_TYPE
						}
						disabled={ isExpression }
					/>
				</div>
			</div>

			<ExpressionParseErrorModal
				open={ parseErrorVisible }
				onDiscard={ handleDiscard }
				onClose={ () => setParseErrorVisible( false ) }
			/>

			{ isExpression && ! expressionEditMode && (
				<div className={ styles.section }>
					<span className={ styles.fieldLabel }>
						{ __( 'When a request matches' ) }
					</span>
					<ConditionBuilder
						groups={ groups }
						onAddGroup={ handleAddGroup }
						onRemoveCondition={ handleRemoveCondition }
						onAddCondition={ handleAddCondition }
						onConditionChange={ handleConditionChange }
						fieldOperators={ RATE_LIMIT_FIELD_OPERATORS }
						error={ conditionsError }
					/>
				</div>
			) }

			{ isExpression && (
				<ExpressionField
					expression={ expression }
					editMode={ expressionEditMode }
					onToggleEdit={ handleToggleExpressionEdit }
					onChange={ handleExpressionChange }
					invalid={ expressionInvalid }
				/>
			) }

			<div className={ styles.section }>
				<div className={ styles.sectionHead }>
					<h3 className={ styles.sectionTitle }>
						{ __( 'Trigger' ) }
					</h3>
					<p className={ styles.sectionSubtitle }>
						{ __(
							'Define the request rate threshold and time window'
						) }
					</p>
				</div>
				<div className={ styles.sectionCard }>
					<div className={ styles.field }>
						<label
							className={ styles.fieldLabel }
							htmlFor="rl-requests"
						>
							{ __( 'Requests' ) }
						</label>
						<NumberInput
							id="rl-requests"
							className={ styles.numberLarge }
							min={ 1 }
							value={ threshold }
							onChange={ setThreshold }
							invalid={ !! thresholdError }
							ariaDescribedBy={
								thresholdError ? REQUESTS_ERROR_ID : undefined
							}
						/>
						{ thresholdError && (
							<FieldBubble id={ REQUESTS_ERROR_ID } stack>
								{ thresholdError }
							</FieldBubble>
						) }
					</div>
					<div className={ styles.field }>
						<span className={ styles.fieldLabel }>
							{ __( 'Value' ) }
						</span>
						<Select
							size="lg"
							ariaLabel={ __( 'Value' ) }
							options={ requestsIntervalTimeOptions }
							value={ thresholdInterval }
							onChange={ setThresholdInterval }
						/>
					</div>
				</div>
			</div>

			<div className={ styles.section }>
				<div className={ styles.sectionHead }>
					<h3 className={ styles.sectionTitle }>
						{ __( 'Response' ) }
					</h3>
					<p className={ styles.sectionSubtitle }>
						{ __(
							'Choose the action to take when the rate limit is exceeded'
						) }
					</p>
				</div>
				<div className={ styles.sectionCard }>
					<div className={ styles.field }>
						<span className={ styles.fieldLabel }>
							{ __( 'Action' ) }
						</span>
						<Select
							size="lg"
							ariaLabel={ __( 'Action' ) }
							icon={ RULE_ACTION_ICONS[ action ] }
							options={ ACTION_OPTIONS }
							value={ action }
							onChange={ setAction }
						/>
					</div>
					<div className={ styles.field }>
						<span className={ styles.fieldLabel }>
							{ __( 'Duration' ) }
						</span>
						<Select
							size="lg"
							ariaLabel={ __( 'Duration' ) }
							options={ actionTimeOptions }
							value={ actionDuration }
							onChange={ setActionDuration }
						/>
					</div>
				</div>
			</div>

			<div className={ styles.footer }>
				<Button
					variant="secondary"
					size="lg"
					onClick={ onClose }
					disabled={ isPending }
				>
					{ __( 'Cancel' ) }
				</Button>
				<Button size="lg" type="submit" disabled={ ! canSave }>
					{ SUBMIT_LABEL[ mode ] }
				</Button>
			</div>
		</form>
	);
};

export default EditRateLimitRule;
