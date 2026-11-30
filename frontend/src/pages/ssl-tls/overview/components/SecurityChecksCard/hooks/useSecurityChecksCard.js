import { useSslLabsQuery } from '../../../../hooks/useSslLabsApi';
import {
	CHECK_GROUPS,
	countPassed,
	inapplicableChecks,
} from '../../../sslHealth';

export const CheckState = {
	PASS: 'pass',
	FAIL: 'fail',
	UNKNOWN: 'unknown',
	NOT_APPLICABLE: 'inapplicable',
};

const stateOf = ( value ) => {
	if ( true === value ) {
		return CheckState.PASS;
	}

	return false === value ? CheckState.FAIL : CheckState.UNKNOWN;
};

export const useSecurityChecksCard = () => {
	const { data, isLoading, isError } = useSslLabsQuery();
	const checks = data?.report?.checks ?? {};
	const inapplicable = inapplicableChecks( data?.report );
	const { passed, total } = countPassed(
		checks,
		Object.keys( inapplicable )
	);

	return {
		passed,
		total,
		// The count waits for the first answer; before a check it reads
		// "0 of N passed", with every check undetermined.
		showsCount: ! isLoading,
		// A failed read with no report to fall back on; one with a report keeps
		// showing it.
		unavailable: isError && ! data?.report,
		isLoading,
		// The first read in flight is not "nothing checked yet": the box waits,
		// as Current certificate's does, rather than drawing every check as "—".
		showsNoData: ! data?.report && ( isLoading || isError ),
		groups: CHECK_GROUPS.map( ( group ) => ( {
			key: group.key,
			title: group.title,
			items: group.items.map( ( item ) => ( {
				key: item.key,
				label: item.label,
				reason: inapplicable[ item.key ],
				state:
					item.key in inapplicable
						? CheckState.NOT_APPLICABLE
						: stateOf( checks[ item.key ] ),
			} ) ),
		} ) ),
	};
};
