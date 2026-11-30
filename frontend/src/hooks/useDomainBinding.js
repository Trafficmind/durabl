import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { domainBindingFrom } from 'lib/domainBinding';

/**
 * The zone's lifecycle — never bound / unlinked / active / lapsed — off the shared
 * `GET /installation/status` read (bootstrapped from
 * `window.durabl.installationStatus`, so the first paint already knows it).
 * A thin projection like `useDomainAssignment`; the decision itself is the pure
 * `domainBindingFrom()` (`lib/domainBinding`).
 *
 * @return {{binding: string, zoneBound: boolean, lapsed: boolean, unlinked: ?{host: string, at: number, source: string}, isLoading: boolean}} binding state.
 */
export const useDomainBinding = () => {
	const query = useInstallationStatusQuery();

	return {
		...domainBindingFrom( query.data ),
		isLoading: query.isLoading,
	};
};
