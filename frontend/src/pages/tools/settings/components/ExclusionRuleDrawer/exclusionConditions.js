import { __, sprintf } from 'lib/i18n';

/**
 * What an exclusion rule can match on, and how (Tools design, Create
 * Exclusion Rule), and how the conditions read as the expression the backend
 * stores (`toExpression`) and back (`parseExpression`).
 */
export const ATTRIBUTES = {
	user_agent: __( 'User agent' ),
	ip: __( 'IP address' ),
	path: __( 'Path' ),
	username: __( 'Username' ),
	role: __( 'Role' ),
	source: __( 'Source' ),
};

export const OPERATORS = {
	equals: __( 'equals' ),
	contains: __( 'contains' ),
	starts_with: __( 'starts with' ),
	one_of: __( 'is one of' ),
	in: __( 'is in' ),
	is: __( 'is' ),
};

// The operators each attribute offers, the first being the default.
export const ATTRIBUTE_OPERATORS = {
	user_agent: [ 'contains', 'equals', 'starts_with' ],
	ip: [ 'in', 'equals' ],
	path: [ 'equals', 'starts_with', 'contains' ],
	username: [ 'one_of', 'equals' ],
	role: [ 'one_of' ],
	source: [ 'is' ],
};

// Attributes that pick from a fixed list instead of taking typed text.
export const VALUE_OPTIONS = {
	source: [
		{ value: 'internal', label: __( 'internal (loopback)' ) },
		{ value: 'external', label: __( 'external' ) },
	],
};

// The backend's field for each attribute, and its flag for Source.
const FIELDS = {
	user_agent: 'http.user_agent',
	ip: 'ip.src',
	path: 'http.request.uri.path',
	username: 'wp.user.name',
	role: 'wp.user.role',
};
const LOOPBACK = 'http.request.loopback';

// The backend's operator for each of ours.
const BACKEND_OPERATORS = {
	equals: 'eq',
	contains: 'contains',
	starts_with: 'starts_with',
	one_of: 'in',
	in: 'in',
};

const splitList = ( value ) =>
	String( value )
		.split( ',' )
		.map( ( item ) => item.trim() )
		.filter( Boolean );

export const emptyCondition = () => ( {
	attribute: '',
	operator: '',
	value: '',
} );

/**
 * Whether a condition says something: an attribute, one of its operators and
 * a value.
 *
 * @param {Object} condition `{ attribute, operator, value }`
 * @return {boolean} the condition is complete
 */
export const isComplete = ( condition ) => {
	const { attribute, operator, value } = condition;
	if ( ! ATTRIBUTE_OPERATORS[ attribute ]?.includes( operator ) ) {
		return false;
	}
	if ( VALUE_OPTIONS[ attribute ] ) {
		return VALUE_OPTIONS[ attribute ].some( ( o ) => o.value === value );
	}
	return 'in' === BACKEND_OPERATORS[ operator ]
		? splitList( value ).length > 0
		: '' !== String( value ).trim();
};

/* translators: 1: one or more conditions already joined, 2: the next condition. */
const AND = __( '%1$s and %2$s' );
/* translators: 1: one or more condition groups already joined, 2: the next group. */
const OR = __( '%1$s or %2$s' );

/**
 * Joins the parts left to right through a two-place pattern. Each
 * conjunction is translated inside one pattern with what it joins (`AND`,
 * `OR`), so a translator can reorder or inflect around it.
 *
 * @param {string[]} parts   the parts, possibly none
 * @param {string}   pattern a translated `%1$s … %2$s` pattern
 * @return {string} the joined text, or an empty string for no parts
 */
const joinWith = ( parts, pattern ) =>
	parts.length
		? parts.reduce( ( joined, part ) => sprintf( pattern, joined, part ) )
		: '';

/**
 * The rule as a sentence, the way the rules list describes one: conditions
 * joined by "and" inside a group, groups by "or". Incomplete conditions are
 * left out; an empty string means there is nothing to show yet.
 *
 * @param {Array<{conditions: Object[]}>} groups the rule's condition groups
 * @return {string} the expression
 */
export const describeGroups = ( groups ) =>
	joinWith(
		groups
			.map( ( group ) =>
				joinWith(
					group.conditions
						.filter( isComplete )
						.map( ( { attribute, operator, value } ) =>
							sprintf(
								/* translators: 1: a request attribute, 2: how it is matched, 3: the value. */
								__( '%1$s %2$s %3$s' ),
								ATTRIBUTES[ attribute ],
								OPERATORS[ operator ],
								VALUE_OPTIONS[ attribute ]?.find(
									( o ) => o.value === value
								)?.label ?? String( value ).trim()
							)
						),
					AND
				)
			)
			.filter( Boolean ),
		OR
	);

// The escapes the backend reads inside a string (ExpressionCompiler); any
// other escaped character stands for itself.
const UNESCAPE = { n: '\n', t: '\t', r: '\r' };
const ESCAPE = { '\n': '\\n', '\t': '\\t', '\r': '\\r' };

