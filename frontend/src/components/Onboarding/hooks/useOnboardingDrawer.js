import { useEffect, useMemo, useRef } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { queryKeys } from 'lib/queryKeys';
import { useIsPremium } from 'hooks/useLicense';
import { useOnboardingQuery } from 'hooks/useOnboardingApi';
import { useScanStatusQuery } from 'hooks/useScanStatusApi';
import { buildOnboardingSteps, onboardingProgress } from '../onboardingSteps';

const adminUrls = window.durabl?.adminUrls ?? {};

/**
 * The setup drawer the banner's "Review setup" opens. Reads the same cached
 * status as the banner, so opening it costs no request.
 *
 * The first list is the required steps; the progress counts every step, the
 * connect step included, the same figure the banner shows. The recommendations
 * are the optional connect step until it is done, and a plan while the
 * installation has none. Also re-reads the onboarding status when the cached
 * scan status settles, since a scan started elsewhere finishes the first-scan step.
 */
export const useOnboardingDrawer = () => {
	const queryClient = useQueryClient();
	const query = useOnboardingQuery();
	const isPremium = useIsPremium();

	// Same cached status query the scan card polls, so watching it costs no
	// request — only a settled transition re-reads.
	const { data: scanStatus } = useScanStatusQuery();
	const lastScanState = useRef( scanStatus?.status );
	useEffect( () => {
		const next = scanStatus?.status;
		if ( lastScanState.current && next !== lastScanState.current ) {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.onboarding(),
			} );
		}
		lastScanState.current = next;
	}, [ scanStatus?.status, queryClient ] );

	const steps = useMemo(
		() => buildOnboardingSteps( query.data?.steps, adminUrls ),
		[ query.data ]
	);

	const rows = useMemo(
		() => steps.filter( ( step ) => ! step.optional ),
		[ steps ]
	);

	const connect = steps.find( ( step ) => step.optional && ! step.done );

	return {
		isLoading: query.isLoading,
		isError: query.isError,
		progress: onboardingProgress( steps ),
		rows,
		connect: connect ?? null,
		planHref: isPremium
			? null
			: adminUrls.plans ?? 'admin.php?page=durabl-plans',
	};
};
