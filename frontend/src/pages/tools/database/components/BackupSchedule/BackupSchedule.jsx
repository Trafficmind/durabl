import { __ } from 'lib/i18n';
import { SaveIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { DisabledFieldset } from 'components/DisabledFieldset';
import { Note } from 'components/Note';
import { PageCard } from 'components/PageCard';
import { Select } from 'components/Select';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { boardStroke } from '../../../lib/iconStroke';
import { useBackupSchedule } from './hooks/useBackupSchedule';
import styles from './styles.module.css';

// The board draws the Save icon at 16px with a 1.3px line.
const ICON = 16;

/**
 * Tools → Database's Schedule card (Figma 10479:121450): how often a backup is
 * taken and how many are kept, a note that the backups stay on this server,
 * and Cancel and Save schedule.
 */
export const BackupSchedule = () => {
	const {
		ready,
		draft,
		frequencyOptions,
		dayOptions,
		dayDisabled,
		timeOptions,
		timeDisabled,
		keepOptions,
		setFrequency,
		setDay,
		setTime,
		setKeep,
		canCancel,
		cancel,
		canSave,
		saving,
		handleSave,
	} = useBackupSchedule();

	const fields = [
		{
			id: 'frequency',
			label: __( 'Frequency' ),
			options: frequencyOptions,
			value: draft?.frequency,
			onChange: setFrequency,
		},
		{
			id: 'day',
			label: __( 'Day' ),
			options: dayOptions,
			value: draft?.day,
			onChange: setDay,
			disabled: dayDisabled,
		},
		{
			id: 'time',
			label: __( 'Time' ),
			options: timeOptions,
			value: draft?.time,
			onChange: setTime,
			disabled: timeDisabled,
		},
		{
			id: 'keep',
			label: __( 'Backups to keep' ),
			options: keepOptions,
			value: draft?.keep,
			onChange: setKeep,
		},
	];

	return (
		<PageCard
			title={ __( 'Schedule' ) }
			subtitle={ __(
				'Schedule backups and automatically remove older copies'
			) }
			contentClassName={ styles.content }
		>
			<DisabledFieldset disabled={ ! ready }>
				<div className={ styles.fields }>
					{ fields.map( ( field ) => (
						<div key={ field.id } className={ styles.field }>
							<TruncatedLabel
								bare
								className={ styles.label }
								id={ `tm-schedule-${ field.id }` }
								text={ field.label }
							/>
							<Select
								size="lg"
								options={ field.options }
								value={ field.value }
								onChange={ field.onChange }
								disabled={ ! ready || field.disabled }
								ariaLabelledBy={ `tm-schedule-${ field.id }` }
							/>
						</div>
					) ) }
				</div>
			</DisabledFieldset>
			<Note tone="caution" fill>
				{ __(
					'Backups are stored on this server. Keep an off-site copy in case the server becomes unavailable.'
				) }
			</Note>
			<div className={ styles.footer }>
				<Button
					variant="secondary"
					disabled={ ! canCancel }
					onClick={ cancel }
				>
					{ __( 'Cancel' ) }
				</Button>
				<Button
					icon={
						<SaveIcon
							size={ ICON }
							strokeWidth={ boardStroke( ICON ) }
						/>
					}
					disabled={ ! canSave }
					loading={ saving }
					onClick={ handleSave }
				>
					{ __( 'Save schedule' ) }
				</Button>
			</div>
		</PageCard>
	);
};
