import { EXPRESSION_OPERATORS } from '../../constants';

export const defaultCondition = () => ( {
	field: '',
	operator: EXPRESSION_OPERATORS.EQ,
	value: '',
} );

export const defaultGroup = () => ( { conditions: [ defaultCondition() ] } );

const insertAt = ( list, at, item ) => [
	...list.slice( 0, at ),
	item,
	...list.slice( at ),
];

export const insertGroup = ( groups, afterGroup ) =>
	insertAt(
		groups,
		undefined === afterGroup ? groups.length : afterGroup + 1,
		defaultGroup()
	);

export const insertCondition = ( groups, gi, afterCondition ) =>
	groups.map( ( g, i ) =>
		i === gi
			? {
					...g,
					conditions: insertAt(
						g.conditions,
						undefined === afterCondition
							? g.conditions.length
							: afterCondition + 1,
						defaultCondition()
					),
			  }
			: g
	);

export const removeCondition = ( groups, gi, ci ) => {
	const updated = groups.map( ( g, i ) =>
		i === gi
			? { ...g, conditions: g.conditions.filter( ( _, j ) => j !== ci ) }
			: g
	);
	const nonEmpty = updated.filter( ( g ) => g.conditions.length > 0 );
	return nonEmpty.length > 0 ? nonEmpty : [ defaultGroup() ];
};
