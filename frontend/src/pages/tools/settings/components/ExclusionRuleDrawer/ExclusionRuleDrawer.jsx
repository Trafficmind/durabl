import { Fragment } from '@wordpress/element';
import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { Drawer } from 'components/Drawer';
import { FieldBubble } from 'components/FieldBubble';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { Select } from 'components/Select';
import { TextArea } from 'components/TextArea';
import { TextInput } from 'components/TextInput';
import {
	ListPlusIcon,
	SquareSplitVerticalIcon,
	Trash2Icon,
} from 'assets/icons';
import { useExclusionRuleDrawer } from './hooks/useExclusionRuleDrawer';
import styles from './styles.module.css';

// Looked up rather than chosen by a ternary between two `__()` calls
// (frontend/CLAUDE.md → i18n).
const TITLES = {
	create: __( 'Create exclusion rule' ),
	edit: __( 'Edit exclusion rule' ),
};
const SAVE_LABELS = {
	create: __( 'Create rule' ),
	edit: __( 'Save rule' ),
};

const SUBTITLE = __(
	'Define conditions to bypass request inspection. Matching requests will be excluded from traffic logs'
);
const CONDITIONS_HINT = __(
	'Specify which requests to ignore. Combine conditions using AND or OR to define your matching criteria'
);

const VALUE_PLACEHOLDER = __( 'Enter a value' );
const LIST_PLACEHOLDER = __( 'Enter values separated by commas' );

// The expression's mode switch, looked up rather than chosen by a ternary
// between two `__()` calls (frontend/CLAUDE.md → i18n).
const EXPRESSION_TOGGLE = {
	edit: __( 'Edit expression' ),
	back: __( 'Back to conditions' ),
};

// The expression's heading: a preview of the conditions, or the text itself
// while it is edited (no hint then).
const EXPRESSION_TITLES = {
	preview: __( 'Expression preview' ),
	edit: __( 'Expression' ),
};
const EXPRESSION_HINT = __(
	'Review the combined conditions that determine which requests will be ignored'
);

// The ⋮ menu's items; the buttons under the groups read as the pills do.
const AND_LABEL = __( 'And' );
const OR_LABEL = __( 'Or' );
const AND_BUTTON = __( 'AND' );
const OR_BUTTON = __( 'OR' );

// The messages of a refused Create or Save, each under its field.
const NAME_ERROR_ID = 'tm-er-name-error';
const CONDITIONS_ERROR_ID = 'tm-er-conditions-error';
const EXPRESSION_ERROR_ID = 'tm-er-expression-error';

const ConditionField = ( { labelId, label, className, children } ) => (
	<div className={ classNames( styles.conditionField, className ) }>
		<span id={ labelId } className={ styles.fieldLabel }>
			{ label }
		</span>
		{ children }
	</div>
);

const Combinator = ( { label, or = false } ) => (
	<div className={ classNames( styles.combinator, or && styles.or ) }>
		<span className={ styles.pill }>{ label }</span>
		<span className={ styles.combinatorLine } aria-hidden="true" />
	</div>
);

// The first condition's part still to fill, when no condition is complete:
// framed, pointing at the conditions' message, which stands under it.
const marks = ( condition, part ) =>
	part === condition.invalidPart ? CONDITIONS_ERROR_ID : undefined;
const bubble = ( condition, part, error ) =>
	part === condition.invalidPart &&
	error && (
		<FieldBubble id={ CONDITIONS_ERROR_ID } stack>
			{ error }
		</FieldBubble>
	);

