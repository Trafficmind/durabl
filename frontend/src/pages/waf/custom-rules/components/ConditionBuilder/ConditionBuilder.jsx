import { Fragment } from '@wordpress/element';
import classNames from 'classnames';
import MultiSelect, {
	toMultiValue,
	fromMultiValue,
} from 'components/MultiSelect';
import { __ } from 'lib/i18n';
import { Select } from 'components/Select';
import { SearchableSelect } from 'components/SearchableSelect';
import { TextInput } from 'components/TextInput';
import { FieldBubble } from 'components/FieldBubble';
import { Button } from 'components/Button';
import { RowActionsMenu } from 'components/RowActionsMenu';
import { Flag } from 'components/Flag';
import { Note } from 'components/Note';
import {
	ListPlusIcon,
	SquareSplitVerticalIcon,
	Trash2Icon,
} from 'assets/icons';
import { getCountryOptions } from 'lib/countries';
import {
	CUSTOM_WAF_RULE_TYPES,
	CUSTOM_WAF_RULE_TYPES_LABELS,
	CUSTOM_RULES_FIELD_OPERATORS,
	EXPRESSION_OPERATOR_LABELS,
	HTTP_METHODS,
	HTTP_VERSION_OPTIONS,
	FIELD_EXAMPLES,
	MULTI_VALUE_OPERATORS,
} from '../../../constants';
import { CountryRulesNotice } from '../../../common/CountryRulesNotice';
import styles from './condition-builder.module.css';

const COUNTRY_OPTIONS = getCountryOptions().map( ( c ) => ( {
	value: c.value,
	label: c.label,
	icon: <Flag code={ c.value } size={ 20 } round />,
} ) );
const MULTI_SELECT_STYLES = {
	control: { minHeight: '44px !important' },
	valueContainer: { fontSize: 16 },
	option: { fontSize: 16 },
};
const HTTP_METHOD_OPTIONS = HTTP_METHODS.map( ( m ) => ( {
	value: m,
	label: m,
} ) );

// The message of conditions that build no expression, said under the part
// of the first condition still to fill.
const CONDITIONS_ERROR_ID = 'rule-conditions-error';

/**
 * The part of a condition still to fill, in the order it is filled: the
 * attribute, then the operator (offered once an attribute is chosen), then the
 * value.
 *
 * @param {Object} [condition] `{ field, operator, value }`
 * @return {string} `field`, `operator` or `value`
 */
const missingPart = ( condition ) => {
	if ( ! condition?.field ) {
		return 'field';
	}
	return condition.operator ? 'value' : 'operator';
};

// Pure presentational pick: which value widget a condition uses. Country →
// searchable flag select (or MultiSelect for in/not-in), method → plain select
// (or MultiSelect for in/not-in), version → plain select, any other in/not-in →
// creatable MultiSelect, everything else → free-text.
const renderValueInput = ( condition, onChange, invalid = false ) => {
	const { field, operator, value } = condition;
	const isMulti = MULTI_VALUE_OPERATORS.includes( operator );
	const example = FIELD_EXAMPLES[ field ]?.[ operator ] || '';
	const onMultiChange = ( selected ) =>
		onChange( fromMultiValue( selected ) );
	const describedBy = invalid ? CONDITIONS_ERROR_ID : undefined;

	if ( field === CUSTOM_WAF_RULE_TYPES.COUNTRY ) {
		return isMulti ? (
			<MultiSelect
				value={ toMultiValue( value ) }
				onChange={ onMultiChange }
				options={ COUNTRY_OPTIONS }
				placeholder={ __( 'Select countries' ) }
				styles={ MULTI_SELECT_STYLES }
				aria-label={ __( 'Value' ) }
				invalid={ invalid }
				ariaErrorMessage={ describedBy }
			/>
		) : (
			<SearchableSelect
				size="lg"
				options={ COUNTRY_OPTIONS }
				value={ value }
				onChange={ onChange }
				placeholder={ __( 'Select country' ) }
				error={ invalid }
			/>
		);
	}
	if ( field === CUSTOM_WAF_RULE_TYPES.REQUEST_METHOD ) {
		return isMulti ? (
			<MultiSelect
				value={ toMultiValue( value ) }
				onChange={ onMultiChange }
				options={ HTTP_METHOD_OPTIONS }
				placeholder={ __( 'Select methods' ) }
				styles={ MULTI_SELECT_STYLES }
				aria-label={ __( 'Value' ) }
				invalid={ invalid }
				ariaErrorMessage={ describedBy }
			/>
		) : (
			<Select
				size="lg"
				ariaLabel={ __( 'Value' ) }
				options={ HTTP_METHOD_OPTIONS }
				value={ value }
				onChange={ onChange }
				placeholder={ __( 'Select method' ) }
				error={ invalid }
				ariaDescribedBy={ describedBy }
			/>
		);
	}
	if ( field === CUSTOM_WAF_RULE_TYPES.HTTP_VERSION ) {
		return (
			<Select
				size="lg"
				ariaLabel={ __( 'Value' ) }
				options={ HTTP_VERSION_OPTIONS }
				value={ value }
				onChange={ onChange }
				placeholder={ __( 'Select version' ) }
				error={ invalid }
				ariaDescribedBy={ describedBy }
			/>
		);
	}
	if ( isMulti ) {
		return (
			<MultiSelect
				value={ toMultiValue( value ) }
				onChange={ onMultiChange }
				options={ [] }
				isCreatable
				onCreateOption={ ( inputValue ) =>
					onChange( [
						...( Array.isArray( value ) ? value : [] ),
						inputValue,
					] )
				}
				placeholder={ example || __( 'Enter values, press Enter' ) }
				styles={ MULTI_SELECT_STYLES }
				aria-label={ __( 'Value' ) }
				invalid={ invalid }
				ariaErrorMessage={ describedBy }
			/>
		);
	}
	return (
		<TextInput
			size="xl"
			value={ value }
			onChange={ onChange }
			ariaLabel={ __( 'Value' ) }
			placeholder={ example || __( 'Enter a value' ) }
			invalid={ invalid }
			ariaDescribedBy={ describedBy }
		/>
	);
};

