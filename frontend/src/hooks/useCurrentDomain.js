import { useQuery } from '@tanstack/react-query';
import { getDomainSettings } from '@api';
import { queryKeys } from 'lib/queryKeys';

const getDefaultDomainValue = () =>
	window.durabl?.siteHost || window.durabl?.siteDomain || '';

/**
 * Shared read-only access to the site's domain settings. Most pages only need
 * the current domain (and a few need the nameservers), so they use this thin
 * hook rather than the full editable form hook on the Domain Settings page.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.enabled] gate the fetch (default true). Callers on a
 *                                    subscription-locked page pass `false` so the
 *                                    domain-settings request isn't fired behind a
 *                                    gate it can't use.
 */
export const useCurrentDomain = ( { enabled = true } = {} ) => {
	const query = useQuery( {
		queryKey: queryKeys.domainSettings(),
		queryFn: getDomainSettings,
		enabled,
	} );

	const data = query.data;

	return {
		data,
		domain: data?.domain || getDefaultDomainValue(),
		// `site_host` — the host this installation connected under, which is not the
		// zone: the panel binds the registrable domain, so a `blog.example.com`
		// connect lives in a zone named `example.com` and `domain` above answers
		// that. Named `connectedHost` here to keep it apart from
		// `window.durabl.siteHost`, the WordPress host used as the pre-connect
		// default. Empty when nothing is connected, or on an installation connected
		// by a build that did not keep it.
		connectedHost: data?.site_host || '',
		nameservers: Array.isArray( data?.nameservers ) ? data.nameservers : [],
		syncNs: !! data?.sync_ns,
		registered: !! data?.registered,
		isLoading: query.isLoading,
		isError: query.isError,
		error: query.error,
		// When this answer was stored — what the verdict's server-measured age
		// (`assignment_check_age`) is counted from on the client.
		dataUpdatedAt: query.dataUpdatedAt,
	};
};