const quote = ( text ) =>
	`"${ text.replace(
		/[\\"\n\t\r]/g,
		( char ) => ESCAPE[ char ] ?? `\\${ char }`
	) }"`;

const unquote = ( body ) =>
	body.replace( /\\(.)/gs, ( _, char ) => UNESCAPE[ char ] ?? char );

const conditionExpression = ( { attribute, operator, value } ) => {
	if ( 'source' === attribute ) {
		return 'external' === value ? `not ${ LOOPBACK }` : LOOPBACK;
	}
	const field = FIELDS[ attribute ];
	const backendOperator = BACKEND_OPERATORS[ operator ];
	if ( 'in' === backendOperator ) {
		return `${ field } in { ${ splitList( value )
			.map( quote )
			.join( ' ' ) } }`;
	}
	return `${ field } ${ backendOperator } ${ quote(
		String( value ).trim()
	) }`;
};

export const toExpressionLines = ( groups ) =>
	groups
		.map( ( group ) =>
			group.conditions.filter( isComplete ).map( conditionExpression )
		)
		.filter( ( parts ) => parts.length )
		.flatMap( ( parts, gi ) =>
			parts.map( ( part, ci ) => {
				if ( ci > 0 ) {
					return `and ${ part }`;
				}
				return gi > 0 ? `or ${ part }` : part;
			} )
		);

/**
 * The expression the backend stores: conditions joined by `and` inside a
 * group, groups by `or`. `and` binds tighter than `or`, so no brackets.
 * Incomplete conditions are left out.
 *
 * @param {Array<{conditions: Object[]}>} groups the rule's condition groups
 * @return {string} the expression, empty when there is nothing to show yet
 */
export const toExpression = ( groups ) =>
	toExpressionLines( groups ).join( ' ' );

// A quoted string, a brace, or a word; whitespace and commas between them.
const TOKEN = /[\s,]*(?:"((?:[^"\\]|\\.)*)"|([{}])|([A-Za-z_][\w.]*))/y;

const tokenize = ( text ) => {
	const source = text.trim();
	const tokens = [];
	let pos = 0;
	while ( pos < source.length ) {
		TOKEN.lastIndex = pos;
		const found = TOKEN.exec( source );
		if ( ! found ) {
			return null;
		}
		tokens.push(
			undefined !== found[ 1 ]
				? { string: unquote( found[ 1 ] ) }
				: { word: found[ 2 ] ?? found[ 3 ] }
		);
		pos = TOKEN.lastIndex;
	}
	return tokens;
};

/**
 * Reads an expression back into condition groups. Only what the builder
 * writes is understood; anything else (brackets, `not in`, fields the builder
 * does not offer) gives null, and the caller shows the text as it is.
 *
 * @param {string} text the stored expression
 * @return {Array<{conditions: Object[]}>|null} the groups, or null
 */
export const parseExpression = ( text ) => {
	const tokens = tokenize( String( text ) );
	if ( ! tokens || ! tokens.length ) {
		return null;
	}

	let i = 0;
	const accept = ( word ) => {
		if ( tokens[ i ]?.word === word ) {
			i++;
			return true;
		}
		return false;
	};

	const parseCondition = () => {
		const negated = accept( 'not' );
		const field = tokens[ i++ ]?.word;
		if ( LOOPBACK === field ) {
			return {
				attribute: 'source',
				operator: 'is',
				value: negated ? 'external' : 'internal',
			};
		}
		const attribute = Object.keys( FIELDS ).find(
			( key ) => FIELDS[ key ] === field
		);
		const backendOperator = tokens[ i++ ]?.word;
		const operator = ATTRIBUTE_OPERATORS[ attribute ]?.find(
			( op ) => BACKEND_OPERATORS[ op ] === backendOperator
		);
		if ( negated || ! operator ) {
			return null;
		}

		if ( 'in' !== backendOperator ) {
			const value = tokens[ i++ ]?.string;
			return undefined === value ? null : { attribute, operator, value };
		}
		if ( ! accept( '{' ) ) {
			return null;
		}
		const items = [];
		while ( undefined !== tokens[ i ]?.string ) {
			items.push( tokens[ i++ ].string );
		}
		return accept( '}' )
			? { attribute, operator, value: items.join( ', ' ) }
			: null;
	};

	const groups = [];
	do {
		const conditions = [];
		do {
			const condition = parseCondition();
			if ( ! condition ) {
				return null;
			}
			conditions.push( condition );
		} while ( accept( 'and' ) );
		groups.push( { conditions } );
	} while ( accept( 'or' ) );

	return i === tokens.length ? groups : null;
};

/**
 * A stored expression as the rules list shows it: the sentence of its
 * conditions, or the expression itself when the builder cannot read it.
 *
 * @param {string} expression the stored expression
 * @return {string} the text for the list
 */
export const describeExpression = ( expression ) => {
	const groups = parseExpression( expression );
	return ( groups && describeGroups( groups ) ) || expression;
};
