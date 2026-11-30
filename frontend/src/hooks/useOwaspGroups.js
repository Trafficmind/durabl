import { useQuery } from '@tanstack/react-query';
import { getOwaspRuleGroups } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

export const useOwaspGroupsQuery = () =>
	useQuery( {
		queryKey: queryKeys.owaspGroups(),
		queryFn: async () => {
			// No `.catch()` here: swallowing the rejection resolved the query
			// *successfully* with an empty result, so react-query never recorded an
			// error — the page banner stayed silent and the table said "No data"
			// for a 500.
			const result = await getOwaspRuleGroups();
			// A malformed-but-200 response is as unusable as a failed request.
			if ( ! Array.isArray( result ) ) {
				throw {
					code: 'invalid_owasp_groups_response',
					message: __( 'Unexpected server response' ),
				};
			}
			// Normalize backend field: description → name
			return result.map( ( g ) => ( {
				...g,
				name: g.name ?? g.description,
			} ) );
		},
		staleTime: Infinity,
	} );
