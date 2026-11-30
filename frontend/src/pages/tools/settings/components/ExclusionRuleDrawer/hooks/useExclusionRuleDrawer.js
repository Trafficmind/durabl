import { useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import {
	ATTRIBUTES,
	ATTRIBUTE_OPERATORS,
	OPERATORS,
	VALUE_OPTIONS,
	emptyCondition,
	isComplete,
	parseExpression,
	toExpression,
	toExpressionLines,
} from '../exclusionConditions';

const ATTRIBUTE_OPTIONS = Object.entries( ATTRIBUTES ).map(
	( [ value, label ] ) => ( { value, label } )
);

const operatorOptions = ( attribute ) =>
	( ATTRIBUTE_OPERATORS[ attribute ] || [] ).map( ( value ) => ( {
		value,
		label: OPERATORS[ value ],
	} ) );

const emptyGroup = () => ( { conditions: [ emptyCondition() ] } );

// These operators take several values, typed separated by commas.
const LIST_OPERATORS = [ 'one_of', 'in' ];

// An incomplete rule, refused on Create or Save in words the other rule
// drawers (WAF's) and this drawer's empty preview already use.
const REQUIRED = {
	name: __( 'Name is required' ),
	conditions: __( 'Add conditions to build your rule expression' ),
	expression: __( 'Expression is required' ),
};

// A condition left incomplete beside a complete one, refused at its part still
// to fill in the words that part's own field asks with.
const PART_TO_FILL = {
	attribute: __( 'Select an attribute' ),
	operator: __( 'Select an operator' ),
	value: __( 'Enter a value' ),
	choice: __( 'Select a value' ),
};

/**
 * The part of a condition still to fill, in the order it is filled: the
 * attribute, then the operator, then the value.
 *
 * @param {Object} [condition] `{ attribute, operator, value }`
 * @return {string} `attribute`, `operator` or `value`
 */
const partToFill = ( condition ) => {
	if ( ! condition?.attribute ) {
		return 'attribute';
	}
	return ATTRIBUTE_OPERATORS[ condition.attribute ]?.includes(
		condition.operator
	)
		? 'value'
		: 'operator';
};

/**
 * The first condition still incomplete, in reading order, and its part to fill.
 *
 * @param {Array} groups `[ { conditions: [ … ] } ]`
 * @return {?{gi: number, ci: number, part: string}} null when every one is complete
 */
const firstIncomplete = ( groups ) => {
	for ( let gi = 0; gi < groups.length; gi++ ) {
		const ci = groups[ gi ].conditions.findIndex(
			( condition ) => ! isComplete( condition )
		);
		if ( ci >= 0 ) {
			return {
				gi,
				ci,
				part: partToFill( groups[ gi ].conditions[ ci ] ),
			};
		}
	}
	return null;
};

/**
 * What a refused condition's part says: a value picked from a list is
 * selected, a typed one entered.
 *
 * @param {Object} condition
 * @param {string} part      `attribute`, `operator` or `value`
 * @return {string} the message
 */
const partMessage = ( condition, part ) =>
	'value' === part && VALUE_OPTIONS[ condition.attribute ]
		? PART_TO_FILL.choice
		: PART_TO_FILL[ part ];

/**
 * Business hook for the rule drawer: the rule's name, its condition groups —
 * AND adds a condition to the last group, OR starts a new group; a
 * condition's own And inserts one after it in its group, its Or a new group
 * after its group — and the expression they read as. "Edit Expression" swaps the builder for the
 * expression as free text; going back reads the text into conditions again
 * when it can.
 *
 * An edited rule is read into conditions too. One the builder cannot read
 * opens in the expression text as it is stored.
 *
 * @param {Object}      props
 * @param {Object|null} props.rule           the rule being edited, null for a new one
 * @param {boolean}     props.saving         a save is in flight
 * @param {Function}    props.onSave         `( { name, expression } ) => void`
 * @param {?Object}     [props.refused]      `{ name, expression }` the server refused
 *                                           on the last save (null where it did not)
 * @param {Function}    [props.focusInvalid] puts the focus on the form's first
 *                                           invalid field (the form's ref is the
 *                                           caller's)
 */
export const useExclusionRuleDrawer = ( {
	rule,
	saving,
	onSave,
	refused = null,
	focusInvalid,
} ) => {
	// Refused on Create or Save, the client's own check; each goes with an
	// edit of its field.
	const [ errors, setErrors ] = useState( {} );
	const clear = ( ...keys ) =>
		setErrors( ( prev ) =>
			keys.some( ( key ) => prev[ key ] )
				? {
						...prev,
						...Object.fromEntries(
							keys.map( ( key ) => [ key, null ] )
						),
				  }
				: prev
		);
	// Every edit of the conditions answers their error.
	const editGroups = ( update ) => {
		clear( 'conditions' );
		setGroups( update );
	};
	const [ parsed ] = useState( () =>
		rule ? parseExpression( rule.expression ) : null
	);
	const [ name, setName ] = useState( rule?.name ?? '' );
	const [ groups, setGroups ] = useState( parsed ?? [ emptyGroup() ] );
	const [ editingExpression, setEditingExpression ] = useState(
		Boolean( rule ) && ! parsed
	);
	const [ rawExpression, setRawExpression ] = useState(
		rule && ! parsed ? rule.expression : ''
	);

	const compiled = toExpression( groups );
	const expression = editingExpression ? rawExpression : compiled;
	const updateCondition = ( gi, ci, patch ) =>
		editGroups( ( prev ) =>
			prev.map( ( group, i ) =>
				i === gi
					? {
							conditions: group.conditions.map( ( c, j ) =>
								j === ci ? { ...c, ...patch } : c
							),
					  }
					: group
			)
		);

	// Create stays offered while nothing is in flight, so an incomplete rule
	// answers with its errors. A condition left incomplete refuses the save
	// rather than being dropped from the expression, which would widen the
	// rule without a word.
	const canSave = ! saving;
	// Where the conditions' refusal is said: the first incomplete condition's
	// part still to fill. Any edit of the conditions answers the refusal, so
	// this is the condition it was made for.
	const missing =
		errors.conditions && ! editingExpression
			? firstIncomplete( groups )
			: null;

	return {
		name,
		setName: ( value ) => {
			clear( 'name' );
			setName( value );
		},
		// Red on the client's refusal, or while the field still holds what
		// the server refused.
		nameInvalid:
			Boolean( errors.name ) ||
			( Boolean( refused?.name ) && refused.name === name.trim() ),
		nameError: errors.name || null,
		expressionInvalid:
			Boolean( errors.expression ) ||
			( Boolean( refused?.expression ) &&
				refused.expression === expression.trim() ),
		expressionError: errors.expression || null,
		// No condition complete, or one left incomplete: said at the first
		// incomplete condition's part still to fill.
		conditionsError: errors.conditions || null,
		groups: groups.map( ( group, gi ) => ( {
			key: gi,
			conditions: group.conditions.map( ( condition, ci ) => ( {
				key: `${ gi }-${ ci }`,
				...condition,
				operatorOptions: operatorOptions( condition.attribute ),
				valueOptions: VALUE_OPTIONS[ condition.attribute ] ?? null,
				isList: LIST_OPERATORS.includes( condition.operator ),
				invalidPart:
					missing && gi === missing.gi && ci === missing.ci
						? missing.part
						: null,
			} ) ),
		} ) ),
		attributeOptions: ATTRIBUTE_OPTIONS,
		// A new attribute takes its first operator and drops the old value.
		setAttribute: ( gi, ci, attribute ) =>
			updateCondition( gi, ci, {
				attribute,
				operator: ATTRIBUTE_OPERATORS[ attribute ]?.[ 0 ] ?? '',
				value: '',
			} ),
		setOperator: ( gi, ci, operator ) =>
			updateCondition( gi, ci, { operator } ),
		setValue: ( gi, ci, value ) => updateCondition( gi, ci, { value } ),
		addCondition: () =>
			editGroups( ( prev ) =>
				prev.map( ( group, i ) =>
					i === prev.length - 1
						? {
								conditions: [
									...group.conditions,
									emptyCondition(),
								],
						  }
						: group
				)
			),
		addGroup: () => editGroups( ( prev ) => [ ...prev, emptyGroup() ] ),
		insertCondition: ( gi, ci ) =>
			editGroups( ( prev ) =>
				prev.map( ( group, i ) =>
					i === gi
						? {
								conditions: [
									...group.conditions.slice( 0, ci + 1 ),
									emptyCondition(),
									...group.conditions.slice( ci + 1 ),
								],
						  }
						: group
				)
			),
		insertGroup: ( gi ) =>
			editGroups( ( prev ) => [
				...prev.slice( 0, gi + 1 ),
				emptyGroup(),
				...prev.slice( gi + 1 ),
			] ),
		removeCondition: ( gi, ci ) =>
			editGroups( ( prev ) => {
				const next = prev
					.map( ( group, i ) =>
						i === gi
							? {
									conditions: group.conditions.filter(
										( _, j ) => j !== ci
									),
							  }
							: group
					)
					.filter( ( group ) => group.conditions.length );
				return next.length ? next : [ emptyGroup() ];
			} ),
		expression,
		expressionLines: editingExpression ? [] : toExpressionLines( groups ),
		editingExpression,
		setRawExpression: ( value ) => {
			clear( 'expression' );
			setRawExpression( value );
		},
		toggleExpression: () => {
			clear( 'conditions', 'expression' );
			if ( editingExpression ) {
				const read = parseExpression( rawExpression );
				if ( read ) {
					setGroups( read );
				}
			} else {
				setRawExpression( compiled );
			}
			setEditingExpression( ! editingExpression );
		},
		canSave,
		// The drawer's form submit: Create or Save, or Enter in a field.
		save: ( event ) => {
			event?.preventDefault();
			if ( ! canSave ) {
				return;
			}
			const refusals = {};
			if ( ! name.trim() ) {
				refusals.name = REQUIRED.name;
			}
			if ( editingExpression && ! rawExpression.trim() ) {
				refusals.expression = REQUIRED.expression;
			}
			if ( ! editingExpression ) {
				const incomplete = firstIncomplete( groups );
				if ( ! compiled ) {
					refusals.conditions = REQUIRED.conditions;
				} else if ( incomplete ) {
					refusals.conditions = partMessage(
						groups[ incomplete.gi ].conditions[ incomplete.ci ],
						incomplete.part
					);
				}
			}
			setErrors( refusals );
			if ( Object.keys( refusals ).length ) {
				focusInvalid?.();
				return;
			}
			onSave( { name: name.trim(), expression: expression.trim() } );
		},
	};
};
