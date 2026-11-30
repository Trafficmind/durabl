import { useFeatureGate } from 'hooks/useFeatureGate';
import { FeatureKeys } from 'lib/featureKeys';
import { __ } from 'lib/i18n';
import { loadPlaceholder } from 'lib/loadPlaceholder';
import { useSslSettingsUnderUpsell } from '../../../../hooks/useSslSettings';

export const useHttpsTlsConnections = () => {
	const { unlocked } = useFeatureGate( FeatureKeys.SSL_TLS );
	const {
		settings,
		updateSetting,
		writesDisabled,
		loading,
		unavailable,
		unknown,
	} = useSslSettingsUnderUpsell( unlocked );

	// Neither a failed load, one still in flight, nor one refused for want of a
	// linked domain may read as a real value — `settings` is the same
	// DEFAULT_SETTINGS placeholder in all three (see useSslSettings), so only a
	// confirmed read may stand in for the actual TLSv1.2 minimum, TLS 1.3 flag
	// or rewrites flag. A domain predating the minimum-TLS-version setting is
	// the one legitimate default (the edge's own TLSv1.2 fallback), which is
	// why that one still falls back once confirmed rather than staying
	// undefined.
	const minTlsVersion = unknown
		? undefined
		: settings.minimum_tls_version || 'TLSv1.2';
	const useTls13 = unknown ? undefined : Boolean( settings.use_tls_v1_3 );
	const automaticHttpsRewrites = unknown
		? undefined
		: Boolean( settings.automatic_https_rewrites );

	const handleToggleTls13 = () =>
		updateSetting( 'use_tls_v1_3', ! settings.use_tls_v1_3 );
	const handleToggleRewrites = () =>
		updateSetting(
			'automatic_https_rewrites',
			! settings.automatic_https_rewrites
		);
	const rowsClickable = ! writesDisabled && ! unknown;

	return {
		minTlsVersion,
		useTls13,
		automaticHttpsRewrites,
		disabled: writesDisabled,
		unknown,
		// The failed-read text / "Loading…", or a dash while no domain is linked.
		placeholder:
			loadPlaceholder(
				unavailable,
				loading,
				__( 'The SSL settings could not be loaded for this site' )
			) ?? ( unknown ? '—' : '' ),
		handleChangeMinTls: ( value ) =>
			updateSetting( 'minimum_tls_version', value ),
		handleToggleTls13,
		handleToggleRewrites,
		tls13RowAction: rowsClickable ? handleToggleTls13 : undefined,
		rewritesRowAction: rowsClickable ? handleToggleRewrites : undefined,
	};
};
