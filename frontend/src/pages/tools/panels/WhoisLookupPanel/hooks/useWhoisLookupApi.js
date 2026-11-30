import { useMutation } from '@tanstack/react-query';
import { lookupWhois } from '@api';

/**
 * Data hooks for the Whois Lookup panel. A lookup is asked for on demand, so it
 * is a mutation: nothing is fetched until the operator presses Look up.
 */
export const useWhoisLookupMutation = () =>
	useMutation( {
		mutationFn: ( query ) => lookupWhois( query ),
	} );
