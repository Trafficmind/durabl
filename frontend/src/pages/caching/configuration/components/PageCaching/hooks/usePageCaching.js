import { loadPlaceholder } from 'lib/loadPlaceholder';
import { DomainBinding } from 'lib/domainBinding';
import { usePageGate } from 'hooks/useFeatureGate';
import { useDomainBinding } from 'hooks/useDomainBinding';

import { PAGE_CACHE_TTL_OPTIONS } from '../../../constants';
import {
	useCacheHeadersQuery,
	useEnsureEdgeRuleMutation,
	useUpdateCacheHeadersMutation,
} from '../../../../headers/hooks/useCacheHeadersApi';
import { ttlLabel } from './ttlLabel';

/**
 * The TTL choices, with a stored value no option names added in its place, so
 * the select shows what the header carries.
 *
 * @param {?number} ttl
 * @return {Array} options
 */
const ttlOptions = ( ttl ) =>
	! Number.isInteger( ttl ) ||
	PAGE_CACHE_TTL_OPTIONS.some( ( option ) => option.value === ttl )
		? PAGE_CACHE_TTL_OPTIONS
		: [ ...PAGE_CACHE_TTL_OPTIONS, { value: ttl, label: ttlLabel( ttl ) } ]
				.filter( ( option ) => '' !== option.label )
				.sort( ( a, b ) => a.value - b.value );

/**
 * Caching → Configuration → Page caching: the `Cache-Control` switch, the page
 * lifetime and the two stale windows (`GET`/`PUT /cache-headers`).
 *
 * Pages are kept on the edge only under the plugin's zone rule, so the card works
 * with the `caching` add-on and a linked zone — the same condition the backend
 * sends the header under. Switching it on also creates or switches on that rule.
 */
export const usePageCaching = () => {
	const query = useCacheHeadersQuery();
	const update = useUpdateCacheHeadersMutation();
	const ensureRule = useEnsureEdgeRuleMutation();
	const { enabled: entitled } = usePageGate( 'caching' );
	const { binding, isLoading: bindingLoading } = useDomainBinding();

	const data = query.data;
	const onEdge = entitled && DomainBinding.ACTIVE === binding;
	const unknown = query.isLoading || query.isError || bindingLoading;
	const busy = ! data || update.isPending || ensureRule.isPending;
	// An enabled switch can still be turned off while its edge rule is pending,
	// but cannot be turned back on until that request settles.
	const switchDisabled =
		! data ||
		update.isPending ||
		( ensureRule.isPending && ! data.enabled ) ||
		( ! onEdge && ! data.enabled );
	// The lifetime and the stale windows shape a header only page caching sends.
	const optionsDisabled = busy || ! onEdge || ! data.enabled;

	const handleToggleEnabled = () => {
		if ( switchDisabled ) {
			return;
		}
		const next = ! data.enabled;
		update.mutate(
			{ enabled: next },
			{
				onSuccess: () => {
					if ( next && onEdge ) {
						ensureRule.mutate();
					}
				},
			}
		);
	};

	const flip = ( field ) => () => {
		if ( optionsDisabled ) {
			return;
		}
		update.mutate( { [ field ]: ! data[ field ] } );
	};

	const handleTtlChange = ( next ) => {
		// The select reports a repeat pick too; that is not a change to send.
		if ( optionsDisabled || next === data.ttl ) {
			return;
		}
		update.mutate( { ttl: next } );
	};

	const handleToggleStaleIfError = flip( 'stale_if_error' );
	const handleToggleStaleWhileRevalidate = flip( 'stale_while_revalidate' );

	return {
		enabled: !! data?.enabled,
		staleIfError: !! data?.stale_if_error,
		staleWhileRevalidate: !! data?.stale_while_revalidate,
		ttl: unknown ? undefined : data?.ttl,
		ttlOptions: ttlOptions( data?.ttl ),
		ttlPlaceholder: loadPlaceholder( query.isError, query.isLoading ),
		unknown,
		switchDisabled,
		optionsDisabled,
		handleToggleEnabled,
		handleToggleStaleIfError,
		handleToggleStaleWhileRevalidate,
		handleTtlChange,
		// What a click anywhere on a switch row does (`SettingRows`' `onClick`),
		// left out while the row's switch cannot be used. A row's click is not
		// stopped by the locked tab's fieldset, so the page gate is checked here.
		enabledRowAction:
			entitled && ! switchDisabled ? handleToggleEnabled : undefined,
		staleIfErrorRowAction: optionsDisabled
			? undefined
			: handleToggleStaleIfError,
		staleWhileRevalidateRowAction: optionsDisabled
			? undefined
			: handleToggleStaleWhileRevalidate,
	};
};
