import { useFeatureGate } from 'hooks/useFeatureGate';
import { FeatureKeys } from 'lib/featureKeys';
import { useSslSettings } from '../../../../hooks/useSslSettings';

export const useForceHttps = () => {
	const { unlocked } = useFeatureGate( FeatureKeys.SSL_TLS );
	const { settings, updateSetting, writesDisabled, unknown } =
		useSslSettings( unlocked );

	const forceHttps = Boolean( settings.force_https );

	const handleToggle = () => updateSetting( 'force_https', ! forceHttps );

	// `settings` is the DEFAULT_SETTINGS placeholder until a read settles, on a
	// failed one, and while no domain is linked — so `unknown` holds the toggle
	// neutral, since `Boolean( undefined )` would print a confident "off" in the
	// page header.
	return {
		forceHttps,
		unknown,
		handleToggle,
		disabled: writesDisabled,
		rowAction: writesDisabled || unknown ? undefined : handleToggle,
	};
};
