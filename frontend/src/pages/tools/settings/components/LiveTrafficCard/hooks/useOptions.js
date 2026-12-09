import { useEffect, useMemo, useState } from '@wordpress/element';
import {
	useLiveTrafficSettingsQuery,
	useUpdateLiveTrafficSettingsMutation,
} from '../../../../hooks/useLiveTrafficApi';

const DEFAULTS = {
	logging_mode: 'all_traffic',
	crawl_collection_enabled: true,
	anonymize_ip: false,
	exclude_personal_data: false,
	log_admin_requests: true,
	ignore_publishers: false,
	// Ships on, like LiveTrafficSettingsService::ignore_local_cron().
	ignore_local_cron: true,
	max_rows: 20000,
	max_age_days: 30,
	// Mirrors StaticAssetProxy::OPTION_ENABLED (durabl_static_proxy_enabled).
	static_proxy_enabled: false,
	// Mirrors StaticAssetProxy::OPTION_ADMIN_ENABLED.
	static_proxy_admin_enabled: false,
	// Mirrors StaticAssetProxy::OPTION_COMPAT_SUFFIX — read-only: the emitted URL's
	// shape, which the backend picks. Never sent back.
	static_proxy_compat_suffix: false,
	// Mirrors StaticAssetProxy::access_rules_visible() — read-only, and a property of
	// the web server rather than a setting. It picks which wording the access-rules
	// caveat uses, not whether it appears; **true** so a screen that has not loaded yet
	// never flashes the alarming half.
	static_proxy_access_rules_visible: true,
};

// Mirrors LiveTrafficSettingsService::MAX_ROWS_* / MAX_AGE_DAYS_* on the backend.
export const LIMITS = {
	max_rows: { min: 1, max: 1000000 },
	max_age_days: { min: 1, max: 30 },
};

const outOfRange = ( values ) =>
	Object.entries( LIMITS ).reduce( ( acc, [ key, { min, max } ] ) => {
		const n = Number( values[ key ] );
		if ( ! Number.isInteger( n ) || n < min || n > max ) {
			acc[ key ] = true;
		}
		return acc;
	}, {} );

// Hoisted rather than inlined into the query: react-query memoises `select` on the
// function's own identity, so a fresh arrow every render rebuilds `query.data` into a
// new object every render — and the reseed effect below watches that value.
const withDefaults = ( data ) => ( { ...DEFAULTS, ...data } );

// Identity of a settings snapshot, for "has the draft diverged" and "is this a new
// snapshot". The two number inputs hand back strings, so a value typed back to what
// the server holds must not read as an edit — coerced exactly as `handleSave` coerces
// it. Key order is the spread's, i.e. DEFAULTS', on both sides of every comparison.
const fingerprint = ( values ) =>
	JSON.stringify( {
		...values,
		max_rows: Number( values.max_rows ),
		max_age_days: Number( values.max_age_days ),
	} );