const ConditionRow = ( {
	condition,
	error,
	attributeOptions,
	onAttribute,
	onOperator,
	onValue,
	onAnd,
	onOr,
	onDelete,
} ) => (
	<div className={ styles.condition }>
		<div className={ styles.conditionFields }>
			<ConditionField
				labelId={ `tm-er-${ condition.key }-attribute` }
				label={ __( 'Request attribute' ) }
			>
				<Select
					size="lg"
					options={ attributeOptions }
					value={ condition.attribute }
					onChange={ onAttribute }
					placeholder={ __( 'Select an attribute' ) }
					ariaLabelledBy={ `tm-er-${ condition.key }-attribute` }
					error={ 'attribute' === condition.invalidPart }
					ariaDescribedBy={ marks( condition, 'attribute' ) }
				/>
				{ bubble( condition, 'attribute', error ) }
			</ConditionField>
			<ConditionField
				labelId={ `tm-er-${ condition.key }-operator` }
				label={ __( 'Operator' ) }
			>
				<Select
					size="lg"
					options={ condition.operatorOptions }
					value={ condition.operator }
					onChange={ onOperator }
					placeholder={ __( 'Select an operator' ) }
					disabled={ ! condition.attribute }
					ariaLabelledBy={ `tm-er-${ condition.key }-operator` }
					error={ 'operator' === condition.invalidPart }
					ariaDescribedBy={ marks( condition, 'operator' ) }
				/>
				{ bubble( condition, 'operator', error ) }
			</ConditionField>
			<ConditionField
				labelId={ `tm-er-${ condition.key }-value` }
				label={ __( 'Value' ) }
				className={ styles.conditionValue }
			>
				{ condition.valueOptions ? (
					<Select
						size="lg"
						options={ condition.valueOptions }
						value={ condition.value }
						onChange={ onValue }
						placeholder={ __( 'Select a value' ) }
						ariaLabelledBy={ `tm-er-${ condition.key }-value` }
						error={ 'value' === condition.invalidPart }
						ariaDescribedBy={ marks( condition, 'value' ) }
					/>
				) : (
					<TextInput
						size="xl"
						value={ condition.value }
						onChange={ onValue }
						placeholder={
							condition.isList
								? LIST_PLACEHOLDER
								: VALUE_PLACEHOLDER
						}
						ariaLabel={ __( 'Value' ) }
						invalid={ 'value' === condition.invalidPart }
						ariaDescribedBy={ marks( condition, 'value' ) }
					/>
				) }
				{ bubble( condition, 'value', error ) }
			</ConditionField>
		</div>
		<div className={ styles.conditionActions }>
			<RowActionsMenu
				hug
				large
				label={ __( 'Condition actions' ) }
				menuClassName={ styles.conditionMenu }
				items={ [
					{
						key: 'and',
						label: AND_LABEL,
						icon: <ListPlusIcon size={ 20 } />,
						onClick: onAnd,
					},
					{
						key: 'or',
						label: OR_LABEL,
						icon: <SquareSplitVerticalIcon size={ 20 } />,
						onClick: onOr,
					},
					{
						key: 'delete',
						label: __( 'Delete' ),
						icon: <Trash2Icon size={ 20 } />,
						onClick: onDelete,
					},
				] }
			/>
		</div>
	</div>
);

/**
 * Create or edit an exclusion rule (laid out as Figma's "Create Custom Rule"
 * drawer, 10595:222090; its texts are the "Create exclusion rule" frame's,
 * 10479:121289): a name, the conditions a request must match — combined with
 * AND inside a group and OR between groups — and the expression they read as.
 *
 * @param {Object}      props
 * @param {Object|null} props.rule         the rule being edited, null for a new one
 * @param {boolean}     props.saving       a save is in flight
 * @param {Function}    props.onSave       `( { name, expression } ) => void`
 * @param {?Object}     props.refused      `{ name, expression }` the server refused on
 *                                         the last save
 * @param {Object}      props.formRef      the form's ref, which a refused save focuses
 *                                         the first invalid field of
 * @param {Function}    props.focusInvalid puts the focus on that field
 * @param {Function}    props.onClose      closes the drawer
 */
