import { EXPRESSION_OPERATORS } from '../../../../constants';
import { escapeQuoted } from '../../../../utils';

export const emptyCondition = () => ( { field: '', operator: '', value: '' } );

export const emptyGroup = () => ( { conditions: [ emptyCondition() ] } );

export const isMultiOperator = ( op ) =>
	op === EXPRESSION_OPERATORS.IS_IN || op === EXPRESSION_OPERATORS.IS_NOT_IN;

export const buildExpression = ( groups ) =>
	groups
		.map( ( group ) => {
			const conds = group.conditions
				.filter( ( c ) => c.field && c.operator )
				.map( ( c ) => {
					const val = isMultiOperator( c.operator )
						? `[${ ( Array.isArray( c.value )
								? c.value
								: [ c.value ]
						  )
								.map( ( v ) => escapeQuoted( v ) )
								.join( ',' ) }]`
						: escapeQuoted( c.value || '' );
					return `${ c.field } ${ c.operator } ${ val }`;
				} );
			return conds.length ? `(${ conds.join( ' and ' ) })` : null;
		} )
		.filter( Boolean )
		.join( ' or ' );

export const insertCondition = ( groups, groupIdx, afterIdx ) =>
	groups.map( ( group, gi ) => {
		if ( gi !== groupIdx ) {
			return group;
		}
		const conditions = [ ...group.conditions ];
		conditions.splice( afterIdx + 1, 0, emptyCondition() );
		return { ...group, conditions };
	} );

export const insertGroup = ( groups, afterGroupIdx = groups.length - 1 ) => {
	const next = [ ...groups ];
	next.splice( afterGroupIdx + 1, 0, emptyGroup() );
	return next;
};

export const removeCondition = ( groups, groupIdx, condIdx ) => {
	const next = groups
		.map( ( group, gi ) =>
			gi !== groupIdx
				? group
				: {
						...group,
						conditions: group.conditions.filter(
							( _, ci ) => ci !== condIdx
						),
				  }
		)
		.filter( ( group ) => group.conditions.length > 0 );
	return next.length ? next : [ emptyGroup() ];
};

export const expressionLines = ( expression ) =>
	expression ? expression.split( '\n' ) : [];
