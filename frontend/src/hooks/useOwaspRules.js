import { useQuery } from '@tanstack/react-query';
import { getOwaspRules } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

export const useOwaspRulesQuery = ( params = {} ) =>
	useQuery( {
		queryKey: queryKeys.owaspRules( params ),
		queryFn: async () => {
			// No `.catch()` here: swallowing the rejection resolved the query
			// *successfully* with an empty result, so react-query never recorded an
			// error — the page banner stayed silent and the table said "No data"
			// for a 500.
			const result = await getOwaspRules( params );
			// A malformed-but-200 response is as unusable as a failed request.
			if ( ! Array.isArray( result ) ) {
				throw {
					code: 'invalid_owasp_rules_response',
					message: __( 'Unexpected server response' ),
				};
			}
			// Normalize backend fields: id → rule_id, category → group_id
			return result.map( ( r ) => ( {
				...r,
				rule_id: r.rule_id ?? r.id,
				group_id: r.group_id ?? r.category,
			} ) );
		},
	} );
