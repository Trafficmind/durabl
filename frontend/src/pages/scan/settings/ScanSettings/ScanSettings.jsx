import { __ } from 'lib/i18n';

import ErrorBanner from 'components/ErrorBanner';
import { NoData } from 'components/NoData';
import { PageErrorBanner } from 'components/PageErrorBanner';
import { useScanSettingsPage } from './hooks/useScanSettingsPage';
import { restoreDefaultsMessage } from './restoreDefaultsMessage';
import { ChevronLeftIcon, RefreshCcwIcon } from 'assets/icons';
import { ScanTypeGauge } from '../components/ScanTypeGauge';
import { ScanModeCard } from '../components/ScanModeCard';
import { ScanTypeCards } from '../components/ScanTypeCards';
import { ChecksList } from '../components/ChecksList';
import { PerformanceCard } from '../components/PerformanceCard';
import { AdvancedCard } from '../components/AdvancedCard';
import { SettingsSkeleton } from '../components/SettingsSkeleton';
import { ConfirmModal } from 'components/ConfirmModal';
import { PageContainer } from 'components/PageContainer';
import { Button } from 'components/Button';
import { PageHeader } from 'components/PageHeader';
import { PageCard } from 'components/PageCard';
import {
	UnsavedChangesBar,
	UnsavedChangesProvider,
} from 'components/UnsavedChanges';

import styles from '../settings.module.css';

const { adminUrls = {} } = window.durabl ?? {};

// Figma 3997:23462 draws the button's 16px glyph at a 1.3px stroke, on
// RefreshCcwIcon's 20-unit grid.
const CCW_STROKE = ( 1.3 * 20 ) / 16;

const ScanSettingsForm = () => {
	const {
		pageRef,
		settings,
		loading,
		saving,
		locked,
		restoreOpen,
		restoreTurnsOffUploadCheck,
		remoteMonitoringAvailable,
		handleCheckChange,
		handlePresetChange,
		handlePerformanceChange,
		handleAdvancedChange,
		advancedRefusal,
		handleScheduleChange,
		uploadCheck,
		handleRestoreDefaults,
		confirmRestoreDefaults,
		closeRestore,
	} = useScanSettingsPage();

	return (
		<PageContainer ref={ pageRef } direction="column">
			<a className={ styles.headerBack } href={ adminUrls.scan }>
				{ /* Figma: 20px at a 1.3px stroke (24-unit Lucide grid). */ }
				<ChevronLeftIcon size={ 20 } strokeWidth={ 1.56 } />
				<span>{ __( 'Back to Scan' ) }</span>
			</a>
			<PageHeader
				showPeriod={ false }
				title={ __( 'Scan Options and Scheduling' ) }
				subtitle={ __( 'Choose what Durabl scans and when scans run' ) }
				actions={
					<div className={ styles.headerActions }>
						<Button
							variant="secondary"
							icon={
								<RefreshCcwIcon
									size={ 16 }
									strokeWidth={ CCW_STROKE }
								/>
							}
							onClick={ handleRestoreDefaults }
							disabled={ saving || locked }
						>
							{ __( 'Restore defaults' ) }
						</Button>
					</div>
				}
			/>
			<PageErrorBanner />
			{ loading ? (
				<SettingsSkeleton />
			) : ! settings ? (
				/* Why the read failed is the banner's, above; this slot only
				   says there is no form to show, the same way a card that
				   cannot load falls to its empty-state. */
				<NoData label={ __( 'Scan settings are unavailable' ) } />
			) : (
				<>
					{ /* Save failures go to the shared mutation error toast, like every
				     other write in the app. */ }
					{ locked && (
						<ErrorBanner
							variant="warning"
							flush
							message={ __(
								'Scan settings are locked while a scan is in progress, except the upload malware check. Stop the scan to change the others.'
							) }
						/>
					) }
					{ /* The lock is applied per block rather than to the whole
					     form: the upload check in Advanced Scan Options stays
					     editable during a scan (`useScanSettingsPage`). */ }
					<PageContainer direction="column">
						<PageContainer
							direction="row"
							className={ styles.settingsColumns }
						>
							<PageCard
								rounded
								contentClassName={ styles.scanTypeGaugeCard }
							>
								<ScanTypeGauge
									preset={ settings.preset }
									checks={ settings.checks }
								/>
								<PerformanceCard
									performance={ settings.performance }
									onChange={ handlePerformanceChange }
									locked={ locked }
								/>
								<AdvancedCard
									advanced={ settings.advanced }
									onChange={ handleAdvancedChange }
									refusal={ advancedRefusal }
									remoteAvailable={
										remoteMonitoringAvailable
									}
									uploadCheck={ uploadCheck }
									locked={ locked }
								/>
							</PageCard>
							<PageCard
								rounded
								className={ locked ? styles.locked : '' }
								aria-disabled={ locked }
								contentClassName={ styles.mainChecksCard }
							>
								<ScanModeCard
									schedule={ settings.schedule }
									onChange={ handleScheduleChange }
								/>
								<ScanTypeCards
									preset={ settings.preset }
									onPresetChange={ handlePresetChange }
								/>
								<ChecksList
									options={ settings.generalOptions }
									checks={ settings.checks }
									intent={ settings.intent }
									onCheckChange={ handleCheckChange }
								/>
							</PageCard>
						</PageContainer>
					</PageContainer>
				</>
			) }
			<ConfirmModal
				open={ restoreOpen }
				title={ __( 'Confirm Restore Defaults' ) }
				confirmLabel={ __( 'Restore Defaults' ) }
				cancelLabel={ __( 'Cancel' ) }
				confirmVariant="danger"
				busy={ saving }
				onConfirm={ confirmRestoreDefaults }
				onCancel={ closeRestore }
			>
				{ restoreDefaultsMessage( restoreTurnsOffUploadCheck ) }
			</ConfirmModal>
		</PageContainer>
	);
};

export const ScanSettings = () => (
	<UnsavedChangesProvider>
		<ScanSettingsForm />
		<UnsavedChangesBar className={ styles.unsavedBar } />
	</UnsavedChangesProvider>
);
