import { DomainBinding } from 'lib/domainBinding';
import { usePageGate } from 'hooks/useFeatureGate';
import { useDomainBinding } from 'hooks/useDomainBinding';

import { useCacheHeadersQuery } from '../../../../headers/hooks/useCacheHeadersApi';

/**
 * Whether Page caching's edge notices are mounted: page caching is on and the
 * edge serves it (the `caching` add-on and an active zone), the condition the
 * Page caching card's own options work under. Off that, the zone's rule list is
 * not read at all.
 *
 * @return {boolean} Mount the notices.
 */
export const usePageCachingNotices = () => {
	const { data } = useCacheHeadersQuery();
	const { enabled: entitled } = usePageGate( 'caching' );
	const { binding } = useDomainBinding();

	return (
		entitled && DomainBinding.ACTIVE === binding && true === data?.enabled
	);
};
