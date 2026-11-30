import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { ConfirmModal } from 'components/ConfirmModal';
import { PageCard } from 'components/PageCard';
import { DisabledFieldset } from 'components/DisabledFieldset';
import { Note } from 'components/Note';
import { RadioCard } from 'components/RadioCard';
import { NumberInput } from 'components/NumberInput';
import { Select } from 'components/Select';
import { ProgressBar } from 'components/ProgressBar';
import { SettingRows } from 'components/SettingRows';
import { Toggle } from 'components/Toggle';
import {
	BotLucideIcon,
	EyeOffIcon,
	ImageIcon,
	LayoutDashboardIcon,
	LockLucideIcon,
	TimerIcon,
	Trash2Icon,
	UsersRoundIcon,
} from 'assets/icons';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { ExclusionRules } from '../ExclusionRules';
import { StaticProxyNotice } from './StaticProxyNotice';
import {
	ALL_TRAFFIC_ANCHOR,
	MODE_ALL_TRAFFIC,
	MODE_SECURITY_ONLY,
	useLiveTrafficCard,
} from './hooks/useLiveTrafficCard';
import styles from './styles.module.css';

const SWITCH_ICONS = {
	bot: BotLucideIcon,
	image: ImageIcon,
	admin: LayoutDashboardIcon,
	adminAssets: ImageIcon,
	anonymize: EyeOffIcon,
	personal: LockLucideIcon,
	cron: TimerIcon,
	publishers: UsersRoundIcon,
};

// The second of the two static file switches; the static file notes follow it.
const STATIC_ADMIN_SWITCH = 'static_proxy_admin_enabled';

/**
 * One switch of the card as a `SettingRows` row: the whole row flips it.
 *
 * @param {Object} row a `switches` entry of `useLiveTrafficCard`
 * @return {Object} the row
 */
const switchRow = ( row ) => ( {
	key: row.key,
	title: row.title,
	description: row.description,
	active: row.active && ! row.unknown,
	disabled: row.inert,
	onClick: row.onToggle,
	Icon: SWITCH_ICONS[ row.icon ],
	control: (
		<Toggle
			active={ row.active }
			unknown={ row.unknown }
			disabled={ row.inert }
			onClick={ row.onToggle }
			label={ row.title }
		/>
	),
} );

// The board's trash-2 is 14px with a 1.3px stroke; the icon is drawn on a
// 24-unit grid, so the stroke is scaled up to that grid.
const CLEAR_ICON_STROKE = ( 1.3 * 24 ) / 14;

const GroupHead = ( { id, title, subtitle } ) => (
	<div className={ styles.groupHead }>
		<span id={ id } className={ styles.groupTitle }>
			{ title }
		</span>
		<span className={ styles.groupSubtitle }>{ subtitle }</span>
	</div>
);

/**
 * Tools → Settings, Live Traffic (Tools design, Tools-Settings board): what
 * the log records, how much of it is kept, the recording switches and, beside
 * them, the exclusion rules. While the edge records the requests, the logging
 * mode, the switches and the exclusion rules are inert under a note.
 */
