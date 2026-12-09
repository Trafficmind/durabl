import {
	EXPRESSION_OPERATORS,
	FIELD_BOUND_OPERATORS,
	MULTI_VALUE_OPERATORS,
} from '../constants';

const KNOWN_OPERATORS = new Set( Object.values( EXPRESSION_OPERATORS ) );
const SET_OPERATORS = new Set( MULTI_VALUE_OPERATORS );

// A full quoted string, escapes and all (`\"`, `\\`, …) — the escape allows
// the match to run past an escaped quote instead of ending there, so a set
// literal like {"a \"b\" c", "d"} still resolves to exactly two items.
const QUOTED_STRING = /"(?:[^"\\]|\\.)*"/g;

/**
 * Reverse of the `\`-escaping buildExpression applies to a value — mirrors
 * ExpressionCompiler::tokenize()'s escape table on the PHP side.
 * @param s
 */
const unescapeValue = ( s ) => {
	let out = '';
	for ( let i = 0; i < s.length; i++ ) {
		if ( s[ i ] === '\\' && i + 1 < s.length ) {
			const next = s[ i + 1 ];
			out += { n: '\n', t: '\t', r: '\r' }[ next ] ?? next;
			i += 1;
		} else {
			out += s[ i ];
		}
	}
	return out;
};

/**
 * Reverse of unescapeValue — backslashes first, so escaping the quotes added
 * in the second pass doesn't get re-escaped by the first.
 * @param s
 */
