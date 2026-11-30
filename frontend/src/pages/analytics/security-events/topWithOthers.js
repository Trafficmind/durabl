/**
 * "Top N + Others" for the Security tab's lists: the items listed by name and
 * the rest an "Others" row sums. Shared by Threat Sources by Country and the
 * browser table so both rank and sum the same way.
 */

/**
 * Sum of one numeric field over a list; a missing or non-numeric value is 0.
 *
 * @param {Object[]} items List.
 * @param {string}   key   Field to sum.
 * @return {number} Sum.
 */
export const sumOf = ( items, key ) =>
	items.reduce( ( acc, item ) => acc + ( Number( item[ key ] ) || 0 ), 0 );

/**
 * The `count` items with the largest `value`, and everything else: the ones
 * past them plus those `isOther` sends straight to "Others".
 *
 * @param {Object[]} items     Items with a numeric `value`.
 * @param {number}   count     How many to list by name.
 * @param {Function} [isOther] `( item ) => boolean`: never listed by name.
 * @return {{top: Object[], rest: Object[]}} Listed items, largest first, and the rest.
 */
export const splitTop = ( items, count, isOther = () => false ) => {
	const named = items
		.filter( ( item ) => ! isOther( item ) )
		.sort( ( a, b ) => ( b.value ?? 0 ) - ( a.value ?? 0 ) );
	return {
		top: named.slice( 0, count ),
		rest: [ ...named.slice( count ), ...items.filter( isOther ) ],
	};
};
