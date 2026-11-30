import { __ } from 'lib/i18n';
import { token } from 'lib/colors';

import {
	ScanStageServerIcon,
	ScanStageFilesIcon,
	ScanStageContentIcon,
	ScanStagePublicIcon,
	ScanStagePasswordIcon,
	ScanStageVulnerabilityIcon,
	ScanStageUsersIcon,
} from 'assets/icons';
import { ScanStageIcon } from '../ScanStageIcon';

import styles from '../../../scan.module.css';

const STAGE_ICONS = {
	server_state: ScanStageServerIcon,
	file_hash: ScanStageFilesIcon,
	database_content: ScanStageContentIcon,
	public_config: ScanStagePublicIcon,
	weak_passwords: ScanStagePasswordIcon,
	outdated_versions: ScanStageVulnerabilityIcon,
	suspicious_admins: ScanStageUsersIcon,
};

// A glyph whose centred box does not read as centred in the circle is moved off
// it: the Accounts and settings figure is solid on the left of its box and the
// gear on its right is mostly hollow.
const STAGE_ICON_CLASSES = {
	suspicious_admins: styles.stageIconUsers,
};

// Badge (run state): whether the stage ran / is running / is queued.
const STAGE_VISUALS = {
	done: {
		badgeBg: token( 'surface-success-subdued-active' ),
		badgeColor: token( 'text-success-deep' ),
		badgeLabel: __( 'Completed' ),
	},
	running: {
		badgeBg: token( 'surface-accent-subdued-active' ),
		badgeColor: token( 'text-accent' ),
		badgeLabel: __( 'Scanning…' ),
	},
	pending: {
		badgeBg: token( 'surface-neutral-low' ),
		badgeColor: token( 'text-secondary-surface' ),
		badgeLabel: __( 'Pending' ),
	},
	disabled: {
		badgeBg: token( 'surface-neutral-low' ),
		badgeColor: token( 'text-secondary-surface' ),
		badgeLabel: __( 'Disabled' ),
	},
};

/**
 * The seven checks of a scan, one row each: the stage icon, its name and
 * description, and where it stands: the Scan type card's list.
 *
 * @param {Object} props
 * @param {Array}  props.stages `useScanTypeCard`'s `stages`
 */
export const ScanStageList = ( { stages } ) => (
	<ul className={ styles.stageList }>
		{ stages.map( ( stage ) => {
			const visual =
				STAGE_VISUALS[ stage.status ] ?? STAGE_VISUALS.pending;

			return (
				<li key={ stage.id } className={ styles.stageRow }>
					<ScanStageIcon
						Icon={ STAGE_ICONS[ stage.id ] }
						iconClassName={ STAGE_ICON_CLASSES[ stage.id ] }
					/>
					<div className={ styles.stageText }>
						<span className={ styles.stageTitle }>
							{ stage.label }
						</span>
						<span className={ styles.stageDesc }>
							{ stage.description }
						</span>
					</div>
					<span
						className={ styles.stageBadge }
						style={ {
							background: visual.badgeBg,
							color: visual.badgeColor,
						} }
					>
						{ visual.badgeLabel }
					</span>
					{ stage.tooltip && (
						<span className={ styles.stageTooltip }>
							{ stage.tooltip }
						</span>
					) }
				</li>
			);
		} ) }
	</ul>
);
