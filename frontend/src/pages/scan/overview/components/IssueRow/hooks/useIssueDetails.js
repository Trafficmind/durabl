import { buildDetailFields, getIssueActions } from '../detailFields';

const withSeparator = ( actions ) =>
	actions.map( ( action, index ) => ( {
		...action,
		separated:
			'danger' === action.variant &&
			index > 0 &&
			'danger' !== actions[ index - 1 ].variant,
	} ) );

export const useIssueDetails = ( issue ) => {
	const fields = buildDetailFields( issue );
	const actions = withSeparator( getIssueActions( issue ) );

	const vulnerabilities = Array.isArray( issue.context?.vulnerabilities )
		? issue.context.vulnerabilities
		: [];
	const spamCheckIPs = Array.isArray( issue.context?.spam_check_ips )
		? issue.context.spam_check_ips
		: [];
	// The gateway returns one entry per provider sublist/tag, most of them
	// clean/informational (penalty 0). Show only the adverse matches that
	// actually drove the finding, mirroring the server-side adverse-hit filter.
	const blacklistListings = (
		Array.isArray( issue.context?.listings ) ? issue.context.listings : []
	).filter( ( listing ) => listing?.penalty > 0 );

	return {
		fields,
		actions,
		hasCard: fields.length > 0 || actions.length > 0,
		vulnerabilities,
		spamCheckIPs,
		blacklistListings,
	};
};
