import { useCrawlReportQuery } from 'hooks/useCrawlReportSource';
import { getRobotsAvailability } from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * Paginated robots.txt availability rows (hostname, request counts, status,
 * content-signal declaration) for the Robots.txt tab's Availability table.
 *
 * @param {Object} params { period, _start, _end, crawler_name?, company?, category? }
 */
export const useRobotsAvailabilityQuery = ( params ) => {
	return useCrawlReportQuery(
		queryKeys.robotsAvailability,
		getRobotsAvailability,
		params
	);
};
