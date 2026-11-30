import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { useToast } from 'components/Toast';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';

import {
	useCustomLoginQuery,
	useLoginLimitQuery,
	useLoginSecurityGeneralQuery,
	useLoginSecurityIntegrationsQuery,
	useLoginSecurityPasskeysQuery,
	useLoginSecuritySettingsQuery,
	useLoginSecurityTwoFactorQuery,
	useRecaptchaSettingsQuery,
	useSaveRecaptchaSettingMutation,
	useSetMethodEnabledMutation,
	useUpdateCustomLoginMutation,
	useUpdateLoginLimitMutation,
	useUpdateLoginSecurityGeneralMutation,
	useUpdateLoginSecurityIntegrationsMutation,
	useUpdateLoginSecurityPasskeysMutation,
	useUpdateLoginSecurityTwoFactorMutation,
} from '../../hooks/useLoginSecuritySettingsApi';
import {
	movesPasskeys,
	passkeysErrors,
	passkeysPayload,
	toPasskeysDraft,
} from '../../forms/passkeysForm';
import { toTwoFactorDraft, twoFactorPayload } from './twoFactorForm';
import {
	generalPayload,
	isValidGrace,
	toGeneralDraft,
} from '../../forms/generalForm';
import {
	MAX_BLOCK_MESSAGE_CHARS,
	bruteForcePayload,
	characterCount,
	toBruteForceDraft,
} from '../../forms/bruteForceForm';
import { recaptchaPayload, toRecaptchaDraft } from '../../forms/recaptchaForm';
import {
	customLoginPayload,
	redirectUrlInvalid,
	toCustomLoginDraft,
} from '../../forms/customLoginForm';
import { ownRolesNewlyRequired } from '../../forms/methodPolicyForm';
import { useReminderRun } from './useReminderRun';

// A method's editable options. Its `enabled` is left out: each switch is a field of
// `/login-security/settings`, a route of its own.
const withoutEnabled = ( { enabled, ...policy } ) => policy;

const same = ( a, b ) => JSON.stringify( a ) === JSON.stringify( b );

// What the header saves of reCAPTCHA: the switch, the threshold and test mode.
// The key pair is saved by the card's own button, after Google has checked it.
const toRecaptchaSection = ( data ) => {
	const { enabled, threshold, testMode } = toRecaptchaDraft( data );
	return { enabled, threshold, testMode };
};

const toWooCommerceDraft = ( data ) => ( {
	integration: data.woocommerce,
	securityMenus: data.account_menus,
	singleColumn: data.stacked_layout,
	shortcodes: data.shortcodes,
} );

const wooCommercePayload = ( draft ) => ( {
	woocommerce: draft.integration,
	account_menus: draft.securityMenus,
	stacked_layout: draft.singleColumn,
	shortcodes: draft.shortcodes,
} );

// The draft field each method's switch is held in.
const ENABLED_FIELD = {
	passkeys: 'passkeysEnabled',
	twoFactor: 'twoFactorEnabled',
};

/**
 * Everything Login Security → Settings edits, as one draft: the unsaved-changes
 * bar's Save changes stores it and Discard discards it.
 *
 * @param {boolean} active whether the Settings tab is open; the reads wait for it
 */
