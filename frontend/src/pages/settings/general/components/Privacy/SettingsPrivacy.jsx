import classNames from 'classnames';
import { __ } from 'lib/i18n';
import {
	DatabaseIcon,
	FileSearchIcon,
	FileTextIcon,
	KeyRoundIcon,
	ModuleGlobeIcon,
	MonitorCheckIcon,
	ScanTextIcon,
	TimerIcon,
} from 'assets/icons';
import { PageCard } from 'components/PageCard';
import { Toggle } from 'components/Toggle';
import { PRIVACY_SECTION_ID } from '../../../sections';
import { SwitchRows } from '../../../components/SwitchRows';
import { ResetSettingsCard } from '../ResetSettingsCard';
import { useCustomerAgreements } from './hooks/useCustomerAgreements';
import styles from './styles.module.css';

const ICONS = {
	geo_ip: ModuleGlobeIcon,
	log_sharing: FileTextIcon,
	vulnerability_scan: DatabaseIcon,
	metric_status: MonitorCheckIcon,
	file_audit: FileSearchIcon,
	ip_blacklist: MonitorCheckIcon,
	site_reputation: ScanTextIcon,
	proxy_detection: MonitorCheckIcon,
	breached_passwords: KeyRoundIcon,
	site_latency: TimerIcon,
};

/**
 * Settings → Privacy and data (Settings design, Figma 11057:272158): one switch
 * per consent, then the reset at the foot of the same card. A failed read is
 * the page banner's to report; each row's own `unknown` keeps a consent nobody
 * read from rendering as a confirmed "off".
 */
export const SettingsPrivacy = () => {
	const { agreements, landing, handleToggle } = useCustomerAgreements();

	return (
		<PageCard
			id={ PRIVACY_SECTION_ID }
			ref={ landing.ref }
			className={ classNames(
				styles.section,
				landing.landed && styles.landed
			) }
			title={ __( 'Privacy and data' ) }
			subtitle={ __(
				'Manage the data Durabl collects and sends to Trafficmind'
			) }
			subtitleClassName={ styles.subtitle }
		>
			<SwitchRows
				ruledEnd
				rows={ agreements.map( ( agreement ) => ( {
					key: agreement.key,
					Icon: ICONS[ agreement.key ],
					title: agreement.label,
					badge: agreement.badge,
					badgeTone: agreement.badgeTone,
					description: agreement.description,
					onClick: agreement.unknown
						? undefined
						: () =>
								! agreement.disabled &&
								handleToggle( agreement.key ),
					control: (
						<Toggle
							active={ agreement.granted }
							unknown={ agreement.unknown }
							disabled={ agreement.disabled }
							onClick={ () => handleToggle( agreement.key ) }
							label={ agreement.label }
						/>
					),
				} ) ) }
			/>
			<ResetSettingsCard />
		</PageCard>
	);
};