export const useOptions = () => {
	const [ fieldErrors, setFieldErrors ] = useState( {} );
	// `{ ok, compat_suffix }` from the last save that had to prove the static-file
	// feature against the server. Local, not cached: it describes that save only.
	const [ staticProxyCheck, setStaticProxyCheck ] = useState( null );

	const query = useLiveTrafficSettingsQuery( withDefaults );

	// The form never edits what it has not read: until the query resolves there is no
	// snapshot, only the defaults the disabled controls render. A failed read stays on
	// `ready === false`, so a PUT can never carry the defaults over the network's real
	// settings — `max_rows` alone would trim `request_logs` down to 20000 rows.
	const ready = query.data !== undefined;
	// What the server last told us, and the only thing the query cache ever holds.
	const saved = query.data ?? DEFAULTS;
	const savedKey = useMemo( () => fingerprint( saved ), [ saved ] );

	// The draft the form edits, deliberately kept out of the query cache. That cache is
	// the server's answer: an unsaved edit written into it is indistinguishable from a
	// saved one — no toast, no dirty marker, nothing to say the network still holds
	// something else — and it stays at the mercy of the query lifecycle, since the
	// shared client leaves `refetchOnMount` on and a refetch overwrites whatever sits
	// there. Both halves of that were reachable: the Tools tabs render conditionally,
	// so a trip to another Tools tab and back unmounts this form, returning either to
	// edits that looked committed (inside `staleTime`) or to edits silently replaced by
	// server values (past it, or past `gcTime`). A local draft makes leaving the tab
	// discard it every time instead of sometimes — the same contract Settings'
	// `useEmailNotifications` keeps.
	const [ form, setForm ] = useState( saved );

	// Reseed from each fresh snapshot: the first read, and a refetch that actually
	// returns something new. Keyed on the serialised snapshot rather than the object,
	// so a refetch echoing identical settings leaves an in-flight edit alone.
	useEffect( () => {
		setForm( saved );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ savedKey ] );

	const mutation = useUpdateLiveTrafficSettingsMutation();

	const patch = ( key, value ) => {
		if ( ! ready ) {
			return;
		}
		setFieldErrors( ( prev ) =>
			prev[ key ] ? { ...prev, [ key ]: undefined } : prev
		);
		setForm( ( prev ) => ( { ...prev, [ key ]: value } ) );
	};

	// Discards the draft back to the saved snapshot. The static-file verdict survives:
	// it reports what the last save did, which dropping unsaved edits does not undo.
	const handleCancel = () => {
		setForm( saved );
		setFieldErrors( {} );
	};

	// Resolves once the server answered (rejects on a failure, which the shared
	// mutation toast reports), so the page's "Unsaved changes" bar can wait for
	// it. Also the `<form>` submit handler, hence the optional event.
	const handleSave = ( ev ) => {
		ev?.preventDefault?.();

		if ( ! ready ) {
			return Promise.resolve();
		}

		// Two fields come back on every read that are not settings — the URL shape the
		// backend picked and whether it can read this server's access rules — so they
		// are dropped rather than echoed into a PUT that would ignore them.
		const writable = { ...form };
		delete writable.static_proxy_compat_suffix;
		delete writable.static_proxy_access_rules_visible;

		const payload = {
			...writable,
			max_rows: Number( form.max_rows ),
			max_age_days: Number( form.max_age_days ),
		};

		// An out-of-range number only paints its input red — no message.
		const invalid = outOfRange( payload );
		setFieldErrors( invalid );
		if ( Object.keys( invalid ).length ) {
			return Promise.resolve();
		}

		// Cleared here rather than on success, so a refusal message cannot outlive the
		// attempt it was about.
		setStaticProxyCheck( null );

		return new Promise( ( resolve, reject ) =>
			mutation.mutate( payload, {
				onSuccess: ( result ) => {
					// The draft is reseeded here as well as by the effect above, because a
					// refusal rolls the switch back to what it already was: the snapshot then
					// comes back byte-identical, `savedKey` never changes, and an effect that
					// watches for a *changed* snapshot would leave the refused switch on.
					setForm( withDefaults( result.settings ) );
					setStaticProxyCheck( result.static_proxy_check ?? null );
					setFieldErrors( {} );
					resolve();
				},
				onError: ( err ) => {
					const params = err?.data?.params;
					if ( params && typeof params === 'object' ) {
						setFieldErrors( params );
					}
					reject( err );
				},
			} )
		);
	};

	return {
		// The draft, not the saved settings — the screen renders what is being edited.
		form,
		// False while the settings are being read *and* after a read that failed — the
		// screen disables its controls on it, not on `isLoading` alone.
		ready,
		saving: mutation.isPending,
		fieldErrors,
		patch,
		handleSave,
		handleCancel,
		// Drives both buttons: nothing to save and nothing to discard while the draft
		// still matches the snapshot. Validity is deliberately not part of it — an
		// out-of-range number has to reach `handleSave` to paint its input red.
		isDirty: fingerprint( form ) !== savedKey,
		// Whether a Save would send anything: the numbers are in range.
		valid: ! Object.keys( outOfRange( form ) ).length,
		// The last save's verdict on the static-file feature, or null when that save
		// asked nothing (or nothing has been saved yet).
		staticProxyCheck,
	};
};
