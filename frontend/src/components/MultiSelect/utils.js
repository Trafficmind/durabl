// Condition/form state stores plain values (a scalar, or an array once a
// multi operator is picked); react-select works in `{ value, label }` option
// objects. Wrap/unwrap at the boundary so callers never juggle option shapes.
export const toMultiValue = ( value ) =>
	( Array.isArray( value ) ? value : value ? [ value ] : [] ).map(
		( v ) => ( { value: v, label: v } )
	);

export const fromMultiValue = ( selected ) =>
	( selected || [] ).map( ( opt ) => opt.value );
