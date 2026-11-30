import { useCallback, useRef, useSyncExternalStore } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { domainNotLinkedFrom, errorMessagesFrom } from 'lib/queryErrors';

/**
 * Every failed read currently on screen, as distinct sentences.
 *
 * Reads the shared `QueryCache` rather than asking each page to thread an
 * `error` up through its business hooks: the failure this reports is almost
 * never one card's (the panel is unreachable, the nonce expired, the
 * installation is disconnected), so collecting it per hook would mean the same
 * wiring in a hundred places and one forgotten hook per page added later.
 * Decisions live in the pure `lib/queryErrors.js`; this is only the
 * subscription.
 *
 * `getSnapshot` must return a stable reference while nothing changed —
 * `useSyncExternalStore` re-renders on identity, and the cache emits an event
 * per fetch of every query on the page, so a fresh array each call would spin.
 * The joined messages are the cache key.
 *
 * @return {string[]} distinct error messages; empty when nothing failed
 */
export const usePageErrors = () => {
	const queryClient = useQueryClient();
	const snapshot = useRef( { key: null, messages: [] } );

	const subscribe = useCallback(
		( onStoreChange ) =>
			queryClient.getQueryCache().subscribe( onStoreChange ),
		[ queryClient ]
	);

	const getSnapshot = useCallback( () => {
		const messages = errorMessagesFrom(
			queryClient.getQueryCache().getAll()
		);
		// \u0000 cannot occur in a REST message, so it can't merge two lines
		// into one key.
		const key = messages.join( '\u0000' );

		if ( key !== snapshot.current.key ) {
			snapshot.current = { key, messages };
		}

		return snapshot.current.messages;
	}, [ queryClient ] );

	return useSyncExternalStore( subscribe, getSnapshot, getSnapshot );
};

/**
 * Whether a read on screen was refused because no domain is linked — the other
 * half of the page banner, reported as a next step rather than a failure
 * (`lib/queryErrors.js` → `domainNotLinkedFrom()`). Same subscription as
 * {@link usePageErrors}; the snapshot is a boolean, so it is stable on its own.
 *
 * @return {boolean} true when the page should ask for a domain
 */
export const useDomainNotLinked = () => {
	const queryClient = useQueryClient();

	const subscribe = useCallback(
		( onStoreChange ) =>
			queryClient.getQueryCache().subscribe( onStoreChange ),
		[ queryClient ]
	);

	const getSnapshot = useCallback(
		() => domainNotLinkedFrom( queryClient.getQueryCache().getAll() ),
		[ queryClient ]
	);

	return useSyncExternalStore( subscribe, getSnapshot, getSnapshot );
};
