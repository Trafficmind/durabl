import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { DomainAssignmentStatus } from 'lib/domainAssignmentStatus';
import { canManageNetwork, isMultisite } from 'lib/networkScope';
import { usePerformanceDeliveryQuery } from './usePerformanceApi';
import { getResponseTimeVariant } from '../constants';
import { __ } from 'lib/i18n';
const REASONS = {
	expired: __( 'Delivery metrics have expired for this run' ),
	no_traffic: __(
		'No traffic was recorded for this URL during the measurement window'
	),
};
const UNAVAILABLE = __( 'Delivery metrics are unavailable for this run' );
const LOADING = __( 'Loading…' );
export const useDeliveryMetrics = ( id ) => {
	const status = useInstallationStatusQuery();
	const linked = Boolean( status.data?.domain_linked );
	// This blog's own verdict answers for the run where the screen lists only this
	// blog's runs: a single site, or an account without network reach. A network
	// administrator opens other blogs' runs from the main site, whose state says
	// nothing about their hosts, so the panel decides from the run's own host.
	// Mirrors `PerformanceController::verdict_is_local()`; asking the panel is
	// never wrong, trusting this blog's verdict where it does not apply is.
	const local = ! isMultisite() || ! canManageNetwork();
	// `assigned` already implies a linked domain: the status reads
	// `not_registered` whenever the domain gate is closed.
	const assigned =
		status.data?.domain_assignment_status ===
		DomainAssignmentStatus.ASSIGNED;
	const ask = local ? assigned : linked;
	const query = usePerformanceDeliveryQuery( id, ask );
	const visible = ask && query.data?.reason !== 'not_proxied';
	const reason = REASONS[ query.data?.reason ] ?? UNAVAILABLE;
	return {
		visible,
		loading: query.isLoading,
		error: query.isError,
		retry: query.refetch,
		data: query.data,
		available:
			! query.isLoading && ! query.isError && !! query.data?.available,
		// Each bar's colour: its median's rating.
		edgeTone: getResponseTimeVariant( query.data?.edge_ms?.p50 ),
		originTone: getResponseTimeVariant( query.data?.origin_ms?.p50 ),
		reason,
		// The text of the one empty-state box: the same box while loading and
		// once the answer says there is nothing to show (frontend CLAUDE.md,
		// "Loading vs. empty — one policy").
		message: query.isLoading ? LOADING : reason,
	};
};
