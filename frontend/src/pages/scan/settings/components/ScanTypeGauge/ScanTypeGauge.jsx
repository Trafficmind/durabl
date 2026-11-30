import { __, sprintf } from 'lib/i18n';
import { token } from 'lib/colors';
import { Gauge } from 'components/Gauge';
import styles from '../../settings.module.css';
import { computeScanTypePercent, presetLabel } from 'lib/scanScore';

// Scan Type row (Figma 3997:22980) — the shared `Gauge` at 97px, a solid accent
// arc on the grey ring track, next to the preset heading.
export const ScanTypeGauge = ( { preset, checks } ) => {
	const scanTypePct = computeScanTypePercent( checks );

	return (
		<div className={ styles.gaugeRow }>
			<Gauge
				percent={ scanTypePct }
				size={ 97 }
				stroke={ 8 }
				color={ token( 'bg-accent' ) }
				trackColor={ token( 'bg-scan-gauge-track' ) }
				textColor={ token( 'text-primary' ) }
				fontSize={ 16 }
			/>
			<div className={ styles.gaugeText }>
				<p className={ styles.gaugeTitle }>{ __( 'Scan Type' ) }</p>
				<p className={ styles.gaugeSubtitle }>
					{ preset === 'custom'
						? __( 'Custom selection' )
						: sprintf(
								/* translators: %s: scan preset label */
								__( '%s preset' ),
								presetLabel( preset )
						  ) }
				</p>
			</div>
		</div>
	);
};
