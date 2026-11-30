import { useState, useEffect } from '@wordpress/element';
import { loadPlaceholder } from 'lib/loadPlaceholder';
import { usePageGate } from 'hooks/useFeatureGate';
import {
	useSortQueryRowQuery,
	useCachingLevelQuery,
	useBrowserCacheTtlQuery,
	useSetSortQueryRowMutation,
	useSetCachingLevelMutation,
	useSetBrowserCacheTtlMutation,
	usePurgeCacheMutation,
	useCacheStateQuery,
	useSetCacheEnabledMutation,
} from '../../hooks/useCacheConfigurationApi';
import {
	useCacheDevModeQuery,
	useSetCacheDevModeMutation,
} from 'hooks/useCacheDevMode';

export const useCacheConfiguration = () => {
	const id = null;

	const [ showPurgeModal, setShowPurgeModal ] = useState( false );
	const { enabled: unlocked } = usePageGate( 'caching' );

	// ── Queries ───────────────────────────────────────────────────────────────
	const devModeQuery = useCacheDevModeQuery();
	const sortQueryQuery = useSortQueryRowQuery();
	const cachingLevelQuery = useCachingLevelQuery();
	const ttlQuery = useBrowserCacheTtlQuery();
	const cacheStateQuery = useCacheStateQuery();

	// ── Local optimistic state ────────────────────────────────────────────────
	const [ cacheEnabled, setCacheEnabled ] = useState( false );
	const [ devModeEnabled, setDevModeEnabled ] = useState( false );
	const [ sortQueryRowEnabled, setSortQueryRowEnabled ] = useState( false );
	const [ cachingLevel, setCachingLevel ] = useState( 'basic' );
	const [ browserCacheTtl, setBrowserCacheTtl ] = useState( 1200 );

	// Flat `{ enabled, cache_domain }` — no `data.status` wrapper here.
	useEffect( () => {
		if ( cacheStateQuery.data !== undefined ) {
			setCacheEnabled( cacheStateQuery.data?.enabled ?? false );
		}
	}, [ cacheStateQuery.data ] );

	useEffect( () => {
		if ( devModeQuery.data !== undefined ) {
			setDevModeEnabled( devModeQuery.data?.data?.status ?? false );
		}
	}, [ devModeQuery.data ] );

	useEffect( () => {
		if ( sortQueryQuery.data !== undefined ) {
			setSortQueryRowEnabled(
				sortQueryQuery.data?.data?.status ?? false
			);
		}
	}, [ sortQueryQuery.data ] );

	useEffect( () => {
		if ( cachingLevelQuery.data !== undefined ) {
			setCachingLevel( cachingLevelQuery.data?.data?.value ?? 'basic' );
		}
	}, [ cachingLevelQuery.data ] );

	useEffect( () => {
		if ( ttlQuery.data !== undefined ) {
			setBrowserCacheTtl( ttlQuery.data?.data?.value ?? 1200 );
		}
	}, [ ttlQuery.data ] );

	// ── Mutations ─────────────────────────────────────────────────────────────
	const cacheMutation = useSetCacheEnabledMutation();
	const devModeMutation = useSetCacheDevModeMutation();
	const sortQueryMutation = useSetSortQueryRowMutation();
	const cachingLevelMutation = useSetCachingLevelMutation();
	const ttlMutation = useSetBrowserCacheTtlMutation();
	const purgeMutation = usePurgeCacheMutation();

	// None of these settings have a local fallback (Service/CLAUDE.md: Caching is
	// remote-only) — every read/write 409s with `domain_not_registered`
	// (CachingController → MapsRemoteResult → RemoteZoneService::zone_or_error())
	// when the site has no zone bound yet, so the inputs are disabled instead
	// of accepting a change that only gets rejected and rolled back.
	const remoteQueries = [
		devModeQuery,
		sortQueryQuery,
		cachingLevelQuery,
		ttlQuery,
	];
	const domainNotRegistered = remoteQueries.some(
		( query ) => query.error?.code === 'domain_not_registered'
	);
	// A genuine load failure (incl. "not connected to Trafficmind") is
	// distinct from the expected precondition above and must disable writes
	// the same way — an untouched default (Off/Basic/1200s) must not accept an
	// edit built on a value that was never actually confirmed.
	const failedQuery = remoteQueries.find(
		( query ) =>
			query.isError && query.error?.code !== 'domain_not_registered'
	);
	const isError = Boolean( failedQuery );
	const error = failedQuery?.error ?? null;
	const isLoading = remoteQueries.some( ( query ) => query.isLoading );

	// ── Handlers ──────────────────────────────────────────────────────────────
	const handleCacheToggle = () => {
		const next = ! cacheEnabled;
		setCacheEnabled( next );
		cacheMutation.mutate( next, {
			onError: () => setCacheEnabled( ! next ),
		} );
	};

	const handleDevModeToggle = () => {
		const next = ! devModeEnabled;
		setDevModeEnabled( next );
		devModeMutation.mutate(
			{ domainId: id, status: next },
			{ onError: () => setDevModeEnabled( ! next ) }
		);
	};

	const handleSortQueryRowToggle = () => {
		const next = ! sortQueryRowEnabled;
		setSortQueryRowEnabled( next );
		sortQueryMutation.mutate(
			{ domainId: id, status: next },
			{ onError: () => setSortQueryRowEnabled( ! next ) }
		);
	};

	const handleCachingLevelChange = ( next ) => {
		setCachingLevel( next );
		cachingLevelMutation.mutate(
			{ domainId: id, type: next },
			{ onError: () => setCachingLevel( cachingLevel ) }
		);
	};

	const handleTtlChange = ( next ) => {
		setBrowserCacheTtl( next );
		ttlMutation.mutate(
			{ domainId: id, value: next },
			{ onError: () => setBrowserCacheTtl( browserCacheTtl ) }
		);
	};

	const handlePurge = ( type, contentType = '', content = [] ) => {
		purgeMutation.mutate( {
			domainId: id,
			type,
			content_type: contentType,
			content,
		} );
	};

	const canToggleCache = '' !== ( cacheStateQuery.data?.cache_domain ?? '' );
	const devModeUnknown = devModeQuery.isError || devModeQuery.isLoading;
	const sortQueryRowUnknown =
		sortQueryQuery.isError || sortQueryQuery.isLoading;
	const disabled = domainNotRegistered || isError || isLoading;

	return {
		cacheEnabled,
		// Empty until the domain is registered upstream (the backend seeds the
		// CDN host then); enabling without it is a 409, so the toggle stays
		// inert rather than surfacing an error toast on click.
		canToggleCache,
		handleCacheToggle,
		// What a click anywhere on a switch row does (`SettingRows`' `onClick`),
		// left out while the row's switch cannot be used.
		cacheRowAction:
			unlocked && canToggleCache ? handleCacheToggle : undefined,
		devModeRowAction:
			unlocked && ! disabled && ! devModeUnknown
				? handleDevModeToggle
				: undefined,
		sortQueryRowAction:
			unlocked && ! disabled && ! sortQueryRowUnknown
				? handleSortQueryRowToggle
				: undefined,
		devModeEnabled,
		sortQueryRowEnabled,
		browserCacheTtl,
		cachingLevel,
		// Each field's own "unknown" state — a load in flight or a failed one
		// that never confirmed a value must not render as a plausible Off/Basic/
		// 1200s default (see frontend/CLAUDE.md). Per-field, not shared: one
		// query failing must not blank the three that answered fine.
		devModeUnknown,
		sortQueryRowUnknown,
		// Selects show the actual "Loading…"/"Failed to load" text instead of a
		// bare unknown flag (unlike the two toggles above, which have no text
		// slot to hold that distinction).
		cachingLevelUnknown:
			cachingLevelQuery.isError || cachingLevelQuery.isLoading,
		cachingLevelPlaceholder: loadPlaceholder(
			cachingLevelQuery.isError,
			cachingLevelQuery.isLoading
		),
		browserCacheTtlUnknown: ttlQuery.isError || ttlQuery.isLoading,
		browserCacheTtlPlaceholder: loadPlaceholder(
			ttlQuery.isError,
			ttlQuery.isLoading
		),
		// Any one of the four failing means nothing on this tab can be trusted
		// to write from, so every control locks together (mirrors
		// OWASPConfiguration's isDisabled) — same reasoning as domainNotRegistered.
		disabled,
		isError,
		error,
		showPurgeModal,
		openPurgeModal: () => setShowPurgeModal( true ),
		closePurgeModal: () => setShowPurgeModal( false ),
		isPurging: purgeMutation.isPending,
		handlePurge,
		handleCachingLevelChange,
		handleTtlChange,
		handleDevModeToggle,
		handleSortQueryRowToggle,
	};
};
