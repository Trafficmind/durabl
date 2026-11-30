import { useState } from '@wordpress/element';
import { _n, sprintf } from 'lib/i18n';

import { useSettingsDraft } from '../../../SettingsDraft';
import { GRACE_BOUNDS, notificationRoles } from '../../../forms/generalForm';
import { isResumable, runProgress } from '../../../forms/reminderRun';
import { xmlrpcOverride } from '../../../forms/xmlrpcOverride';

const { adminUrls = {} } = window.durabl ?? {};

// Whether a role is Required by a method whose installation switch is off. Such
// a role is left out of `required_roles`, so without this the card would only
// say that no role is Required.
const requiredButSwitchedOff = ( sources ) =>
	[
		[ sources.passkeys, sources.switches?.passkeys_enabled ],
		[ sources.twoFactor, sources.switches?.two_factor_enabled ],
	].some(
		( [ method, enabled ] ) =>
			false === enabled &&
			( method?.roles ?? [] ).some( ( row ) => 'required' === row.policy )
	);

export const useGeneralSettingsCard = () => {
	const { ready, draft, sources, errors, isSaving, updateMethod, reminders } =
		useSettingsDraft();
	// The run lives in the draft provider, which outlives this card; on return to
	// the tab the fields come back with the role and link it was started with.
	const [ notifyRole, setNotifyRole ] = useState(
		() => reminders.run?.role ?? null
	);
	const [ notifyUrl, setNotifyUrl ] = useState(
		() => reminders.run?.url ?? ''
	);

	const general = draft?.general;
	const disabled = ! ready || isSaving;
	const update = ( patch ) => updateMethod( 'general', patch );
	const toggle = ( field ) => () =>
		ready && update( { [ field ]: ! general[ field ] } );

	// Roles that are Required in what is *stored*: a reminder emails real
	// accounts, so it never follows an unsaved draft.
	const roleOptions = sources.general
		? notificationRoles(
				sources.general.required_roles,
				sources.general.role_titles
		  )
		: [];
	const role = roleOptions.some( ( option ) => option.value === notifyRole )
		? notifyRole
		: null;
	const noRequiredRoles = ready && ! roleOptions.length;

	const { run, sending, limit } = reminders;
	const url = notifyUrl.trim();
	// A stopped run resumes only for the role and link it was started with.
	const resumable = isResumable( run, sending, role, url );
	const progress = runProgress( run );

	return {
		disabled,
		graceBounds: GRACE_BOUNDS,
		gracePeriodDays: general?.gracePeriodDays ?? '',
		graceInvalid: Boolean( errors?.gracePeriodDays ),
		setGracePeriodDays: ( value ) => update( { gracePeriodDays: value } ),
		roleOptions,
		notifyRole: role,
		setNotifyRole,
		notifyUrl,
		setNotifyUrl,
		// Nobody to remind until a role is Required (and saved).
		noRequiredRoles,
		// …or because the method it is Required for is switched off.
		requiredMethodOff: noRequiredRoles && requiredButSwitchedOff( sources ),
		remindDisabled: disabled || noRequiredRoles,
		canNotify: ready && null !== role && ! sending,
		isNotifying: sending,
		// `{ done, total }` while a run is sending, `null` otherwise.
		notifyProgress: sending ? progress : null,
		// `{ done, total }` for a run that stopped part way, `null` otherwise.
		notifyStopped: resumable ? progress : null,
		notifyResumable: resumable,
		// Sends now — a reminder is an action, not part of the draft.
		handleNotify: () => ready && role && reminders.send( role, url ),
		limitConfirm: null !== limit,
		// The question's sentence, with the count the server reported when it
		// carried one.
		limitPending:
			null !== limit && Number.isInteger( limit.pending )
				? sprintf(
						/* translators: %d: number of users that would be emailed */
						_n(
							'%d user in this role still needs to set up a sign-in method and will be emailed. Reminders are sent in batches; keep this page open until sending finishes.',
							'%d users in this role still need to set up a sign-in method and will be emailed. Reminders are sent in batches; keep this page open until sending finishes.',
							limit.pending
						),
						limit.pending
				  )
				: null,
		confirmNotifyAll: reminders.confirmAll,
		dismissNotifyAll: reminders.dismissLimit,
		allowlist: general?.allowlist ?? '',
		allowlistInvalid: Boolean( errors?.allowlist ),
		setAllowlist: ( value ) => update( { allowlist: value } ),
		xmlrpcAuthDisabled: Boolean( general?.xmlrpcAuthDisabled ),
		toggleXmlrpcAuthDisabled: toggle( 'xmlrpcAuthDisabled' ),
		// `{ superseded, href }`: Site hardening turns XML-RPC off entirely.
		xmlrpcOverride: xmlrpcOverride( sources.general, adminUrls.settings ),
		newDeviceAlert: Boolean( general?.newDeviceAlert ),
		toggleNewDeviceAlert: toggle( 'newDeviceAlert' ),
		// Decides the menu entry wherever the page holds only the personal tabs:
		// a subsite screen, or a single-site account without `manage_options`
		// (`LoginSecurityMenu::shown_here()`). Stored by `/login-limit`, which is
		// why it sits in the Brute Force section.
		alwaysShowMenu: Boolean( draft?.bruteForce?.alwaysShowLoginSecurity ),
		toggleAlwaysShowMenu: () =>
			ready &&
			updateMethod( 'bruteForce', {
				alwaysShowLoginSecurity:
					! draft.bruteForce.alwaysShowLoginSecurity,
			} ),
		lastLoginColumn: Boolean( general?.lastLoginColumn ),
		toggleLastLoginColumn: toggle( 'lastLoginColumn' ),
		// With no setup period, a user who owes 2FA is held at their next sign-in.
		graceZero:
			ready &&
			! errors?.gracePeriodDays &&
			0 === Number( general.gracePeriodDays ),
	};
};
