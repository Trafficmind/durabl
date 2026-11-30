import { useScanOverview } from './hooks/useScanOverview';
import { ScannerHeader } from '../components/ScannerHeader';
import { ScanTypeCard } from '../components/ScanTypeCard';
import { SecurityTasks, SecurityTasksVariants } from 'components/SecurityTasks';
import { SECURITY_TASK_DIALOGS } from '../securityTaskDialogs';
import { DomainStatusCard } from '../components/DomainStatusCard';
import { IpStatusCard } from '../components/IpStatusCard';
import { ThreatIntelCard } from '../components/ThreatIntelCard';
import { MalwareScanCard } from '../components/MalwareScanCard';
import { ScanResults } from '../components/ScanResults';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';

import styles from '../../scan.module.css';

export const ScanOverview = () => {
	const {
		statusUnavailable,
		scanStatus,
		currentRun,
		currentRunId,
		noRun,
		runUnavailable,
		preset,
		checks,
		runEnabledCheckIds,
		scanActive,
		handleScanStarted,
		handleScanSettled,
		handleIssueDeleted,
		domainReputation,
		dailyThreatIntel,
		resultsRef,
		handleShowResults,
	} = useScanOverview();
	// Whether the shown run included a check; unknown until settings load.
	const inRun = ( checkId ) =>
		! runEnabledCheckIds || runEnabledCheckIds.has( checkId );

	return (
		<PageContainer direction="column">
			<ScannerHeader />
			<PageErrorBanner />
			{ /* One grid, not two columns: cards in the same row share its height,
			     so Scan Type and Security Tasks line up whatever either one holds. */ }
			<div className={ styles.scanGrid }>
				<ScanTypeCard
					scanStatus={ scanStatus }
					currentRun={ currentRun }
					preset={ preset }
					checks={ checks }
					runEnabledCheckIds={ runEnabledCheckIds }
					scanActive={ scanActive }
					onScanStarted={ handleScanStarted }
					onScanSettled={ handleScanSettled }
				/>
				<SecurityTasks
					variant={ SecurityTasksVariants.SCANNER }
					scanActive={ scanActive }
					onOpenScanResults={ handleShowResults }
					actionDialogs={ SECURITY_TASK_DIALOGS }
				/>
				<div className={ styles.scanGridCell }>
					<MalwareScanCard
						unavailable={ statusUnavailable }
						scanStatus={ scanStatus }
						preset={ preset }
						scanActive={ scanActive }
						currentRunId={ currentRunId }
					/>
				</div>
				<div
					className={ `${ styles.scanGridCell } ${ styles.repRow2 }` }
				>
					<DomainStatusCard
						scanActive={ scanActive }
						currentRunId={ currentRunId }
						isPremium={ domainReputation }
						checkInRun={ inRun( 'spamvertising' ) }
					/>
					<IpStatusCard
						scanActive={ scanActive }
						currentRunId={ currentRunId }
						checkInRun={ inRun( 'spam_check' ) }
						bottom={
							<ThreatIntelCard isPremium={ dailyThreatIntel } />
						}
					/>
				</div>
			</div>
			<ScanResults
				resultsRef={ resultsRef }
				currentRun={ currentRun }
				noRun={ noRun }
				runUnavailable={ runUnavailable }
				onIssueDeleted={ handleIssueDeleted }
				scanActive={ scanActive }
			/>
		</PageContainer>
	);
};
