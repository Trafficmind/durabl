import { EXPRESSION_OPERATORS } from './constants';

const unescapeQuoted = ( str ) => {
	const trimmed = str.trim();
	const unquoted =
		trimmed.startsWith( '"' ) && trimmed.endsWith( '"' )
			? trimmed.slice( 1, -1 )
			: trimmed;
	return unquoted.replace( /\\(["\\])/g, '$1' );
};

export const escapeQuoted = ( str ) =>
	`"${ String( str ).replace( /\\/g, '\\\\' ).replace( /"/g, '\\"' ) }"`;

/**
 * The condition groups of an expression the builder writes — `(…) or (…)`, each
 * group's conditions joined by `and` — or null for any other shape. A `not`, or
 * groups joined by `and`, cannot be represented as groups; reading it as groups
 * anyway would rebuild it with the opposite meaning on the next save.
 *
 * @param {string} expression
 * @return {?Array} the groups, or null
 */
export const parseExpression = ( expression ) => {
	try {
		const groupMatches = expression.match( /\([^()]+\)/g );
		if ( ! groupMatches ) {
			throw new Error( 'No valid condition groups' );
		}

		const joints = expression.replace( /\([^()]+\)/g, '\u0000' ).trim();
		if ( ! /^\u0000(\s+or\s+\u0000)*$/i.test( joints ) ) {
			throw new Error( 'Groups not joined by "or"' );
		}

		const allOperators = Object.keys( EXPRESSION_OPERATORS )
			.map( ( opKey ) => EXPRESSION_OPERATORS[ opKey ] )
			.sort( ( a, b ) => b.length - a.length );

		return groupMatches.map( ( groupStr ) => {
			const clean = groupStr.slice( 1, -1 );
			const conditions = clean.split( /\s+and\s+/i ).map( ( condStr ) => {
				const operator = allOperators.find( ( op ) =>
					condStr.includes( ` ${ op } ` )
				);
				if ( ! operator ) {
					throw new Error( `Unknown operator in: ${ condStr }` );
				}

				const [ fieldPart, valuePart ] = condStr.split(
					` ${ operator } `
				);
				if ( ! fieldPart || valuePart === undefined ) {
					throw new Error( `Invalid format in: ${ condStr }` );
				}

				const isMulti =
					operator === EXPRESSION_OPERATORS.IS_IN ||
					operator === EXPRESSION_OPERATORS.IS_NOT_IN;

				return {
					field: fieldPart.trim(),
					operator,
					value: isMulti
						? valuePart
								.replace( /^\[|\]$/g, '' )
								.split( ',' )
								.map( unescapeQuoted )
						: unescapeQuoted( valuePart ),
				};
			} );
			return { conditions };
		} );
	} catch ( err ) {
		console.error( 'Failed to parse expression:', err.message, expression );
		return null;
	}
};
