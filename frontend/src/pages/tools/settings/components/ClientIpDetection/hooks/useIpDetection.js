import { useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { errorMessage } from 'lib/apiError';
import {
	useDetectProxySettingsQuery,
	useRunDetectProxyMutation,
	useUpdateDetectProxySettingsMutation,
} from '../../../hooks/useSettingsApi';

// Each sentence translated on its own (frontend CLAUDE.md → i18n).
const LOAD_FAILED = __( 'The proxy detection settings could not be loaded' );
const DETECT_FAILED = __( 'The callback test failed to reach this site' );

// What the fields show while the settings read resolves: their defaults, with
// every control disabled — no swap, so the page doesn't jump on reload.
const LOADING_VIEW = {
	options: [ { value: '', label: __( 'Automatic (recommended)' ) } ],
	how_get_ips: '',
	presets: [
		{ value: '', label: __( 'None' ) },
		{ value: 'trafficmind', label: __( 'Trafficmind' ) },
		{ value: 'cloudflare', label: __( 'Cloudflare' ) },
	],
	trusted_proxy_preset: '',
	trusted_proxies: '',
	recommendation: '',
};

// The three fields the Client IP detection card edits. `trusted_proxies` is
// stored one entry per line; the field shows them as chips.
const FIELDS = [ 'how_get_ips', 'trusted_proxy_preset', 'trusted_proxies' ];

/**
 * The stored proxies as a list: one entry per line, blank lines dropped.
 *
 * @param {string} text the stored value
 * @return {string[]} the entries
 */
export const proxiesFromText = ( text ) =>
	String( text || '' )
		.split( /\r?\n/ )
		.map( ( line ) => line.trim() )
		.filter( Boolean );

const draftOf = ( view ) => ( {
	how_get_ips: view.how_get_ips ?? '',
	trusted_proxy_preset: view.trusted_proxy_preset ?? '',
	trusted_proxies: proxiesFromText( view.trusted_proxies ).join( '\n' ),
} );

/**
 * Business hook for Client IP detection (Tools → Settings). The three fields
 * are a draft saved by the page's "Unsaved changes" bar, never written into the
 * query cache; Test again runs a detection at once, as it changes nothing the
 * draft holds.
 *
 * Opening the card does not tick the Dashboard's IP step: a detection that
 * failed here is no check. The step derives from what the card writes, and
 * the shared mutation cache re-reads the checklist after each of those writes.
 */
export const useIpDetection = () => {
	const query = useDetectProxySettingsQuery();
	const update = useUpdateDetectProxySettingsMutation();
	const run = useRunDetectProxyMutation();
	const settings = query.data ?? null;
	const ready = null !== settings;
	const view = settings || LOADING_VIEW;

	// An undelivered round-trip keeps the last verified header and answers
	// 200, so it is no error — but the card alone would not show it failed.
	const [ detectFailed, setDetectFailed ] = useState( false );

	const saved = useMemo( () => draftOf( view ), [ view ] );
	const savedKey = JSON.stringify( saved );
	const [ draft, setDraft ] = useState( saved );

	// Reseed on a changed snapshot only, so a refetch echoing the same settings
	// leaves an edit in progress alone.
	useEffect( () => {
		setDraft( saved );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ savedKey ] );

	const changed = FIELDS.filter( ( key ) => draft[ key ] !== saved[ key ] );

	const edit = ( key, value ) => {
		if ( ready ) {
			setDraft( ( prev ) => ( { ...prev, [ key ]: value } ) );
		}
	};

	let error = null;
	if ( query.isError ) {
		error = errorMessage( query.error, LOAD_FAILED );
	} else if ( detectFailed ) {
		error = DETECT_FAILED;
	}

	const recommendation = view.recommendation;

	return {
		settings,
		ready,
		view,
		draft,
		proxies: proxiesFromText( draft.trusted_proxies ),
		recommendation,
		loading: query.isLoading,
		error,
		detecting: run.isPending,
		dirty: ready && changed.length > 0,
		saving: update.isPending,
		setMethod: ( value ) => edit( 'how_get_ips', value ),
		setPreset: ( value ) => edit( 'trusted_proxy_preset', value ),
		setProxies: ( list ) => edit( 'trusted_proxies', list.join( '\n' ) ),
		// Sends only what changed; resolves once the server answered.
		save: () =>
			new Promise( ( resolve, reject ) => {
				if ( ! ready || ! changed.length ) {
					resolve();
					return;
				}
				setDetectFailed( false );
				const patch = Object.fromEntries(
					changed.map( ( key ) => [ key, draft[ key ] ] )
				);
				update.mutate(
					{ patch },
					{ onSuccess: resolve, onError: reject }
				);
			} ),
		discard: () => setDraft( saved ),
		handleDetect: () => {
			setDetectFailed( false );
			run.mutate( undefined, {
				onSuccess: ( result ) => setDetectFailed( ! result?.delivered ),
			} );
		},
	};
};
