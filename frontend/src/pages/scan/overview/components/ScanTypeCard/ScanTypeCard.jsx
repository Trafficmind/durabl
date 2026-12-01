import { ScanStageList } from '../ScanStageList';
import { ScanTypeHeader } from '../ScanTypeHeader';
import { ScanStartAction } from '../ScanStartAction';
import { useScanTypeCard } from './hooks/useScanTypeCard';
import classNames from 'classnames';
import { PageCard } from 'components/PageCard';
import { SCAN_TYPE_ANCHOR } from './anchor';

import styles from '../../../scan.module.css';

/**
 * Scan type: the gauge and preset, Start scan with the last run, and the
 * seven checks. One card on the Vulnerability Scanner and the Dashboard (Figma
 * 11714:152398 / 10356:98106, the same design), so neither page restyles it.
 *
 * @param {Object}   props
 * @param {?Object}  props.scanStatus         `GET /scanner/status`
 * @param {?Object}  props.currentRun         the run shown
 * @param {?Set}     props.runEnabledCheckIds checks in scope for that run
 * @param {string}   props.preset             scan preset
 * @param {?Object}  props.checks             scan option id → enabled
 * @param {Function} props.onScanStarted
 * @param {Function} props.onScanSettled
 * @param {string}   [props.basis]            the card's flex basis
 */
export const ScanTypeCard = ( {
	scanStatus,
	currentRun,
	runEnabledCheckIds,
	preset: derivedPreset,
	checks,
	onScanStarted,
	onScanSettled,
	basis,
} ) => {
	const {
		landing,
		percent,
		percentRest,
		preset,
		stages,
		lastRunLabel,
		scanRunning,
		loading,
		buttonLabel,
		handleStartScan,
	} = useScanTypeCard( {
		scanStatus,
		currentRun,
		runEnabledCheckIds,
		preset: derivedPreset,
		checks,
		onScanStarted,
		onScanSettled,
	} );

	return (
		<PageCard
			id={ SCAN_TYPE_ANCHOR }
			ref={ landing.ref }
			basis={ basis }
			className={ classNames(
				styles.scanTypeLanding,
				landing.landed && styles.scanTypeLanded
			) }
			contentClassName={ styles.scanTypeCard }
		>
			<ScanTypeHeader
				percent={ percent }
				percentRest={ percentRest }
				preset={ preset }
			/>

			<ScanStartAction
				scanRunning={ scanRunning }
				loading={ loading }
				buttonLabel={ buttonLabel }
				lastRunLabel={ lastRunLabel }
				onStart={ handleStartScan }
			/>
			<ScanStageList stages={ stages } />
		</PageCard>
	);
};
