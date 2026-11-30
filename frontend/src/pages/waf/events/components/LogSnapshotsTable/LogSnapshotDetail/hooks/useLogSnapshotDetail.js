import { useMemo } from '@wordpress/element';
import { parseOwaspGroups, totalOwaspScore } from 'components/OwaspMatches';

/**
 * Business hook for the expanded Log Snapshots row detail: the matched OWASP
 * rule groups and their total anomaly score, from the raw log.
 * @param {Object} log the raw request-log row.
 */
export const useLogSnapshotDetail = ( log ) =>
	useMemo( () => {
		const groups = parseOwaspGroups( log?.coraza_details );
		return { groups, totalAnomaly: totalOwaspScore( groups ) };
	}, [ log?.coraza_details ] );
