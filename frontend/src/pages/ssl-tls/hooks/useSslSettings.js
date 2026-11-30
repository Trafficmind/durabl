import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
	getSslSettings,
	updateSslEncryptionMode,
	updateSslForceHttps,
	updateSslMinimumTlsVersion,
	updateSslTls13,
	updateSslAutomaticHttpsRewrites,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { DOMAIN_NOT_REGISTERED } from 'lib/queryErrors';
import { usePageGate } from 'hooks/useFeatureGate';
import { PREVIEW_SSL_SETTINGS } from './previewSslTls';

const DEFAULT_SETTINGS = {
	// Empty = "Off (Not Secure)"; a nil/unset mode must not show as Flexible.
	encryption_mode: '',
	force_https: false,
	minimum_tls_version: 'TLSv1.2',
	use_tls_v1_3: true,
	automatic_https_rewrites: false,
	is_ssl_certificate_pending: false,
	sync_ns: true,
};

// Each setting maps to its own platform endpoint (1 action = 1 request),
// matching the frontend-client. The key is the cache/field name; the writer
// takes the new value and performs the granular PUT.
const WRITERS = {
	encryption_mode: updateSslEncryptionMode,
	force_https: updateSslForceHttps,
	minimum_tls_version: updateSslMinimumTlsVersion,
	use_tls_v1_3: updateSslTls13,
	automatic_https_rewrites: updateSslAutomaticHttpsRewrites,
};

// Loads the SSL/TLS configuration and exposes a per-field updater.
// Writes are gated by `canEdit` (premium): when disabled, `updateSetting` is a
// no-op so the read-only / free experience never mutates anything.
export const useSslSettings = ( canEdit ) => {
	const qc = useQueryClient();

	const { data, isLoading, error } = useQuery( {
		queryKey: queryKeys.sslSettings(),
		queryFn: getSslSettings,
		meta: {
			skipErrorBanner: ( failure ) =>
				DOMAIN_NOT_REGISTERED === failure?.code,
		},
		select: ( settings ) =>
			settings && typeof settings === 'object'
				? { ...DEFAULT_SETTINGS, ...settings }
				: DEFAULT_SETTINGS,
	} );

	// No zone bound yet (RemoteZoneService::zone_or_error(), `SslController`'s
	// `get_settings`/every `update_*` handler) — every write would 409 anyway,
	// so the page disables its inputs instead of letting the user pick a value
	// that only gets rejected and rolled back.
	const domainNotRegistered = error?.code === 'domain_not_registered';
	// Any other failure (5xx, expired nonce, network) is a genuine load error,
	// not this expected precondition — `select` only ever runs on success, so
	// `data`/`settings` below silently falls back to DEFAULT_SETTINGS on it too,
	// and callers must not read that fallback as the real, current mode.
	const isError = Boolean( error ) && ! domainNotRegistered;

	const mutation = useMutation( {
		mutationFn: ( { key, value } ) => WRITERS[ key ]( value ),
		// Optimistically apply the single-field change, remembering the previous
		// cache so a failed save can be rolled back.
		onMutate: async ( { key, value } ) => {
			await qc.cancelQueries( { queryKey: queryKeys.sslSettings() } );
			const previous = qc.getQueryData( queryKeys.sslSettings() );
			qc.setQueryData( queryKeys.sslSettings(), ( old ) => ( {
				...( old ?? DEFAULT_SETTINGS ),
				[ key ]: value,
			} ) );
			return { previous };
		},
		// Restore unconditionally — a `previous` of `undefined` (the GET never
		// succeeded, e.g. domain not yet registered/resolvable, a genuine 409)
		// is itself the correct rollback target, not a reason to skip it. The
		// old `!== undefined` guard let a rejected optimistic value stick
		// forever in exactly that case. `setQueryData` is a no-op when the
		// value resolves to `undefined`, so that case needs an explicit
		// `removeQueries` instead — it drops the bad optimistic value and lets
		// `select`'s `data ?? DEFAULT_SETTINGS` fallback take over again.
		onError: ( _err, _vars, context ) => {
			if ( ! context || ! ( 'previous' in context ) ) {
				return;
			}
			if ( context.previous === undefined ) {
				qc.removeQueries( {
					queryKey: queryKeys.sslSettings(),
					exact: true,
				} );
			} else {
				qc.setQueryData( queryKeys.sslSettings(), context.previous );
			}
		},
		onSettled: () =>
			qc.invalidateQueries( { queryKey: queryKeys.sslSettings() } ),
	} );

	const updateSetting = ( key, value ) => {
		if ( ! canEdit || ! WRITERS[ key ] ) {
			return;
		}
		mutation.mutate( { key, value } );
	};

	return {
		settings: data ?? DEFAULT_SETTINGS,
		loading: isLoading,
		unavailable: isError,
		domainNotRegistered,
		// No confirmed value to show: the read is in flight, failed, or was
		// refused for want of a linked domain. `settings` is DEFAULT_SETTINGS in
		// all three, so a control must render its unknown state, never that
		// placeholder as the site's "Off" or "TLSv1.2". `unavailable` stays the
		// failure alone: a missing domain is a setup step, not a failed read.
		unknown: isLoading || isError || domainNotRegistered,
		// A failed toggle rolls back the optimistic cache (onError) and surfaces
		// via the global mutation error toast — nothing to expose here.
		updateSetting,
		// Combines the premium gate with the domain-registration precondition,
		// a failed load, and the load still being in flight — callers use this
		// as the single `disabled` prop for their inputs, so nothing writes
		// from a settings object the page never actually confirmed (including
		// the brief window before the first response, where `settings` is
		// still the same DEFAULT_SETTINGS placeholder as on a real failure).
		writesDisabled:
			! canEdit || domainNotRegistered || isError || isLoading,
	};
};

// For the cards drawn under the locked page's upsell (the TLS switches,
// Encryption Mode): the design's sample in place of the settings. Everything
// outside the upsell — the header's "Always use HTTPS", the pending-certificate
// notice — reads `useSslSettings` and keeps the real values.
export const useSslSettingsUnderUpsell = ( canEdit ) => {
	const result = useSslSettings( canEdit );
	const { preview } = usePageGate( 'sslTls' );

	return preview
		? {
				...result,
				settings: PREVIEW_SSL_SETTINGS,
				loading: false,
				unavailable: false,
				unknown: false,
		  }
		: result;
};
