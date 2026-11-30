/**
 * Optimistic cache write for the cache-rule toggle.
 *
 * The switch used to paint itself from a component-local `toggledStates` map
 * that nothing ever cleared — not the mutation's success, not the refetch that
 * followed it. A rule flipped anywhere else (another tab, another admin, the
 * panel) therefore kept rendering this session's last choice for as long as the
 * list stayed mounted, and the next click computed its new value from that
 * stale one, so a visible "disable" could send `enabled: true`. The optimistic
 * value belongs in the query cache instead: a refetch *replaces* it with the
 * server's answer rather than being overridden by it.
 *
 * Kept alias-free (the list key is passed in) so it stays unit-testable — jest
 * does not resolve the webpack `lib/*` aliases.
 */

/**
 * Flip one rule's `enabled` inside a `getCacheRulesList` envelope
 * (`{ data, totalCount }`), leaving every other field untouched.
 *
 * Anything that is not such an envelope — an undefined cache entry, a query
 * that only ever served `placeholderData` — is returned as-is, which react-query
 * reads as "no update".
 *
 * @param {Object|undefined} payload Cached list response.
 * @param {string|number}    ruleId  Rule to flip.
 * @param {boolean}          enabled New value.
 * @return {Object|undefined} Updated payload.
 */
export const withRuleEnabled = ( payload, ruleId, enabled ) => {
	if ( ! payload || ! Array.isArray( payload.data ) ) {
		return payload;
	}

	// Rule ids are hex strings on the wire; compare as strings so a numeric
	// caller can never miss its own row.
	const target = String( ruleId );

	return {
		...payload,
		data: payload.data.map( ( rule ) =>
			String( rule.id ) === target ? { ...rule, enabled } : rule
		),
	};
};

/**
 * `onMutate`/`onError`/`onSettled` for the toggle mutation: write the new value
 * into every cached page of the list, roll the exact snapshots back on failure,
 * and reconcile with the server either way.
 *
 * @param {Object} queryClient TanStack query client.
 * @param {Array}  listKey     Query key covering every cache-rules list query.
 * @return {Object} Mutation options.
 */
export const toggleCacheRuleCacheOptions = ( queryClient, listKey ) => ( {
	onMutate: async ( { ruleId, enabled } ) => {
		// An in-flight refetch would land after the optimistic write and undo it.
		await queryClient.cancelQueries( { queryKey: listKey } );

		const snapshot = queryClient.getQueriesData( { queryKey: listKey } );

		queryClient.setQueriesData( { queryKey: listKey }, ( prev ) =>
			withRuleEnabled( prev, ruleId, enabled )
		);

		return { snapshot };
	},
	onError: ( _error, _variables, context ) => {
		( context?.snapshot ?? [] ).forEach( ( [ key, data ] ) => {
			queryClient.setQueryData( key, data );
		} );
	},
	onSettled: () => queryClient.invalidateQueries( { queryKey: listKey } ),
} );
