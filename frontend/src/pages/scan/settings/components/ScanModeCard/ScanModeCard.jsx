import { __ } from 'lib/i18n';

import { Toggle } from 'components/Toggle';
import { Select } from 'components/Select';
import { PageCard } from 'components/PageCard';
import { TruncatedLabel } from 'components/TruncatedLabel';

import {
	clickableRowProps,
	keepWordsUnselected,
	rowClickHandler,
} from '../../../../../lib/rowClick';
import styles from '../../settings.module.css';
import { radioKeyDown } from 'lib/radioKeys';

const SCAN_MODES = [
	{
		value: 'auto',
		title: __( 'Automatic (recommended)' ),
		desc: __(
			'Durabl runs scans automatically using your selected settings'
		),
	},
	{
		value: 'manual',
		title: __( 'Manual' ),
		desc: __( 'Scans run only when you start them' ),
	},
];

const FREQUENCY_OPTIONS = [
	{ value: 'once_daily', label: __( 'Once Daily' ) },
	{ value: 'twice_daily', label: __( 'Twice Daily' ) },
	{ value: 'every_other_day', label: __( 'Every Other Day' ) },
	{ value: 'weekdays', label: __( 'Weekdays' ) },
	{ value: 'weekends', label: __( 'Weekends' ) },
	{ value: 'odd_days_weekends', label: __( 'Odd Days & Weekends' ) },
];

// The server stores an hour as a 12-hour label — 0:00 AM, 1:00 AM … 12:00 PM …
// 11:00 PM (`ScanSchedule::start_times()`) — and accepts only those, so the label
// stays the value while the select shows the hour in the 24-hour form.
const storedStartTime = ( hour ) =>
	`${ 0 === hour || 12 === hour ? hour : hour % 12 }:00 ${
		hour < 12 ? 'AM' : 'PM'
	}`;

// `auto` is the off-peak hour Durabl picked for the site, the value a schedule that was
// never edited carries.
const START_TIME_OPTIONS = [
	{ value: 'auto', label: __( 'Off-peak hours (recommended)' ) },
	...Array.from( { length: 24 }, ( _, hour ) => ( {
		value: storedStartTime( hour ),
		label: `${ String( hour ).padStart( 2, '0' ) }:00`,
	} ) ),
];

export const ScanModeCard = ( { schedule, onChange } ) => {
	const normalized = {
		enabled: schedule?.enabled ?? true,
		mode: schedule?.mode ?? 'auto',
		shortcut: schedule?.shortcut ?? 'once_daily',
		start_time: schedule?.start_time ?? 'auto',
	};

	const update = ( patch ) => onChange( { ...normalized, ...patch } );
	const manual = normalized.mode === 'manual';

	return (
		<PageCard
			surface
			contentClassName={ styles.modeCard }
			title={ __( 'Scan Mode' ) }
			actionsClassName={ styles.modeSchedule }
			actions={
				<div
					className={ `${ styles.modeScheduleRow } ${
						manual ? '' : styles.modeScheduleClickable
					}` }
					{ ...clickableRowProps(
						manual
							? undefined
							: () => update( { enabled: ! normalized.enabled } )
					) }
					role="presentation"
				>
					<span className={ styles.modeScheduleText }>
						{ __( 'Scan Schedule' ) }
					</span>
					{ /* The switch pauses the Automatic schedule. Manual books no scans, so there it
					     reads off and is locked at once; the stored value is kept for Automatic. */ }
					<Toggle
						active={ normalized.enabled && ! manual }
						disabled={ manual }
						disabledLookDelayed={ false }
						onClick={ () =>
							update( { enabled: ! normalized.enabled } )
						}
						label={ __( 'Scan Schedule' ) }
					/>
				</div>
			}
		>
			<div
				className={ styles.modeOptions }
				role="radiogroup"
				aria-label={ __( 'Scan Mode' ) }
			>
				{ SCAN_MODES.map( ( option ) => {
					const inputId = `tm-scan-mode-${ option.value }`;
					return (
						<div
							key={ option.value }
							className={ `${ styles.modeOption } ${
								normalized.mode === option.value
									? ''
									: styles.modeOptionClickable
							}` }
							onClick={ rowClickHandler(
								normalized.mode === option.value
									? undefined
									: () => update( { mode: option.value } )
							) }
							onMouseDown={ keepWordsUnselected }
							role="presentation"
						>
							<div className={ styles.modeOptionMain }>
								<input
									id={ inputId }
									type="radio"
									// A Tab stop of its own: the arrows move
									// between the modes without choosing, Enter
									// chooses as Space does (`lib/radioKeys`).
									name={ inputId }
									className={ styles.modeRadioInput }
									value={ option.value }
									checked={ normalized.mode === option.value }
									onChange={ () =>
										update( { mode: option.value } )
									}
									onKeyDown={ radioKeyDown }
								/>
								<label
									htmlFor={ inputId }
									className={ styles.modeOptionLabel }
								>
									<span className={ styles.modeOptionText }>
										{ option.title }
										<span
											className={ styles.modeOptionDesc }
										>
											{ option.desc }
										</span>
									</span>
								</label>
							</div>
						</div>
					);
				} ) }
			</div>

			{ normalized.enabled && normalized.mode === 'auto' && (
				<div className={ styles.scheduleFields }>
					<div className={ styles.field }>
						<TruncatedLabel
							bare
							className={ styles.fieldLabel }
							text={ __( 'Frequency' ) }
						/>
						<Select
							options={ FREQUENCY_OPTIONS }
							value={ normalized.shortcut }
							onChange={ ( value ) =>
								update( { shortcut: value } )
							}
						/>
					</div>
					<div className={ styles.field }>
						<TruncatedLabel
							bare
							className={ styles.fieldLabel }
							text={ __( 'Start time' ) }
						/>
						<Select
							options={ START_TIME_OPTIONS }
							value={ normalized.start_time }
							onChange={ ( value ) =>
								update( { start_time: value } )
							}
						/>
					</div>
				</div>
			) }
		</PageCard>
	);
};
