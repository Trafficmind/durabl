import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { Select } from 'components/Select';
import { TextInput } from 'components/TextInput';
import { FieldBubble } from 'components/FieldBubble';
import { ExpressionParseErrorModal } from 'components/ExpressionParseErrorModal';
import ConditionBuilder from '../ConditionBuilder/ConditionBuilder';
import { ExpressionField } from '../../../common/ExpressionField';
import { RULE_ACTION_ICONS } from '../../../common/ruleActionIcons';
import { useEditCustomRule } from './hooks/useEditCustomRule';
import {
	CUSTOM_RULE_ACTIONS,
	CUSTOM_RULE_ACTION_LABELS,
} from '../../../constants';
import styles from '../../../common/ruleEditor.module.css';

// The drawer's title and submit label per mode, looked up rather than chosen by
// a ternary between two `__()` calls (see frontend/CLAUDE.md → i18n). The title
// also names the drawer itself (`CustomRules`).
export const EDITOR_TITLE = {
	create: __( 'Create Custom Rule' ),
	edit: __( 'Edit Custom Rule' ),
};

const SUBMIT_LABEL = {
	create: __( 'Create Rule' ),
	edit: __( 'Save' ),
};

const NAME_ERROR_ID = 'rule-name-error';

// The parse-error confirm's title for an expression that parsed but names a
// field or operator the builder does not offer here (e.g. the JA4 fingerprint
// while the rules run on this server).
const BUILDER_REFUSED_TITLE = __(
	'The builder does not offer a field or operator this expression uses'
);

const ACTION_OPTIONS = Object.values( CUSTOM_RULE_ACTIONS ).map( ( a ) => ( {
	value: a,
	label: CUSTOM_RULE_ACTION_LABELS[ a ],
} ) );

/**
 * Create/Edit Custom Rule drawer body (Figma 10595:222090). Pure render over
 * useEditCustomRule — the name, the visual condition builder, the action, a
 * read-only expression preview, and the footer actions. Rules the builder
 * can't model open in a raw expression editor fallback (still editable unless
 * managed on the platform).
 * @param root0
 * @param root0.rule
 * @param root0.isCreating
 * @param root0.onClose
 */
const EditCustomRule = ( { rule, isCreating, onClose } ) => {
	const {
		formRef,
		isReadOnly,
		fieldOperators,
		name,
		setName,
		nameError,
		action,
		setAction,
		groups,
		expression,
		expressionEditMode,
		parseErrorVisible,
		setParseErrorVisible,
		builderRefused,
		expressionInvalid,
		expressionError,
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
	} = useEditCustomRule( { rule, isCreating, onClose } );

	const mode = isCreating ? 'create' : 'edit';

	return (
		<form
			ref={ formRef }
			className={ styles.form }
			noValidate
			onSubmit={ handleSubmit }
		>
			{ isReadOnly && (
				<p className={ styles.readonlyNote }>
					{ __(
						'This rule uses fields that are managed on the Trafficmind platform and cannot be edited here'
					) }
				</p>
			) }

			<div className={ styles.field }>
				<label className={ styles.fieldLabel } htmlFor="rule-name">
					{ __( 'Name' ) }
				</label>
				<TextInput
					id="rule-name"
					size="xl"
					value={ name }
					onChange={ setName }
					invalid={ !! nameError }
					ariaDescribedBy={ nameError ? NAME_ERROR_ID : undefined }
					placeholder={ __( 'Block login bots' ) }
					disabled={ isReadOnly }
				/>
				{ /* Under the field: the drawer clips what sticks out beside it. */ }
				{ nameError && (
					<FieldBubble id={ NAME_ERROR_ID } stack>
						{ nameError }
					</FieldBubble>
				) }
			</div>

			<ExpressionParseErrorModal
				open={ parseErrorVisible }
				title={ builderRefused ? BUILDER_REFUSED_TITLE : undefined }
				onDiscard={ handleDiscard }
				onClose={ () => setParseErrorVisible( false ) }
			/>

			{ ! expressionEditMode && (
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
						fieldOperators={ fieldOperators }
						readOnly={ isReadOnly }
						error={ conditionsError }
					/>
				</div>
			) }

			<div className={ styles.field }>
				<span className={ styles.fieldLabel }>{ __( 'Then' ) }</span>
				<Select
					size="lg"
					ariaLabel={ __( 'Action' ) }
					icon={ RULE_ACTION_ICONS[ action ] }
					options={ ACTION_OPTIONS }
					value={ action }
					onChange={ setAction }
					disabled={ isReadOnly }
				/>
			</div>

			<ExpressionField
				expression={ expression }
				editMode={ expressionEditMode }
				onToggleEdit={ handleToggleExpressionEdit }
				onChange={ handleExpressionChange }
				readOnly={ isReadOnly }
				invalid={ expressionInvalid }
				error={ expressionError }
			/>

			<div className={ styles.footer }>
				<Button
					variant="secondary"
					size="lg"
					onClick={ onClose }
					disabled={ isPending }
				>
					{ __( 'Cancel' ) }
				</Button>
				{ ! isReadOnly && (
					<Button size="lg" type="submit" disabled={ ! canSave }>
						{ SUBMIT_LABEL[ mode ] }
					</Button>
				) }
			</div>
		</form>
	);
};

export default EditCustomRule;
