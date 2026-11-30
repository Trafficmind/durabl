import { __ } from 'lib/i18n';
import { joinSentences } from 'lib/sentences';
import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { Note } from 'components/Note';
import { Select } from 'components/Select';
import { DetectedSourcesPanel } from '../DetectedSourcesPanel';
import { LearningStates } from '../../learning';
import { useLearningModeRow } from './hooks/useLearningModeRow';
import styles from './styles.module.css';

// The one learning row on the page: Start names its reason for being unavailable.
const START_REASON_ID = 'tm-csp-learning-start-reason';

/**
 * CSP learning mode's row at the top of the Content Security Policy card
 * (Settings design, Security headers board): what the session is doing, its
 * controls, and the "Detected sources" panel Review sources opens. Pure
 * render: the logic is `useLearningModeRow`.
 *
 * @param {Object}  props
 * @param {boolean} props.active whether the Security headers tab is open
 */
export const LearningModeRow = ( { active } ) => {
	const row = useLearningModeRow( { active } );
	const choosing =
		LearningStates.IDLE === row.state ||
		LearningStates.UNKNOWN === row.state;
	const reviewable =
		LearningStates.RUNNING === row.state ||
		LearningStates.FINISHED === row.state;

	return (
		<div className={ styles.lead }>
			<div className={ styles.row }>
				<div className={ styles.name }>
					<span className={ styles.label }>
						{ __( 'Learning mode' ) }
					</span>
					<span className={ styles.description }>
						{ row.description }
					</span>
					{ row.startReason && (
						<span
							id={ START_REASON_ID }
							className={ styles.reason }
						>
							{ row.startReason }
						</span>
					) }
				</div>
				<div ref={ row.actionsRef } className={ styles.actions }>
					{ choosing && (
						<>
							<Select
								className={ styles.duration }
								options={ row.durations }
								value={ row.days }
								onChange={ row.setDays }
								placeholder={ __( 'Choose a period' ) }
								ariaLabel={ __( 'Learning mode duration' ) }
								size="lg"
								align="right"
								disabled={
									LearningStates.IDLE !== row.state ||
									row.busy
								}
							/>
							<Button
								size="lg"
								disabled={ ! row.canStart }
								loading={ row.starting }
								describedBy={
									row.startReason
										? START_REASON_ID
										: undefined
								}
								onClick={ row.onStart }
							>
								{ __( 'Start' ) }
							</Button>
						</>
					) }
					{ reviewable && (
						<Button
							size="lg"
							disabled={ row.busy }
							onClick={ row.onReview }
						>
							{ __( 'Review sources' ) }
						</Button>
					) }
					{ LearningStates.RUNNING === row.state && (
						<Button
							variant="secondary"
							size="lg"
							disabled={ row.busy }
							loading={ row.stopping }
							onClick={ row.onStop }
						>
							{ __( 'Stop' ) }
						</Button>
					) }
					{ LearningStates.FINISHED === row.state && (
						<Button
							variant="secondary"
							size="lg"
							disabled={ row.busy }
							loading={ row.ending }
							onClick={ row.onDone }
						>
							{ __( 'Done' ) }
						</Button>
					) }
				</div>
			</div>
			{ row.nothingCollected && (
				<Note tone="caution" fill className={ styles.note }>
					{ row.nothingCollected }
				</Note>
			) }
			{ row.unreachable && (
				<Note tone="caution" fill className={ styles.note }>
					{ joinSentences(
						__(
							'Browsers cannot reach the report address on this site, so no sources are collected'
						),
						__( 'Check that the REST API is open to visitors' )
					) }
				</Note>
			) }
			<ConfirmModal
				open={ 'start' === row.confirming }
				title={ __( 'Start learning mode?' ) }
				confirmLabel={ __( 'Start' ) }
				busy={ row.starting }
				onConfirm={ row.onConfirmStart }
				onCancel={ row.onCancelConfirm }
			>
				{ joinSentences(
					__(
						'Until learning ends, source directives are reported and not enforced'
					),
					/* translators: frame-ancestors, sandbox and upgrade-insecure-requests are CSP directives; keep them verbatim. */
					__(
						'frame-ancestors, sandbox and upgrade-insecure-requests stay enforced'
					)
				) }
			</ConfirmModal>
			<ConfirmModal
				open={ 'done' === row.confirming }
				title={ __( 'End this review?' ) }
				confirmLabel={ __( 'Done' ) }
				busy={ row.ending }
				onConfirm={ row.onConfirmDone }
				onCancel={ row.onCancelConfirm }
			>
				{ row.doneQuestion }
			</ConfirmModal>
			<DetectedSourcesPanel
				open={ row.reviewing }
				active={ active }
				onClose={ row.onCloseReview }
			/>
		</div>
	);
};
