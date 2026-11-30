import { __ } from 'lib/i18n';
import { useScrollToHash } from 'hooks/useScrollToHash';

import { useSettingsDraft } from '../../../SettingsDraft';
import { useSwitchOffConfirm } from '../../MethodSettingsCard';
import { xmlrpcOverride } from '../../../forms/xmlrpcOverride';
import { TWO_FACTOR_SETTINGS_ANCHOR } from '../anchor';

const { adminUrls = {} } = window.durabl ?? {};

const XMLRPC = { SKIPPED: 'skipped', REQUIRED: 'required' };

const XMLRPC_OPTIONS = [
	{ value: XMLRPC.SKIPPED, label: __( 'Skipped' ) },
	{ value: XMLRPC.REQUIRED, label: __( 'Required' ) },
];

export const useTwoFactorSettingsCard = () => {
	const { ready, draft, sources, isSaving, setEnabled, updateMethod } =
		useSettingsDraft();
	// `#two-factor` lands on the card once the draft is read.
	const landing = useScrollToHash( TWO_FACTOR_SETTINGS_ANCHOR, ready, {
		focus: true,
	} );

	const policy = draft?.twoFactor;
	const enabled = Boolean( draft?.twoFactorEnabled );
	const disabled = ! ready || isSaving;
	const update = ( patch ) => updateMethod( 'twoFactor', patch );
	const { toggle, offConfirm } = useSwitchOffConfirm( enabled, ( on ) =>
		setEnabled( 'twoFactor', on )
	);

	const xmlrpc = policy?.xmlrpcRequires2fa ? XMLRPC.REQUIRED : XMLRPC.SKIPPED;

	return {
		landingRef: landing.ref,
		landed: landing.landed,
		enabled,
		switchUnknown: ! ready,
		switchDisabled: disabled,
		toggleEnabled: toggle,
		offConfirm,
		// Off, the options describe nothing a sign-in uses, so the card says how
		// to reach them instead. Until the draft is read the rows hold their place.
		showPolicies: ! ready || enabled,
		disabled,
		rememberDevice: Boolean( policy?.rememberDevice ),
		toggleRememberDevice: () =>
			ready && update( { rememberDevice: ! policy.rememberDevice } ),
		xmlrpcOptions: XMLRPC_OPTIONS,
		xmlrpc,
		// `{ superseded, href }`: Site hardening turns XML-RPC off entirely.
		xmlrpcOverride: xmlrpcOverride(
			sources?.twoFactor,
			adminUrls.settings
		),
		// `Select` reports a pick of the selected option too; that is no change.
		setXmlrpc: ( value ) =>
			value !== xmlrpc &&
			update( { xmlrpcRequires2fa: XMLRPC.REQUIRED === value } ),
	};
};
