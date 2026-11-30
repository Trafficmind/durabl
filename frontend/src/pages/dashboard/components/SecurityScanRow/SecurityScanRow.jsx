import { __ } from 'lib/i18n';
import { SecurityTasks } from 'components/SecurityTasks';
import { SECURITY_TASK_DIALOGS } from '../../../scan/overview/securityTaskDialogs';
import { useScanOverview } from '../../../scan/overview/ScanOverview/hooks/useScanOverview';
import { ScanTypeCard } from '../../../scan/overview/components/ScanTypeCard';

import styles from './styles.module.css';

/**
 * The Dashboard's scan row: the scanner's Scan type card beside the Security
 * Tasks block, both
 * driven by the Vulnerability Scanner's own orchestration hook (status and run
 * polling, the advance driver), so the row and the scanner page share one state.
 */
export const SecurityScanRow = () => {
	const {
		scanStatus,
		currentRun,
		preset,
		checks,
		runEnabledCheckIds,
		scanActive,
		handleScanStarted,
		handleScanSettled,
	} = useScanOverview();

	return (
		<div className={ styles.grid }>
			<ScanTypeCard
				scanStatus={ scanStatus }
				currentRun={ currentRun }
				preset={ preset }
				checks={ checks }
				runEnabledCheckIds={ runEnabledCheckIds }
				onScanStarted={ handleScanStarted }
				onScanSettled={ handleScanSettled }
			/>
			<SecurityTasks
				scanActive={ scanActive }
				actionDialogs={ SECURITY_TASK_DIALOGS }
				unavailableText={ __(
					'Security task data is currently unavailable on the dashboard'
				) }
			/>
		</div>
	);
};
