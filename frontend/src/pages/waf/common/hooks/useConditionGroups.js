import { useState } from '@wordpress/element';
import { EXPRESSION_OPERATORS, MULTI_VALUE_OPERATORS } from '../../constants';
import {
	defaultGroup,
	insertCondition,
	insertGroup,
	removeCondition,
} from './conditionGroups';

// Shared by useEditCustomRule and useEditRateLimitRule, which both feed the
// same ConditionBuilder.
export const useConditionGroups = ( { initialGroups, fieldOperators } ) => {
	const [ groups, setGroups ] = useState( () =>
		initialGroups?.length ? initialGroups : [ defaultGroup() ]
	);

	const handleAddGroup = ( gi ) =>
		setGroups( ( prev ) => insertGroup( prev, gi ) );

	const handleAddCondition = ( gi, ci ) =>
		setGroups( ( prev ) => insertCondition( prev, gi, ci ) );

	const handleRemoveCondition = ( gi, ci ) =>
		setGroups( ( prev ) => removeCondition( prev, gi, ci ) );

	// A field change resets the operator (to the new field's first allowed
	// one) and the value. An operator change between a multi (in/not in) and
	// scalar operator reshapes the value instead — MultiSelect always deals
	// in arrays, so a stale string/array left over from the old operator
	// would render wrong.
	const handleConditionChange = ( gi, ci, field, value ) =>
		setGroups( ( prev ) =>
			prev.map( ( g, i ) => {
				if ( i !== gi ) {
					return g;
				}
				const newConditions = g.conditions.map( ( c, j ) => {
					if ( j !== ci ) {
						return c;
					}
					const updated = { ...c, [ field ]: value };
					if ( field === 'field' ) {
						const ops = fieldOperators[ value ] || [];
						updated.operator = ops[ 0 ] || EXPRESSION_OPERATORS.EQ;
						updated.value = '';
					}
					if ( field === 'operator' ) {
						const wasMulti = MULTI_VALUE_OPERATORS.includes(
							c.operator
						);
						const isMulti = MULTI_VALUE_OPERATORS.includes( value );
						if ( wasMulti !== isMulti ) {
							updated.value = isMulti
								? Array.isArray( c.value )
									? c.value
									: c.value
									? [ c.value ]
									: []
								: Array.isArray( c.value )
								? c.value[ 0 ] || ''
								: c.value;
						}
					}
					return updated;
				} );
				return { ...g, conditions: newConditions };
			} )
		);

	return {
		groups,
		setGroups,
		handleAddGroup,
		handleAddCondition,
		handleRemoveCondition,
		handleConditionChange,
	};
};