export const LiveTrafficCard = () => {
	const {
		options,
		landing,
		recordingOnEdge,
		mode,
		setMode,
		maxRows,
		maxRowsLimits,
		maxRowsInvalid,
		setMaxRows,
		retention,
		retentionOptions,
		setRetention,
		usageText,
		usage,
		confirmingClear,
		clearing,
		clearLog,
		cancelClear,
		confirmClear,
		clearText,
		switches,
		staticProxy,
	} = useLiveTrafficCard();

	const split = switches.findIndex(
		( row ) => STATIC_ADMIN_SWITCH === row.key
	);
	const upToStatic = -1 === split ? switches : switches.slice( 0, split + 1 );
	const afterStatic = -1 === split ? [] : switches.slice( split + 1 );

	// Until the settings have actually been read the card renders its defaults
	// with every control disabled — no swap, so the page doesn't jump on reload.
	// A read that failed stays disabled too: the defaults on screen are not this
	// network's settings, and one Save would write them over it.
	return (
		<DisabledFieldset disabled={ ! options.ready }>
			<PageCard
				title={ __( 'Live Traffic' ) }
				subtitle={ __(
					'Choose what traffic to log, how long to retain it and what to exclude'
				) }
				contentClassName={ styles.content }
			>
				<div className={ styles.panel }>
					{ recordingOnEdge && (
						<Note>
							{ __(
								'Requests are now recorded at the Trafficmind edge, so the logging mode, the exclusion rules and most switches here have no effect. Sign-ins blocked by shared brute-force intelligence are still recorded here. IP anonymization and personal data exclusion still apply to the Audit Log.'
							) }
						</Note>
					) }
					<div className={ styles.top }>
						<DisabledFieldset disabled={ recordingOnEdge }>
							<div className={ styles.group }>
								<GroupHead
									id="tm-lt-mode-title"
									title={ __( 'Logging mode' ) }
									subtitle={ __(
										'Select the requests to include in live traffic logs'
									) }
								/>
								<div
									className={ styles.modes }
									role="radiogroup"
									aria-labelledby="tm-lt-mode-title"
								>
									<div
										id={ ALL_TRAFFIC_ANCHOR }
										ref={ landing.ref }
										className={ classNames(
											styles.landingTarget,
											landing.landed && styles.landed
										) }
									>
										<RadioCard
											name="tm-lt-mode"
											radioStart
											value={ MODE_ALL_TRAFFIC }
											checked={
												mode === MODE_ALL_TRAFFIC
											}
											onChange={ setMode }
											title={ __( 'All traffic' ) }
											description={ __(
												'All incoming requests'
											) }
											disabled={ recordingOnEdge }
										/>
									</div>
									<RadioCard
										name="tm-lt-mode"
										radioStart
										value={ MODE_SECURITY_ONLY }
										checked={ mode === MODE_SECURITY_ONLY }
										onChange={ setMode }
										title={ __(
											'Security-related requests only'
										) }
										description={ __(
											'Sign-ins, blocked requests and alerts'
										) }
										disabled={ recordingOnEdge }
									/>
								</div>
							</div>
						</DisabledFieldset>

						<div className={ styles.group }>
							<GroupHead
								title={ __( 'Log retention' ) }
								subtitle={ __(
									'Set log size and retention limits'
								) }
							/>
							<div className={ styles.retention }>
								<div className={ styles.fields }>
									<div className={ styles.field }>
										<label
											className={ styles.label }
											htmlFor="tm-lt-max-rows"
										>
											{ __( 'Max entries' ) }
										</label>
										<NumberInput
											id="tm-lt-max-rows"
											size="lg"
											value={ maxRows }
											min={ maxRowsLimits.min }
											max={ maxRowsLimits.max }
											invalid={ maxRowsInvalid }
											onChange={ setMaxRows }
										/>
									</div>
									<div className={ styles.field }>
										<span
											id="tm-lt-retention"
											className={ styles.label }
										>
											{ __( 'Retention period' ) }
										</span>
										<Select
											size="lg"
											options={ retentionOptions }
											value={ retention }
											onChange={ setRetention }
											ariaLabelledBy="tm-lt-retention"
										/>
									</div>
								</div>
								<div className={ styles.usage }>
									<div className={ styles.usageRow }>
										<TruncatedLabel
											bare
											className={ styles.usageText }
											text={ usageText }
										/>
										<button
											type="button"
											className={ styles.clear }
											onClick={ clearLog }
										>
											<Trash2Icon
												size={ 14 }
												strokeWidth={
													CLEAR_ICON_STROKE
												}
											/>
											{ __( 'Clear log' ) }
										</button>
									</div>
									<ProgressBar
										value={ usage.value }
										max={ usage.capacity }
									/>
								</div>
							</div>
						</div>
					</div>

					{ /* The static file notes sit right under the two static
					     file switches they are about, so the list is split there. */ }
					<SettingRows
						ruleAbove
						continues={ afterStatic.length > 0 }
						rows={ upToStatic.map( switchRow ) }
					/>

					<StaticProxyNotice { ...staticProxy } />

					{ afterStatic.length > 0 && (
						<SettingRows
							ruleAbove
							rows={ afterStatic.map( switchRow ) }
						/>
					) }
				</div>

				<DisabledFieldset disabled={ recordingOnEdge }>
					<ExclusionRules />
				</DisabledFieldset>
			</PageCard>

			<ConfirmModal
				open={ confirmingClear }
				title={ __( 'Delete all log entries?' ) }
				confirmLabel={ __( 'Delete entries' ) }
				confirmVariant="danger"
				maxWidth={ 532 }
				busy={ clearing }
				onConfirm={ confirmClear }
				onCancel={ cancelClear }
			>
				{ clearText }
			</ConfirmModal>
		</DisabledFieldset>
	);
};
