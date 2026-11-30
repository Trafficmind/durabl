import { useEffect, useRef, useState } from '@wordpress/element';

import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { useSettingsDraft } from '../../../SettingsDraft';
import {
	useRecaptchaStatsQuery,
	useResetRecaptchaStatsMutation,
	useSaveRecaptchaKeysMutation,
} from '../../../hooks/useLoginSecuritySettingsApi';
import {
	recaptchaDraftErrors,
	recaptchaPayload,
	scoreChartData,
	toRecaptchaDraft,
} from '../../../forms/recaptchaForm';
import { keyNotes } from './keyNotes';
import { KEY_CHECK, mintKeyCheckToken } from './siteKeyCheck';

/**
 * The switch, the threshold and test mode edit the tab's draft; the key pair
 * saves through its own button, because Google has to check it first: a token is
 * minted with the site key on this page and sent along, so the server can prove
 * the pair before storing it. That save sends the rest as stored, so the draft
 * keeps its edits.
 */
export const useRecaptchaSettingsCard = () => {
	// A key Google or the server refuses focuses its field.
	const { ref: cardRef, focusInvalid } = useFocusFirstInvalid();
	const { ready, draft, sources, errors, isSaving, updateMethod } =
		useSettingsDraft();
	const keysSave = useSaveRecaptchaKeysMutation();
	const stats = useRecaptchaStatsQuery();
	const reset = useResetRecaptchaStatsMutation();

	const [ keys, setKeys ] = useState( { siteKey: '', secretKey: '' } );
	const [ keyCheck, setKeyCheck ] = useState( null );
	// Google refused the secret key on the server (`recaptcha_secret_invalid`):
	// the field turns red until a key is edited; the shared toast says why.
	const [ secretRefused, setSecretRefused ] = useState( false );
	const [ resetOpen, setResetOpen ] = useState( false );

	const stored = sources.recaptcha;
	const settings = draft?.recaptcha;
	const update = ( patch ) => updateMethod( 'recaptcha', patch );
	const disabled = ! ready || isSaving;

	// Reseed the site key on a *changed* stored one only, so an identical refetch
	// leaves an edit in progress alone.
	const siteKeyStored = stored?.site_key ?? '';
	useEffect( () => {
		setKeys( ( prev ) => ( { ...prev, siteKey: siteKeyStored } ) );
	}, [ siteKeyStored ] );

	// A check answers for the keys it was started with, and only while mounted.
	const checkRun = useRef( 0 );
	useEffect( () => () => checkRun.current++, [] );

	const secretKeySet = !! stored?.secret_key_set;
	// The fields' own checks; `keysRequired` here means the pair is incomplete.
	const keyErrors = recaptchaDraftErrors(
		{ ...keys, enabled: true },
		secretKeySet
	);
	const keysDirty =
		keys.siteKey.trim() !== siteKeyStored || '' !== keys.secretKey.trim();
	const checking = KEY_CHECK.CHECKING === keyCheck;
	const canSaveKeys =
		ready &&
		keysDirty &&
		! keyErrors.siteKey &&
		! keyErrors.secretKey &&
		! keyErrors.keysRequired &&
		! isSaving &&
		! checking &&
		! keysSave.isPending;

	const handleSaveKeys = () => {
		if ( ! canSaveKeys ) {
			return;
		}
		const payload = recaptchaPayload( {
			...toRecaptchaDraft( stored ),
			...keys,
		} );
		const run = ++checkRun.current;
		setKeyCheck( KEY_CHECK.CHECKING );
		// A new check answers for the secret again: the last refusal was about
		// the attempt before it, whether this one succeeds or not.
		setSecretRefused( false );
		mintKeyCheckToken( payload.site_key ).then( ( { outcome, token } ) => {
			if ( run !== checkRun.current ) {
				return;
			}
			if ( KEY_CHECK.WORKS !== outcome ) {
				setKeyCheck( outcome );
				if ( KEY_CHECK.FAILS === outcome ) {
					focusInvalid();
				}
				return;
			}
			setKeyCheck( null );
			keysSave.mutate(
				{ ...payload, key_check_token: token },
				{
					onSuccess: ( result ) => {
						setKeys( { siteKey: result.site_key, secretKey: '' } );
						setKeyCheck( KEY_CHECK.WORKS );
					},
					onError: ( error ) => {
						const refused =
							'recaptcha_secret_invalid' === error?.code;
						setSecretRefused( refused );
						if ( refused ) {
							focusInvalid();
						}
					},
				}
			);
		} );
	};

	// The verdict was about the pair as stored or checked; editing either key
	// makes it stale.
	const setKey = ( patch ) => {
		checkRun.current++;
		setKeyCheck( null );
		setSecretRefused( false );
		setKeys( ( prev ) => ( { ...prev, ...patch } ) );
	};

	const notes = keyNotes( {
		keyCheck,
		siteKeyFormat: keyErrors.siteKey,
		secretKeyFormat: keyErrors.secretKey,
		keysMissing: Boolean( errors.recaptchaKeys ),
	} );

	const chartData = scoreChartData( stats.data?.buckets );
	const hasScores = chartData.some( ( row ) => row.count > 0 );

	return {
		cardRef,
		enabled: Boolean( settings?.enabled ),
		unknown: ! ready,
		disabled,
		toggleEnabled: () => ready && update( { enabled: ! settings.enabled } ),
		threshold: settings?.threshold ?? null,
		setThreshold: ( value ) =>
			value !== settings?.threshold && update( { threshold: value } ),
		testMode: Boolean( settings?.testMode ),
		toggleTestMode: () =>
			ready && update( { testMode: ! settings.testMode } ),
		siteKey: keys.siteKey,
		secretKey: keys.secretKey,
		secretKeySet,
		setSiteKey: ( value ) => setKey( { siteKey: value } ),
		setSecretKey: ( value ) => setKey( { secretKey: value } ),
		keyErrors: {
			siteKey: keyErrors.siteKey,
			secretKey: keyErrors.secretKey,
		},
		// A key someone else refused: the site key Google's check in this
		// browser did not accept (said in the site key's row), the secret key
		// the server's check did not (said by the toast).
		siteKeyRefused: KEY_CHECK.FAILS === keyCheck,
		secretKeyRefused: secretRefused,
		// What the site key's row says, and what the note beside Save keys says
		// (`keyNotes()`).
		siteKeyNote: notes.siteKey,
		keyNote: notes.pair,
		canSaveKeys,
		isSavingKeys: checking || keysSave.isPending,
		handleSaveKeys,
		chart: {
			data: chartData,
			hasScores,
			isLoading: stats.isLoading,
			unavailable: stats.isError,
			canReset: hasScores && ! reset.isPending,
			isResetting: reset.isPending,
			openReset: () => setResetOpen( true ),
		},
		reset: {
			open: resetOpen,
			busy: reset.isPending,
			close: () => setResetOpen( false ),
			confirm: () =>
				reset.mutate( undefined, {
					onSettled: () => setResetOpen( false ),
				} ),
		},
	};
};
