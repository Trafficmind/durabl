import { __ } from 'lib/i18n';

import { useSettingsDraft } from '../../../SettingsDraft';
import { NO_VALUE } from '../../../forms/enrollmentView';
import {
	SIGN_COUNT_OPTIONS,
	SIGN_COUNT_REJECT_ZERO,
} from '../../../forms/passkeysForm';
import { useSwitchOffConfirm } from '../../MethodSettingsCard';
import { usePublicSuffixListUpdate } from './usePublicSuffixListUpdate';

// `rp_id_override_warning`: a saved domain the browser would refuse.
const overrideWarning = ( code ) => {
	if ( 'not_covering' === code ) {
		return __(
			'The saved domain does not cover this site, so the automatic domain is used instead'
		);
	}

	return 'public_suffix' === code
		? __(
				'The saved domain is a public suffix, which browsers refuse as a passkey domain'
		  )
		: '';
};

export const usePasskeysSettingsCard = () => {
	const {
		ready,
		draft,
		sources,
		errors,
		isSaving,
		setEnabled,
		updateMethod,
	} = useSettingsDraft();

	const enabled = Boolean( draft?.passkeysEnabled );
	const disabled = ! ready || isSaving;
	const policy = draft?.passkeys;
	const update = ( patch ) => updateMethod( 'passkeys', patch );
	const { toggle, offConfirm } = useSwitchOffConfirm( enabled, ( on ) =>
		setEnabled( 'passkeys', on )
	);
	const suffixList = usePublicSuffixListUpdate(
		sources.passkeys?.public_suffix_list,
		disabled
	);

	return {
		enabled,
		switchUnknown: ! ready,
		switchDisabled: disabled,
		toggleEnabled: toggle,
		offConfirm,
		// Off, the options describe nothing a sign-in uses, so the card says how
		// to reach them instead. Until the draft is read the rows hold their place.
		showPolicies: ! ready || enabled,
		disabled,
		rpIdOverride: policy?.rpIdOverride ?? '',
		// The domain passkeys are registered to when nothing overrides it.
		rpIdPlaceholder: sources.passkeys?.automatic_rp_id || NO_VALUE,
		rpIdWarning: overrideWarning(
			sources.passkeys?.rp_id_override_warning
		),
		suffixList,
		// Refused by the server on the last save; its toast says why.
		rpIdInvalid: Boolean( errors?.rpIdOverrideRefused ),
		setRpIdOverride: ( value ) => update( { rpIdOverride: value } ),
		allowedHostnames: policy?.allowedHostnames ?? '',
		hostnamesInvalid:
			Boolean( errors?.allowedHostnames ) ||
			Boolean( errors?.allowedHostnamesRefused ),
		// The list is empty while passkeys are on: the card's own check, said at
		// the field. A server refusal's reason stays in its toast.
		hostnamesEmpty: Boolean( errors?.allowedHostnames ),
		setAllowedHostnames: ( value ) => update( { allowedHostnames: value } ),
		signCountOptions: SIGN_COUNT_OPTIONS,
		signCountMode: policy?.signCountMode ?? null,
		// Refuses every authenticator that always reports a counter of 0.
		signCountRejectsZero: SIGN_COUNT_REJECT_ZERO === policy?.signCountMode,
		setSignCountMode: ( value ) =>
			value !== policy?.signCountMode &&
			update( { signCountMode: value } ),
	};
};
