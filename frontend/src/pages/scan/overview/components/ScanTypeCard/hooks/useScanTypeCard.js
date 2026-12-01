import { __, _n, sprintf } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { computeScanTypePercent } from 'lib/scanScore';
import {
	SCAN_STAGES,
	SCAN_TYPE_CARD_STAGE_IDS,
	SCAN_STATUS,
	SEVERITY_META,
} from '../../../../constants';
import { useScrollToHash } from 'hooks/useScrollToHash';
import { SCAN_TYPE_ANCHOR } from '../anchor';
import { useScanActions } from './useScanActions';

const STAGE_BY_ID = new Map(
	SCAN_STAGES.map( ( stage ) => [ stage.id, stage ] )
);

const rankOf = ( severity ) => SEVERITY_META[ severity ]?.rank ?? -1;

// Badge (run state): the stage ran / is running / is queued.
const badgeStatus = ( { disabled, completed, isRunning } ) => {
	switch ( true ) {
		case disabled:
			return 'disabled';
		case completed:
			return 'done';
		case isRunning:
			return 'running';
		default:
			return 'pending';
	}
};

// Hover tooltip: finding summary, "no issues" once clean, else none.
const stageTooltip = ( worst, completed, count ) => {
	switch ( true ) {
		case Boolean( worst ):
			return sprintf(
				/* translators: 1: number of issues, 2: worst severity label */
				_n(
					'%1$d issue found · worst: %2$s',
					'%1$d issues found · worst: %2$s',
					count
				),
				count,
				SEVERITY_META[ worst ]?.label ?? worst
			);
		case completed:
			return __( 'No issues found' );
		default:
			return null;
	}
};

/**
 * Business hook for the consolidated ScanTypeCard (Figma 115:6155): the
 * gauge/preset (existing), the Start/Stop button (delegated to
 * useScanActions), the last-run date, and the 7-stage step list with each
 * stage's live status.
 *
 * @param {Object}   root0
 * @param {?Object}  root0.scanStatus
 * @param {?Object}  root0.currentRun
 * @param {?Set}     root0.runEnabledCheckIds Checks in scope for the shown run.
 * @param {string}   root0.preset
 * @param {?Object}  root0.checks
 * @param {Function} [root0.onScanStarted]
 * @param {Function} [root0.onScanSettled]
 */
export const useScanTypeCard = ( {
	scanStatus,
	currentRun,
	runEnabledCheckIds,
	preset,
	checks,
	onScanStarted,
	onScanSettled,
} ) => {
	const percent = computeScanTypePercent( checks );
	const percentRest = Math.round( ( 100 - percent ) * 10 ) / 10;

	const actions = useScanActions( {
		scanStatus,
		currentRun,
		onScanStarted,
		onScanSettled,
	} );
	const landing = useScrollToHash(
		SCAN_TYPE_ANCHOR,
		undefined !== scanStatus
	);

	const scanRunning = scanStatus?.status === SCAN_STATUS.RUNNING;
	const currentCheckId = scanStatus?.current_check_id ?? null;
	// Persisted snapshot (wp_options): survives reloads, cleared on a new scan —
	// so the result colours/tooltips stay after the scan finishes and when idle.
	const completedCheckIds = new Set( scanStatus?.completed_check_ids ?? [] );
	const checkFindings = scanStatus?.check_findings ?? {};

	const stages = SCAN_TYPE_CARD_STAGE_IDS.map( ( id ) =>
		STAGE_BY_ID.get( id )
	)
		.filter( Boolean )
		.map( ( stage ) => {
			// Only sub-checks that were in scope for the shown run count toward
			// this stage (null while settings load → treat all as in scope).
			const relevant = ( stage.checkIds ?? [ stage.id ] ).filter(
				( id ) => ! runEnabledCheckIds || runEnabledCheckIds.has( id )
			);
			const disabled = relevant.length === 0;

			// Worst severity + total findings across the stage (persisted).
			const worst = relevant.reduce( ( max, id ) => {
				const sev = checkFindings[ id ]?.max_severity;
				if (
					sev &&
					( max === null || rankOf( sev ) > rankOf( max ) )
				) {
					return sev;
				}
				return max;
			}, null );
			const findingCount = relevant.reduce(
				( sum, id ) => sum + ( checkFindings[ id ]?.count ?? 0 ),
				0
			);

			const completed =
				relevant.length > 0 &&
				relevant.every( ( id ) => completedCheckIds.has( id ) );
			// Match currentCheckId against the FULL checkIds (like the duration
			// sum below), not the enabled-filtered `relevant`: hidden companions
			// (file_index, domain_blocklist_confirm) have no settings option so
			// they're absent from `relevant`, and while one runs the stage would
			// otherwise show neither running nor done — a dead gap. Gate on
			// `! disabled` so a fully-disabled stage never lights up for a companion.
			const isRunning =
				scanRunning &&
				! disabled &&
				( stage.checkIds ?? [ stage.id ] ).includes( currentCheckId );

			const status = badgeStatus( { disabled, completed, isRunning } );
			return {
				...stage,
				status,
				tooltip: stageTooltip( worst, completed, findingCount ),
				isCurrent: isRunning,
			};
		} )
		// Unavailable (disabled) stages sink to the bottom so the green progress
		// connectors never run down into a disabled stage; available stages keep
		// their defined order (Array.sort is stable).
		.sort(
			( a, b ) =>
				( a.status === 'disabled' ? 1 : 0 ) -
				( b.status === 'disabled' ? 1 : 0 )
		);

	// A run's times are zone-less UTC (`gmdate()`); the shared timestamp reads
	// them as UTC, where a plain dayjs parse took them for local time.
	const lastRunAt = currentRun?.finished_at ?? currentRun?.started_at ?? null;
	const lastRunLabel = lastRunAt
		? formatDateTimeStamp( lastRunAt, { seconds: false } )
		: null;

	return {
		landing,
		percent,
		percentRest,
		preset,
		stages,
		lastRunLabel,
		...actions,
	};
};
