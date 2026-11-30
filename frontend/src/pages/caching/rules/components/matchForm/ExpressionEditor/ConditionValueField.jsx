import { __ } from 'lib/i18n';
import MultiSelect, {
	toMultiValue,
	fromMultiValue,
} from 'components/MultiSelect';
import { Select } from 'components/Select';
import { TextInput } from 'components/TextInput';
import {
	EXPRESSION_OPERATORS,
	FIELD_EXAMPLES,
	HTTP_VERSION_OPTIONS,
	RULE_TYPES,
} from '../../../constants';

const MULTI_SELECT_STYLES = {
	control: { minHeight: '44px !important' },
	valueContainer: { fontSize: 16 },
	option: { fontSize: 16 },
};

const MULTI_OPERATORS = [
	EXPRESSION_OPERATORS.IS_IN,
	EXPRESSION_OPERATORS.IS_NOT_IN,
];

// The Value field's hint before a dimension is chosen (Figma 10696:260637
// shows the query-string example there); a chosen dimension shows its own.
const NO_DIMENSION_PLACEHOLDER =
	FIELD_EXAMPLES[ RULE_TYPES.URI_QUERY_STRING ].default;

const HTTP_VERSION_SELECT_OPTIONS = HTTP_VERSION_OPTIONS.map( ( v ) => ( {
	value: v,
	label: v,
} ) );

const ConditionValueField = ( {
	field,
	cond,
	groupIdx,
	condIdx,
	onChange,
} ) => {
	const fieldExample =
		FIELD_EXAMPLES[ field ]?.[ cond.operator ] ||
		FIELD_EXAMPLES[ field ]?.default;
	const isMultiSelect = MULTI_OPERATORS.includes( cond.operator );
	const inputId = `value-${ groupIdx }-${ condIdx }`;
	const onMultiChange = ( selected ) =>
		onChange( fromMultiValue( selected ) );

	if ( field === RULE_TYPES.HTTP_VERSION ) {
		return isMultiSelect ? (
			<MultiSelect
				value={ toMultiValue( cond.value ) }
				onChange={ onMultiChange }
				options={ HTTP_VERSION_SELECT_OPTIONS }
				styles={ MULTI_SELECT_STYLES }
			/>
		) : (
			<Select
				size="lg"
				options={ HTTP_VERSION_SELECT_OPTIONS }
				value={ cond.value || '' }
				onChange={ onChange }
				ariaLabel={ __( 'Value' ) }
			/>
		);
	}

	if ( isMultiSelect ) {
		return (
			<MultiSelect
				value={ toMultiValue( cond.value ) }
				onChange={ onMultiChange }
				options={ [] }
				styles={ MULTI_SELECT_STYLES }
				isCreatable
				onCreateOption={ ( inputValue ) =>
					onChange( [ ...( cond.value || [] ), inputValue ] )
				}
				placeholder={ fieldExample || __( 'Type and press Enter' ) }
			/>
		);
	}

	return (
		<TextInput
			id={ inputId }
			size="xl"
			value={ cond.value ?? '' }
			onChange={ onChange }
			placeholder={ fieldExample || NO_DIMENSION_PLACEHOLDER }
			ariaLabel={ __( 'Value' ) }
		/>
	);
};

export default ConditionValueField;