const escapeValue = ( s ) => s.replace( /\\/g, '\\\\' ).replace( /"/g, '\\"' );

/**
 * Strip quotes from a raw value token extracted from an expression. Handles
 * quoted strings ("value"), returned as a string, and set literals
 * ({"v1" "v2"} or {"v1", "v2"} — both forms parse the same way since this
 * just extracts every quoted substring regardless of what separates them),
 * returned as an array so callers keep the same shape MultiSelect works with.
 * @param raw
 */
const unquoteValue = ( raw ) => {
	const trimmed = raw.trim();
	if ( trimmed.startsWith( '{' ) && trimmed.endsWith( '}' ) ) {
		const matches = trimmed.slice( 1, -1 ).match( QUOTED_STRING );
		if ( ! matches ) {
			return [];
		}
		return matches.map( ( m ) => unescapeValue( m.slice( 1, -1 ) ) );
	}
	if (
		trimmed.startsWith( '"' ) &&
		trimmed.endsWith( '"' ) &&
		trimmed.length >= 2
	) {
		return unescapeValue( trimmed.slice( 1, -1 ) );
	}
	return trimmed;
};

/**
 * Split a raw expression on a word connector (` and ` / ` or `) at the top
 * level only — never inside a quoted string or a parenthesised/bracketed group.
 * @param str
 * @param word
 */
const splitByConnector = ( str, word ) => {
	const target = ` ${ word } `;
	const parts = [];
	let depth = 0;
	let inQuote = false;
	let buf = '';
	let i = 0;
	while ( i < str.length ) {
		const ch = str[ i ];
		if ( inQuote ) {
			buf += ch;
			if ( ch === '\\' && i + 1 < str.length ) {
				buf += str[ i + 1 ];
				i += 2;
				continue;
			}
			if ( ch === '"' ) {
				inQuote = false;
			}
			i += 1;
			continue;
		}
		if ( ch === '"' ) {
			inQuote = true;
			buf += ch;
			i += 1;
			continue;
		}
		if ( ch === '(' || ch === '{' || ch === '[' ) {
			depth += 1;
			buf += ch;
			i += 1;
			continue;
		}
		if ( ch === ')' || ch === '}' || ch === ']' ) {
			depth -= 1;
			buf += ch;
			i += 1;
			continue;
		}
		if (
			depth === 0 &&
			str.substr( i, target.length ).toLowerCase() === target
		) {
			parts.push( buf );
			buf = '';
			i += target.length;
			continue;
		}
		buf += ch;
		i += 1;
	}
	parts.push( buf );
	return parts;
};

/**
 * Strip a single layer of surrounding parentheses, but only when the leading
 * `(` matches the trailing `)` (i.e. the whole string is one balanced group).
 * @param str
 */
const stripOuterParens = ( str ) => {
	const s = str.trim();
	if ( s[ 0 ] !== '(' || s[ s.length - 1 ] !== ')' ) {
		return s;
	}
	let depth = 0;
	let inQuote = false;
	for ( let i = 0; i < s.length; i++ ) {
		const ch = s[ i ];
		if ( inQuote ) {
			if ( ch === '\\' ) {
				i += 1;
			} else if ( ch === '"' ) {
				inQuote = false;
			}
			continue;
		}
		if ( ch === '"' ) {
			inQuote = true;
		} else if ( ch === '(' ) {
			depth += 1;
		} else if ( ch === ')' ) {
			depth -= 1;
			if ( depth === 0 && i !== s.length - 1 ) {
				return s;
			}
		}
	}
	return s.slice( 1, -1 ).trim();
};

// A field is always a bare dotted identifier at the very start of a
// condition (`http.request.uri`, never quoted) — matching it up front means
// the operator search below never has to look inside the value.
const FIELD_PATTERN = /^[A-Za-z_][A-Za-z0-9_.]*/;

/**
 * Parse a single `field OP value` comparison. Returns null when no known
 * operator is present so the caller can treat the expression as unmappable.
 *
 * The operator is looked up only in the span between the field and the
 * value's opening quote/brace — every value is quoted (see the grammar in
 * ExpressionCompiler.php), so that span always contains exactly the operator
 * and nothing else. Searching the whole condition string for an operator
 * keyword (the previous approach) meant a value containing another
 * operator's word — e.g. `user_agent in {"Mozilla starts_with Chrome"}` —
 * could match `starts_with` instead of the real `in`.
 * @param part
 */
const parseCondition = ( part ) => {
	const trimmed = part.trim();
	const fieldMatch = trimmed.match( FIELD_PATTERN );
	if ( ! fieldMatch ) {
		return null;
	}
	const field = fieldMatch[ 0 ];
	const rest = trimmed.slice( field.length );
	const valueStart = rest.search( /["{]/ );
	if ( valueStart === -1 ) {
		return null;
	}
	const operator = rest.slice( 0, valueStart ).trim();
	const rawValue = rest.slice( valueStart ).trim();
	if ( ! KNOWN_OPERATORS.has( operator ) || ! rawValue ) {
		return null;
	}
	const boundFields = FIELD_BOUND_OPERATORS[ operator ];
	if ( boundFields && ! boundFields.includes( field ) ) {
		return null;
	}
	return {
		field,
		operator,
		value: unquoteValue( rawValue ),
	};
};

/**
 * Parse an expression into the builder's group model: groups are OR-separated
 * at the top level, conditions within a group are AND-separated — matching the
 * ConditionBuilder's AND/OR labels and the platform grammar.
 *
 * Returns `[]` when the expression cannot be faithfully mapped (nested/mixed
 * boolean shapes, unknown operators); callers fall back to the raw editor so
 * the rule is never silently dropped.
 * @param expression
 */
export const parseExpression = ( expression ) => {
	if ( ! expression || ! expression.trim() ) {
		return [];
	}

	const orParts = splitByConnector( expression.trim(), 'or' );
	const groups = [];
	for ( const part of orParts ) {
		const inner = stripOuterParens( part );
		const andParts = splitByConnector( inner, 'and' );
		const conditions = [];
		for ( const cp of andParts ) {
			const cond = parseCondition( cp );
			if ( ! cond ) {
				return [];
			}
			conditions.push( cond );
		}
		if ( conditions.length ) {
			groups.push( { conditions } );
		}
	}
	return groups;
};

// Operators and boolean connectors — identifiers that are never fields.
const RESERVED_EXPRESSION_WORDS = new Set( [
	...Object.values( EXPRESSION_OPERATORS ).flatMap( ( op ) =>
		op.split( ' ' )
	),
	'and',
	'or',
	'not',
] );

/**
 * Extract the field identifiers referenced by an expression. Quoted string
 * values are stripped first so their contents are never mistaken for fields;
 * remaining dotted identifiers that aren't operators/connectors are fields.
 * @param expression
 */
export const extractExpressionFields = ( expression ) => {
	if ( ! expression ) {
		return [];
	}
	const withoutStrings = expression.replace( /"(?:[^"\\]|\\.)*"/g, ' ' );
	const idents = withoutStrings.match( /[A-Za-z_][A-Za-z0-9_.]*/g ) || [];
	return idents.filter(
		( token ) => ! RESERVED_EXPRESSION_WORDS.has( token )
	);
};

/**
 * True when the expression references a field the builder doesn't model — e.g.
 * a rule authored in the platform with richer fields (hostname, full URI,
 * AS number). Such rules are shown read-only in the plugin.
 * @param expression
 * @param knownFields
 */
export const expressionHasUnknownFields = ( expression, knownFields ) => {
	const known = new Set( knownFields );
	return extractExpressionFields( expression ).some(
		( field ) => ! known.has( field )
	);
};

export const buildExpression = ( groups ) => {
	if ( ! groups || ! groups.length ) {
		return '';
	}
	return groups
		.map( ( group ) => {
			const inner = group.conditions
				.map( ( c ) => {
					if ( ! c.field || ! c.operator ) {
						return '';
					}
					let val;
					if ( SET_OPERATORS.has( c.operator ) ) {
						const items = Array.isArray( c.value )
							? c.value.map( ( v ) => v.trim() ).filter( Boolean )
							: ( c.value || '' )
									.split( ',' )
									.map( ( v ) => v.trim() )
									.filter( Boolean );
						if ( ! items.length ) {
							return '';
						}
						val =
							'{' +
							items
								.map( ( v ) => `"${ escapeValue( v ) }"` )
								.join( ', ' ) +
							'}';
					} else {
						if ( ! c.value ) {
							return '';
						}
						val = `"${ escapeValue( c.value ) }"`;
					}
					return `${ c.field } ${ c.operator } ${ val }`;
				} )
				.filter( Boolean )
				.join( ' and ' );
			return inner ? `(${ inner })` : '';
		} )
		.filter( Boolean )
		.join( ' or ' );
};

/**
 * Re-exported so this page's call sites keep one import: the message a failed
 * mutation may show, which `lib/apiError` decides — it used to be a second, unsafe
 * copy here (it showed any `error.message`, vetted or not).
 */
export { errorMessage } from 'lib/apiError';

export const formatActivityCount = ( count ) => {
	if ( count >= 1000 ) {
		return `${ ( count / 1000 ).toFixed( 1 ) }k`;
	}
	return String( count );
};

export const convertToDuration = ( ms ) => {
	if ( ! ms ) {
		return '';
	}
	const seconds = Math.floor( ms / 1000 );
	if ( seconds < 60 ) {
		return `${ seconds }s`;
	}
	const minutes = Math.floor( seconds / 60 );
	if ( minutes < 60 ) {
		return `${ minutes }m`;
	}
	const hours = Math.floor( minutes / 60 );
	if ( hours < 24 ) {
		return `${ hours }h`;
	}
	const days = Math.floor( hours / 24 );
	return `${ days }d`;
};

export const formatDuration = ( durationStr ) => {
	if ( ! durationStr ) {
		return 0;
	}
	const match = String( durationStr ).match( /^(\d+)(s|m|h|d)$/ );
	if ( ! match ) {
		return parseInt( durationStr, 10 ) * 1000;
	}
	const value = parseInt( match[ 1 ], 10 );
	const unit = match[ 2 ];
	const multipliers = { s: 1000, m: 60000, h: 3600000, d: 86400000 };
	return value * ( multipliers[ unit ] || 1000 );
};
