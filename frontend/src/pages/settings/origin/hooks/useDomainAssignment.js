import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { DomainAssignmentStatus } from 'lib/domainAssignmentStatus';

/**
 * Read of the cached "is this domain correctly assigned?" status
 * (`domain_assignment_status` on `GET /installation/status`) — one of
 * `DomainAssignmentStatus`. The Origin protection tab reads its proxy state off
 * it, through `domainSetupFlags()`.
 *
 * Pure local read on the backend; nothing requests an upstream recompute
 * from here — the cached status is refreshed by the hourly heartbeat, by
 * DNS-record mutations that can change `proxy_status`, by a domain link, and
 * by the Domain card's "Recheck nameservers" on Settings → General.
 */
export const useDomainAssignment = () => {
	const query = useInstallationStatusQuery();

	return {
		status:
			query.data?.domain_assignment_status ??
			DomainAssignmentStatus.CHECKING,
		isLoading: query.isLoading,
		isError: query.isError,
	};
};