export const useLoginSecuritySettingsDraft = ( active ) => {
	// A save the server refuses for a field it names focuses that field.
	const { ref: formRef, focusInvalid } = useFocusFirstInvalid();
	const switches = useLoginSecuritySettingsQuery( { enabled: active } );
	const passkeysQuery = useLoginSecurityPasskeysQuery( { enabled: active } );
	const twoFactorQuery = useLoginSecurityTwoFactorQuery( {
		enabled: active,
	} );
	const generalQuery = useLoginSecurityGeneralQuery( { enabled: active } );
	const loginLimitQuery = useLoginLimitQuery( { enabled: active } );
	const integrationsQuery = useLoginSecurityIntegrationsQuery( {
		enabled: active,
	} );
	const recaptchaQuery = useRecaptchaSettingsQuery( { enabled: active } );
	const customLoginQuery = useCustomLoginQuery( { enabled: active } );
	const setMethodEnabled = useSetMethodEnabledMutation();
	const savePasskeys = useUpdateLoginSecurityPasskeysMutation();
	const saveTwoFactor = useUpdateLoginSecurityTwoFactorMutation();
	const saveGeneral = useUpdateLoginSecurityGeneralMutation();
	const saveLoginLimit = useUpdateLoginLimitMutation();
	const saveIntegrations = useUpdateLoginSecurityIntegrationsMutation();
	const saveRecaptcha = useSaveRecaptchaSettingMutation();
	const saveCustomLogin = useUpdateCustomLoginMutation();
	const toast = useToast();
	// The setup reminder run, here because this provider outlives the tabs.
	const reminders = useReminderRun();
	// The server refused the allowlist on the last save; cleared by an edit.
	const [ allowlistRefused, setAllowlistRefused ] = useState( false );
	// The passkey fields the server refused on the last save (`data.params`
	// names them); each is cleared by an edit of its own.
	const [ passkeysRefused, setPasskeysRefused ] = useState( {} );
	// The server refused the redirect target on the last save (`data.params`
	// names it); cleared by an edit of the field.
	const [ redirectUrlRefused, setRedirectUrlRefused ] = useState( '' );
	// Covers the whole save, the gaps between its requests included.
	const [ saving, setSaving ] = useState( false );
	const [ saveConfirmOpen, setSaveConfirmOpen ] = useState( false );
	// Set by a failed save: the draft is kept rather than reseeded.
	const keepDraft = useRef( false );

	const passkeys = passkeysQuery.data ?? null;
	const twoFactor = twoFactorQuery.data ?? null;
	const general = generalQuery.data ?? null;
	const loginLimit = loginLimitQuery.data ?? null;
	const recaptcha = recaptchaQuery.data ?? null;
	const integrations = integrationsQuery.data ?? null;
	const customLogin = customLoginQuery.data ?? null;

	const saved =
		switches.data &&
		passkeys &&
		twoFactor &&
		general &&
		loginLimit &&
		recaptcha &&
		integrations &&
		customLogin
			? {
					passkeysEnabled: switches.data.passkeys_enabled,
					twoFactorEnabled: switches.data.two_factor_enabled,
					passkeys: withoutEnabled( toPasskeysDraft( passkeys ) ),
					twoFactor: withoutEnabled( toTwoFactorDraft( twoFactor ) ),
					general: toGeneralDraft( general ),
					bruteForce: toBruteForceDraft( loginLimit ),
					recaptcha: toRecaptchaSection( recaptcha ),
					woocommerce: toWooCommerceDraft( integrations ),
					customLogin: toCustomLoginDraft( customLogin ),
			  }
			: null;
	const [ draft, setDraft ] = useState( null );

	// Reseed on a *changed* snapshot only, so an identical refetch leaves an
	// edit in flight alone. Not while a save runs: each section's answer moves
	// the snapshot, and a reseed then would drop the sections not sent yet. A
	// save that went through reseeds once at the end; one that failed keeps the
	// draft — the sections it stored already match, the rest keep their edits
	// for a retry.
	const savedKey = saved ? JSON.stringify( saved ) : '';
	useEffect( () => {
		if ( saving ) {
			return;
		}
		if ( keepDraft.current ) {
			keepDraft.current = false;
			return;
		}
		setDraft( saved );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ savedKey, saving ] );

	const ready = null !== saved && null !== draft;
	const isDirty = ready && ! same( draft, saved );
	// Field errors that hold the save back: an empty hostname list while passkeys
	// are on, a setup period outside the server's range, a block message longer
	// than the route accepts, reCAPTCHA on without a stored key pair (the route
	// refuses it), old addresses redirecting to no valid URL. A refused
	// allowlist, passkey domain, hostname list or redirect target is the server's
	// verdict on what was sent, so it marks the field, not the save.
	const errors = ready
		? {
				...passkeysErrors( {
					...draft.passkeys,
					enabled: draft.passkeysEnabled,
				} ),
				gracePeriodDays: ! isValidGrace(
					draft.general.gracePeriodDays
				),
				blockMessage:
					characterCount( draft.bruteForce.blockMessage ) >
					MAX_BLOCK_MESSAGE_CHARS,
				recaptchaKeys:
					draft.recaptcha.enabled &&
					! ( '' !== recaptcha.site_key && recaptcha.secret_key_set ),
				redirectUrl: redirectUrlInvalid( draft.customLogin ),
		  }
		: {};
	const isValid = ! Object.values( errors ).some( Boolean );
	const isSaving = saving;

	// The methods this save would newly require of a role the signed-in user
	// holds — which can lock them out at their next sign-in.
	const ownRoleMethods = ready
		? [
				[ 'passkeys', passkeys, draft.passkeysEnabled ],
				[ 'twoFactor', twoFactor, draft.twoFactorEnabled ],
		  ]
				.filter(
					( [ method, data, enabled ] ) =>
						enabled &&
						ownRolesNewlyRequired( data, draft[ method ].roles )
							.length > 0
				)
				.map( ( [ method ] ) => method )
		: [];
	// A save that would stop the passkeys on file working: a changed passkey
	// domain or a removed hostname.
	const passkeysMove = ready && movesPasskeys( passkeys, draft.passkeys );
	const needsConfirm = ownRoleMethods.length > 0 || passkeysMove;

	const save = async () => {
		if ( ! isDirty || ! isValid || isSaving ) {
			return;
		}
		setSaving( true );
		// Whether any section went to the server: only then is there anything
		// to report as saved.
		let sent = false;
		const send = async ( mutation, body ) => {
			await mutation.mutateAsync( body );
			sent = true;
		};
		try {
			// One switch per call, as the route wants.
			if ( draft.passkeysEnabled !== saved.passkeysEnabled ) {
				await send( setMethodEnabled, {
					passkeys_enabled: draft.passkeysEnabled,
				} );
			}
			if ( draft.twoFactorEnabled !== saved.twoFactorEnabled ) {
				await send( setMethodEnabled, {
					two_factor_enabled: draft.twoFactorEnabled,
				} );
			}
			if ( ! same( draft.passkeys, saved.passkeys ) ) {
				await send(
					savePasskeys,
					passkeysPayload( passkeys, draft.passkeys )
				);
			}
			if ( ! same( draft.twoFactor, saved.twoFactor ) ) {
				await send(
					saveTwoFactor,
					twoFactorPayload( twoFactor, draft.twoFactor )
				);
			}
			if ( ! same( draft.general, saved.general ) ) {
				await send( saveGeneral, generalPayload( draft.general ) );
			}
			if ( ! same( draft.bruteForce, saved.bruteForce ) ) {
				await send(
					saveLoginLimit,
					bruteForcePayload( draft.bruteForce )
				);
			}
			if ( ! same( draft.recaptcha, saved.recaptcha ) ) {
				// The stored site key goes back as it is and no secret is sent,
				// so the pair stays as stored.
				await send(
					saveRecaptcha,
					recaptchaPayload( {
						...draft.recaptcha,
						siteKey: recaptcha.site_key,
						secretKey: '',
					} )
				);
			}
			if ( ! same( draft.woocommerce, saved.woocommerce ) ) {
				await send(
					saveIntegrations,
					wooCommercePayload( draft.woocommerce )
				);
			}
			if ( ! same( draft.customLogin, saved.customLogin ) ) {
				await send(
					saveCustomLogin,
					customLoginPayload( draft.customLogin )
				);
			}
			if ( sent ) {
				toast.success( __( 'Settings saved' ) );
			}
		} catch ( error ) {
			// Reported by the shared mutation toast; the draft stays to retry. A
			// refused allowlist names its lines in `data.params`, and so does a
			// refused passkey domain or hostname list.
			keepDraft.current = true;
			const params = error?.data?.params;
			setAllowlistRefused( Boolean( params?.allowlist ) );
			setPasskeysRefused( {
				rpIdOverride: Boolean( params?.rp_id_override ),
				allowedHostnames: Boolean( params?.allowed_hostnames ),
			} );
			setRedirectUrlRefused(
				'string' === typeof params?.redirect_url
					? params.redirect_url
					: ''
			);
			if (
				params?.allowlist ||
				params?.rp_id_override ||
				params?.allowed_hostnames ||
				params?.redirect_url
			) {
				focusInvalid();
			}
		} finally {
			setSaving( false );
		}
	};

	// Save changes: straight through, or first past the question — requiring a
	// method of your own role, or moving the passkeys on file. Resolves when the
	// save is over (at once while the question is open).
	const handleSave = () => {
		if ( needsConfirm ) {
			setSaveConfirmOpen( true );
			return Promise.resolve();
		}
		return save();
	};

	// Edits wait for the reads: there is nothing to change before they land.
	const edit = ( change ) => ready && setDraft( change );

	return {
		// The element holding the tab's cards (`LoginSecuritySettings`).
		formRef,
		ready,
		draft,
		// Each section as the server answers it — the rows' titles and allowed
		// policies, the passkey domain default, the roles a reminder can reach,
		// the stored reCAPTCHA key pair, the stored method switches — which the
		// draft does not carry.
		sources: {
			passkeys,
			twoFactor,
			general,
			recaptcha,
			switches: switches.data ?? null,
			customLogin,
		},
		reminders,
		isDirty,
		isValid,
		errors: {
			...errors,
			allowlist: allowlistRefused,
			rpIdOverrideRefused: Boolean( passkeysRefused.rpIdOverride ),
			allowedHostnamesRefused: Boolean(
				passkeysRefused.allowedHostnames
			),
			// The server's sentence for a refused redirect target, or ''.
			redirectUrlRefused,
		},
		isSaving,
		// `method` is `passkeys` or `twoFactor`.
		setEnabled: ( method, enabled ) =>
			edit( ( prev ) => ( {
				...prev,
				[ ENABLED_FIELD[ method ] ]: enabled,
			} ) ),
		// `section` is `passkeys`, `twoFactor`, `general`, `bruteForce`,
		// `recaptcha`, `woocommerce` or `customLogin`.
		updateMethod: ( section, patch ) => {
			if ( 'allowlist' in patch ) {
				setAllowlistRefused( false );
			}
			if ( 'customLogin' === section && 'redirectUrl' in patch ) {
				setRedirectUrlRefused( '' );
			}
			if ( 'rpIdOverride' in patch || 'allowedHostnames' in patch ) {
				setPasskeysRefused( ( prev ) => ( {
					rpIdOverride:
						prev.rpIdOverride && ! ( 'rpIdOverride' in patch ),
					allowedHostnames:
						prev.allowedHostnames &&
						! ( 'allowedHostnames' in patch ),
				} ) );
			}
			edit( ( prev ) => ( {
				...prev,
				[ section ]: { ...prev[ section ], ...patch },
			} ) );
		},
		setRolePolicy: ( method, role, policy ) =>
			edit( ( prev ) => ( {
				...prev,
				[ method ]: {
					...prev[ method ],
					roles: { ...prev[ method ].roles, [ role ]: policy },
				},
			} ) ),
		handleSave,
		saveConfirm: {
			open: saveConfirmOpen,
			// The methods newly required of a role the signed-in user holds.
			ownRoleMethods,
			movesPasskeys: passkeysMove,
			confirm: () => {
				setSaveConfirmOpen( false );
				return save();
			},
			cancel: () => setSaveConfirmOpen( false ),
		},
		handleCancel: () => {
			setAllowlistRefused( false );
			setPasskeysRefused( {} );
			setRedirectUrlRefused( '' );
			if ( ready ) {
				setDraft( saved );
			}
		},
	};
};