/**
 * Visual condition builder (Figma 10595:222117) — OR-separated groups of
 * AND-separated conditions. Each group is a box of condition rows (attribute,
 * operator and value, then a ⋮ menu that adds a condition after the row (And),
 * a group after the row's group (Or) or removes the row), joined by AND / OR
 * pills, with And / Or buttons under them that add a condition to the last
 * group or a new group. Owns no state; all mutations flow through the handler
 * props from useEditCustomRule.
 *
 * @param {Object}   props
 * @param {Array}    props.groups
 * @param {Function} props.onAddGroup        `( afterGroup? ) => void`
 * @param {Function} props.onRemoveCondition `( gi, ci ) => void`
 * @param {Function} props.onAddCondition    `( gi, afterCondition? ) => void`
 * @param {Function} props.onConditionChange
 * @param {Object}   [props.fieldOperators]
 * @param {boolean}  [props.readOnly]
 * @param {?string}  [props.error]           the conditions build no expression: this
 *                                           message under the first condition's part
 *                                           still to fill, which is framed (and takes
 *                                           the focus of a refused save)
 */
const ConditionBuilder = ( {
	groups,
	onAddGroup,
	onRemoveCondition,
	onAddCondition,
	onConditionChange,
	fieldOperators = CUSTOM_RULES_FIELD_OPERATORS,
	readOnly = false,
	error = null,
} ) => {
	// Only the first condition is marked, at the part to fill next: with no
	// condition complete, that is where the expression starts.
	const missing = error
		? missingPart( groups[ 0 ]?.conditions?.[ 0 ] )
		: null;
	const marks = ( gi, ci, part ) => 0 === gi && 0 === ci && missing === part;
	const bubble = (
		<FieldBubble id={ CONDITIONS_ERROR_ID } stack>
			{ error }
		</FieldBubble>
	);

	const fieldOptions = Object.keys( fieldOperators ).map( ( type ) => ( {
		value: type,
		label: CUSTOM_WAF_RULE_TYPES_LABELS[ type ],
	} ) );

	const lastGroup = groups.length - 1;

	const separator = ( label, pillClass, separatorClass ) => (
		<div className={ classNames( styles.separator, separatorClass ) }>
			<span className={ classNames( styles.pill, pillClass ) }>
				{ label }
			</span>
			<span className={ styles.line } />
		</div>
	);

	const menuItems = ( gi, ci ) => [
		{
			key: 'and',
			label: __( 'And' ),
			icon: <ListPlusIcon size={ 20 } />,
			onClick: () => onAddCondition( gi, ci ),
		},
		{
			key: 'or',
			label: __( 'Or' ),
			icon: <SquareSplitVerticalIcon size={ 20 } />,
			onClick: () => onAddGroup( gi ),
		},
		{
			key: 'delete',
			label: __( 'Delete' ),
			icon: <Trash2Icon size={ 20 } />,
			onClick: () => onRemoveCondition( gi, ci ),
		},
	];

	return (
		<div className={ styles.builder }>
			{ groups.map( ( group, gi ) => (
				<Fragment key={ gi }>
					{ gi > 0 &&
						separator( __( 'OR' ), styles.orPill, styles.between ) }
					<div className={ styles.group }>
						{ group.conditions.map( ( cond, ci ) => (
							<Fragment key={ `${ gi }-${ ci }` }>
								{ ci > 0 &&
									separator( __( 'AND' ), styles.andPill ) }
								<div className={ styles.row }>
									<div className={ styles.control }>
										<Select
											size="lg"
											ariaLabel={ __(
												'Request attribute'
											) }
											options={ fieldOptions }
											value={ cond.field }
											onChange={ ( val ) =>
												onConditionChange(
													gi,
													ci,
													'field',
													val
												)
											}
											placeholder={ __(
												'Select an attribute'
											) }
											disabled={ readOnly }
											error={ marks( gi, ci, 'field' ) }
											ariaDescribedBy={
												marks( gi, ci, 'field' )
													? CONDITIONS_ERROR_ID
													: undefined
											}
										/>
										{ marks( gi, ci, 'field' ) && bubble }
									</div>
									<div className={ styles.control }>
										<Select
											size="lg"
											ariaLabel={ __( 'Operator' ) }
											options={ (
												fieldOperators[ cond.field ] ||
												[]
											).map( ( op ) => ( {
												value: op,
												label:
													EXPRESSION_OPERATOR_LABELS[
														op
													] || op,
											} ) ) }
											value={ cond.operator }
											onChange={ ( val ) =>
												onConditionChange(
													gi,
													ci,
													'operator',
													val
												)
											}
											placeholder={ __(
												'Select an operator'
											) }
											disabled={
												readOnly || ! cond.field
											}
											error={ marks(
												gi,
												ci,
												'operator'
											) }
											ariaDescribedBy={
												marks( gi, ci, 'operator' )
													? CONDITIONS_ERROR_ID
													: undefined
											}
										/>
										{ marks( gi, ci, 'operator' ) &&
											bubble }
									</div>
									<div className={ styles.control }>
										{ renderValueInput(
											cond,
											( val ) =>
												onConditionChange(
													gi,
													ci,
													'value',
													val
												),
											marks( gi, ci, 'value' )
										) }
										{ marks( gi, ci, 'value' ) && bubble }
									</div>
									{ ! readOnly && (
										<div className={ styles.menuSlot }>
											<RowActionsMenu
												label={ __(
													'Condition actions'
												) }
												menuClassName={ styles.menu }
												large
												items={ menuItems( gi, ci ) }
											/>
										</div>
									) }
								</div>
								{ cond.field ===
									CUSTOM_WAF_RULE_TYPES.COUNTRY && (
									<CountryRulesNotice />
								) }
								{ cond.field === CUSTOM_WAF_RULE_TYPES.JA4 && (
									<Note tone="neutral" fill>
										{ __(
											"The JA4 fingerprint identifies the TLS (Transport Layer Security) client that connects to the Trafficmind edge. When traffic reaches the edge through another proxy, such as Cloudflare, it is the proxy's fingerprint, not the visitor's. A request without TLS (plain HTTP) has no fingerprint. A condition with “does not equal”, “is not in” or “does not start with” therefore also matches every request without TLS and every request through a proxy whose fingerprint the condition does not list. Only the Trafficmind edge can read the fingerprint, so a rule with this condition works only at the edge: this server skips the whole rule, its other conditions included. To keep those conditions working on this server, put them in a separate rule."
										) }
									</Note>
								) }
							</Fragment>
						) ) }
					</div>
				</Fragment>
			) ) }

			{ ! readOnly && (
				<div className={ styles.addRow }>
					<Button
						variant="secondary"
						size="lg"
						onClick={ () => onAddCondition( lastGroup ) }
					>
						{ __( 'And' ) }
					</Button>
					<Button
						variant="secondary"
						size="lg"
						onClick={ () => onAddGroup() }
					>
						{ __( 'Or' ) }
					</Button>
				</div>
			) }
		</div>
	);
};

export default ConditionBuilder;
