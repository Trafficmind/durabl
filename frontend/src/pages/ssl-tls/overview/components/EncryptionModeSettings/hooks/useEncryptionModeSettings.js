import { useFeatureGate } from 'hooks/useFeatureGate';
import { FeatureKeys } from 'lib/featureKeys';
import { __ } from 'lib/i18n';
import { loadPlaceholder } from 'lib/loadPlaceholder';
import { useSslSettingsUnderUpsell } from '../../../../hooks/useSslSettings';

export const useEncryptionModeSettings = () => {
	const { unlocked } = useFeatureGate( FeatureKeys.SSL_TLS );
	// Writes are premium-only; passing `unlocked` keeps updateSetting a no-op
	// when locked — the page-level DisabledFieldset already stops the click,
	// this is the defense-in-depth backstop.
	const {
		settings,
		updateSetting,
		writesDisabled,
		loading,
		unavailable,
		unknown,
	} = useSslSettingsUnderUpsell( unlocked );

	// Neither a failed load, one still in flight, nor one refused for want of a
	// linked domain may read as "Off (Not Secure)" — `settings` is the same
	// DEFAULT_SETTINGS placeholder in all three (see useSslSettings), and only a
	// confirmed read is the real value.
	const mode = unknown ? undefined : settings.encryption_mode || '';

	const handleModeChange = ( value ) =>
		updateSetting( 'encryption_mode', value );

	return {
		mode,
		handleModeChange,
		disabled: writesDisabled,
		loading,
		unavailable,
		unknown,
		// The failed-read text / "Loading…", or a dash while no domain is linked.
		placeholder:
			loadPlaceholder(
				unavailable,
				loading,
				__( 'The SSL settings could not be loaded for this site' )
			) ?? ( unknown ? '—' : '' ),
	};
};
