import classNames from 'classnames';

import { __ } from 'lib/i18n';

import { devices } from '../../content';
import { SectionCard } from '../SectionCard';

import styles from './styles.module.css';

/**
 * "Available on every device" — the platforms the app ships for. Each tile
 * opens that platform's ApexGuard download page in a new tab.
 */
export const DeviceDownloads = () => (
	<SectionCard
		title={ __( 'Available on every device' ) }
		subtitle={ __( 'Use your ApexGuard account on supported devices' ) }
		bodyClassName={ styles.row }
	>
		{ devices().map( ( device ) => (
			<a
				key={ device.key }
				className={ classNames(
					styles.tile,
					device.low && styles.low
				) }
				href={ device.url }
				target="_blank"
				rel="noopener noreferrer"
			>
				<img
					className={ styles.logo }
					src={ device.logo }
					alt=""
					width={ device.width }
					height={ device.height }
				/>
				<span className={ styles.name }>{ device.name }</span>
			</a>
		) ) }
	</SectionCard>
);