export const ExclusionRuleDrawer = ( {
	rule,
	saving,
	refused,
	formRef,
	focusInvalid,
	onSave,
	onClose,
} ) => {
	const {
		name,
		setName,
		nameInvalid,
		nameError,
		expressionInvalid,
		expressionError,
		conditionsError,
		groups,
		attributeOptions,
		setAttribute,
		setOperator,
		setValue,
		addCondition,
		addGroup,
		insertCondition,
		insertGroup,
		removeCondition,
		expression,
		expressionLines,
		editingExpression,
		setRawExpression,
		toggleExpression,
		canSave,
		save,
	} = useExclusionRuleDrawer( {
		rule,
		saving,
		onSave,
		refused,
		focusInvalid,
	} );
	const mode = rule ? 'edit' : 'create';

	return (
		<Drawer
			open
			onClose={ onClose }
			spacious
			label={ TITLES[ mode ] }
			title={ <span className={ styles.title }>{ TITLES[ mode ] }</span> }
			subtitle={ <span className={ styles.subtitle }>{ SUBTITLE }</span> }
		>
			<form
				ref={ formRef }
				className={ styles.form }
				noValidate
				onSubmit={ save }
			>
				<div className={ styles.field }>
					<label className={ styles.label } htmlFor="tm-er-name">
						{ __( 'Rule name' ) }
					</label>
					<TextInput
						id="tm-er-name"
						size="xl"
						value={ name }
						onChange={ setName }
						invalid={ nameInvalid }
						ariaDescribedBy={
							nameError ? NAME_ERROR_ID : undefined
						}
						placeholder={ __( 'Enter a descriptive rule name' ) }
					/>
					{ nameError && (
						<FieldBubble id={ NAME_ERROR_ID } stack>
							{ nameError }
						</FieldBubble>
					) }
				</div>

				{ ! editingExpression && (
					<div className={ styles.conditions }>
						<div className={ styles.sectionHead }>
							<span className={ styles.label }>
								{ __( 'Matching conditions' ) }
							</span>
							<p className={ styles.description }>
								{ CONDITIONS_HINT }
							</p>
						</div>
						<div className={ styles.groups }>
							{ groups.map( ( group, gi ) => (
								<Fragment key={ group.key }>
									{ gi > 0 && (
										<Combinator label={ __( 'OR' ) } or />
									) }
									<div className={ styles.group }>
										{ group.conditions.map(
											( condition, ci ) => (
												<Fragment key={ condition.key }>
													{ ci > 0 && (
														<Combinator
															label={ __(
																'AND'
															) }
														/>
													) }
													<ConditionRow
														condition={ condition }
														error={
															conditionsError
														}
														attributeOptions={
															attributeOptions
														}
														onAttribute={ (
															value
														) =>
															setAttribute(
																gi,
																ci,
																value
															)
														}
														onOperator={ (
															value
														) =>
															setOperator(
																gi,
																ci,
																value
															)
														}
														onValue={ ( value ) =>
															setValue(
																gi,
																ci,
																value
															)
														}
														onAnd={ () =>
															insertCondition(
																gi,
																ci
															)
														}
														onOr={ () =>
															insertGroup( gi )
														}
														onDelete={ () =>
															removeCondition(
																gi,
																ci
															)
														}
													/>
												</Fragment>
											)
										) }
									</div>
								</Fragment>
							) ) }

							<div className={ styles.combine }>
								<Button
									variant="secondary"
									size="lg"
									onClick={ addCondition }
								>
									{ AND_BUTTON }
								</Button>
								<Button
									variant="secondary"
									size="lg"
									onClick={ addGroup }
								>
									{ OR_BUTTON }
								</Button>
							</div>
						</div>
					</div>
				) }

				<div className={ styles.field }>
					<div className={ styles.expressionHead }>
						<div className={ styles.expressionHeadText }>
							<span
								id="tm-er-expression"
								className={ styles.label }
							>
								{
									EXPRESSION_TITLES[
										editingExpression ? 'edit' : 'preview'
									]
								}
							</span>
							{ ! editingExpression && (
								<p
									id="tm-er-expression-hint"
									className={ styles.description }
								>
									{ EXPRESSION_HINT }
								</p>
							) }
						</div>
						<Button
							variant="link"
							className={ styles.expressionToggle }
							onClick={ toggleExpression }
						>
							{
								EXPRESSION_TOGGLE[
									editingExpression ? 'back' : 'edit'
								]
							}
						</Button>
					</div>
					{ editingExpression ? (
						<div className={ styles.expressionEditor }>
							<TextArea
								size="lg"
								rows={ 6 }
								value={ expression }
								onChange={ setRawExpression }
								invalid={ expressionInvalid }
								ariaDescribedBy={
									expressionError
										? EXPRESSION_ERROR_ID
										: undefined
								}
								ariaLabel={ __( 'Expression' ) }
								spellCheck={ false }
							/>
							{ expressionError && (
								<FieldBubble id={ EXPRESSION_ERROR_ID } stack>
									{ expressionError }
								</FieldBubble>
							) }
						</div>
					) : (
						<div
							className={ classNames(
								styles.expression,
								expressionInvalid && styles.expressionInvalid
							) }
							role="group"
							aria-labelledby="tm-er-expression"
							aria-describedby="tm-er-expression-hint"
							// A refused expression takes the focus here, as
							// WAF's preview does: `aria-invalid` is not
							// allowed on a group.
							data-invalid={
								expressionInvalid ? 'true' : undefined
							}
							tabIndex={ expressionInvalid ? -1 : undefined }
						>
							{ expressionLines.length ? (
								expressionLines.map( ( line, i ) => (
									<div key={ i } className={ styles.line }>
										<span
											className={ styles.lineNumber }
											aria-hidden="true"
										>
											{ i + 1 }
										</span>
										<span className={ styles.lineText }>
											{ line }
										</span>
									</div>
								) )
							) : (
								<span className={ styles.expressionEmpty }>
									{ __(
										'Add conditions to build your rule expression'
									) }
								</span>
							) }
						</div>
					) }
				</div>

				<div className={ styles.footer }>
					<Button variant="secondary" size="lg" onClick={ onClose }>
						{ __( 'Cancel' ) }
					</Button>
					<Button size="lg" type="submit" disabled={ ! canSave }>
						{ SAVE_LABELS[ mode ] }
					</Button>
				</div>
			</form>
		</Drawer>
	);
};
