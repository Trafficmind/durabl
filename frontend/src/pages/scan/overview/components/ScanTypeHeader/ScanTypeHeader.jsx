import { __, sprintf } from 'lib/i18n';
import { token } from 'lib/colors';
import { SITE } from 'lib/durablSite';

import { presetLabel } from 'lib/scanScore';
import { Ring } from 'components/DonutChart';
import { SettingsGearIcon, LifeBuoyIcon } from 'assets/icons';

import styles from '../../../scan.module.css';

const { adminUrls = {} } = window.durabl ?? {};

const HELP_URL = `${ SITE }/vulnerabilities/`;

export const ScanTypeHeader = ( { percent, percentRest, preset } ) => {
	return (
		<div className={ styles.scanTypeHeader }>
			<div className={ styles.scanGauge }>
				<Ring
					items={ [
						{
							key: 'covered',
							color: token( 'bg-accent' ),
							value: percent,
						},
						{
							key: 'rest',
							color: token( 'bg-scan-gauge-track' ),
							value: percentRest,
						},
					] }
					total={ 100 }
					size={ 97 }
					thickness={ 8.7 }
					capsInside
				/>
				<span className={ styles.scanGaugeValue }>
					{ sprintf(
						/* translators: %s: share of the scan checks enabled, e.g. 82.9 */
						__( '%s%%' ),
						percent
					) }
				</span>
			</div>
			<div className={ styles.scanTypeHeaderBody }>
				<h2 className={ styles.scanTypeTitle }>
					{ sprintf(
						/* translators: %s: scan preset label */
						__( 'Scan type: %s' ),
						presetLabel( preset )
					) }
				</h2>
				<div className={ styles.scanTypeLinks }>
					<a
						className={ styles.scanTypeLink }
						href={ adminUrls.scanSettings }
					>
						<SettingsGearIcon size={ 20 } />
						<span>{ __( 'Manage' ) }</span>
					</a>
					<span
						className={ styles.scanTypeLinkDivider }
						aria-hidden="true"
					/>
					<a
						className={ styles.scanTypeLink }
						href={ HELP_URL }
						target="_blank"
						rel="noopener noreferrer"
					>
						<LifeBuoyIcon size={ 20 } />
						<span>{ __( 'Help' ) }</span>
					</a>
				</div>
			</div>
		</div>
	);
};
