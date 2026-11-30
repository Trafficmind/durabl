import { useQuery } from '@tanstack/react-query';
import { getInstallationStatus } from '@api';
import { queryKeys } from 'lib/queryKeys';

const BOOTSTRAP =
	( typeof window !== 'undefined' && window.durabl?.installationStatus ) ||
	null;

/**
 * Shared read of `GET /installation/status` — connection state (General
 * settings, via `useConnectionStatus`) plus the cached
 * `domain_assignment_status` (the Origin protection settings tab, via
 * `pages/settings/origin/hooks/useDomainAssignment.js`). A pure local read on
 * the backend (no synchronous health-check), so the 60s poll here is cheap.
 *
 * `options` is spread last for a passive reader: `components/StatusStrip`
 * passes `{ enabled: false }`, so it shows the bootstrap seed and whatever the
 * Settings screens fetch into the same key without ever sending a request of
 * its own.
 *
 * @param {Object} [options] Extra react-query options merged over the defaults.
 */
export const useInstallationStatusQuery = ( options = {} ) =>
	useQuery( {
		queryKey: queryKeys.installationStatus(),
		queryFn: getInstallationStatus,
		initialData: BOOTSTRAP,
		// The app's one-minute staleTime applies: the bootstrap seed and a
		// remount within the minute make no request, and the poll below keeps
		// the answer current while anything reads it.
		refetchInterval: 60000,
		...options,
	} );
