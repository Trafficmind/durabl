import classNames from 'classnames';
import { forwardRef } from '@wordpress/element';
import { PageCard } from 'components/PageCard';
import { ConfirmModal } from 'components/ConfirmModal';
import { Toggle } from 'components/Toggle';

import { AdvancedSettings } from '../AdvancedSettings';
import { Note } from 'components/Note';
import { SettingRows } from 'components/SettingRows';
import styles from './styles.module.css';

// The Login Security dialogs' width (Passkeys, 2FA).
const DIALOG_MAX_WIDTH = 422;

/**
 * A switchable section of Login Security → Settings: its on/off switch — in the
 * header, or as the first of its rows when `enable` is given — then its settings
 * rows and its advanced settings, or, while it is off, a note saying how to reach
 * them. Every control edits the tab's draft; Save changes stores it.
 *
 * @param {Object}        props
 * @param {string}        props.title
 * @param {string}        props.subtitle       also the switch's accessible name
 * @param {boolean}       props.enabled
 * @param {boolean}       props.switchUnknown  the draft is not read yet
 * @param {boolean}       props.switchDisabled
 * @param {Function}      props.onToggle
 * @param {boolean}       props.showPolicies   whether the method's settings show
 *                                             (on, or not read yet); false shows
 *                                             `offNote` instead. The name predates
 *                                             the move of role policies to the
 *                                             Sign-in overview
 * @param {Object}        [props.enable]       `{ icon, title, description }` — draws the
 *                                             switch as the first row, with its
 *                                             own title, instead of in the card header
 * @param {string}        [props.offNote]
 * @param {Array<Object>} [props.offRows]      see `SettingRows` — the settings the
 *                                             switch does not gate, kept under
 *                                             `offNote` while it is off
 * @param {Array<Object>} [props.settingsRows] see `SettingRows`
 * @param {string}        [props.advancedId]
 * @param {Array<Object>} [props.advancedRows] see `AdvancedSettings`
 * @param {Object}        [props.offConfirm]   asks before the switch goes off:
 *                                             `useSwitchOffConfirm()`'s `offConfirm`
 *                                             plus `title`, `body` and `confirmLabel`
 * @param {string}        [props.id]           anchor a link can land on (`hooks/useScrollToHash`)
 * @param {string}        [props.className]
 * @param {Object}        ref                  forwarded to the card's root
 */
export const MethodSettingsCard = forwardRef( function MethodSettingsCard(
	{
		id,
		className,
		title,
		subtitle,
		enabled,
		switchUnknown,
		switchDisabled,
		onToggle,
		showPolicies,
		enable,
		offNote,
		offRows,
		settingsRows,
		advancedId,
		advancedRows,
		offConfirm,
	},
	ref
) {
	const toggle = (
		<Toggle
			active={ enabled }
			unknown={ switchUnknown }
			disabled={ switchDisabled }
			onClick={ onToggle }
			label={ enable?.title ?? subtitle }
		/>
	);
	const enableRow = enable && {
		key: 'enable',
		icon: enable.icon,
		title: enable.title,
		description: enable.description,
		align: 'end',
		onClick: switchDisabled ? undefined : onToggle,
		control: toggle,
	};

	return (
		<PageCard
			ref={ ref }
			id={ id }
			className={ className }
			basis="100%"
			flush
			title={ title }
			subtitle={
				// The switch in the header: its subtitle is grey while off.
				<span
					className={ classNames(
						! enable &&
							! ( enabled && ! switchUnknown ) &&
							styles.subtitleOff
					) }
				>
					{ subtitle }
				</span>
			}
			actionsClassName={ styles.switch }
			persistentActions={ enable ? undefined : toggle }
		>
			{ showPolicies ? (
				<>
					{ ( enableRow || settingsRows ) && (
						<SettingRows
							variant="boxed"
							rows={ [
								...( enableRow ? [ enableRow ] : [] ),
								...( settingsRows ?? [] ),
							] }
						/>
					) }
					{ advancedRows && (
						<AdvancedSettings
							id={ advancedId }
							rows={ advancedRows }
						/>
					) }
				</>
			) : (
				<>
					{ /* The note belongs to the switch, so it sits under its
					     description in its row like every other row's note. */ }
					{ enableRow && (
						<SettingRows
							variant="boxed"
							rows={ [
								{
									...enableRow,
									note: offNote && <Note>{ offNote }</Note>,
								},
							] }
						/>
					) }
					{ ! enableRow && offNote && (
						<div className={ styles.offNote }>
							<Note>{ offNote }</Note>
						</div>
					) }
					{ offRows && (
						<SettingRows variant="boxed" rows={ offRows } />
					) }
				</>
			) }
			{ /* Not `destructive`: that appends "cannot be undone", and switching a
		     method off keeps its keys and policies to switch back on. */ }
			{ offConfirm && (
				<ConfirmModal
					open={ offConfirm.open }
					size="lg"
					maxWidth={ DIALOG_MAX_WIDTH }
					confirmVariant="danger"
					title={ offConfirm.title }
					confirmLabel={ offConfirm.confirmLabel }
					onConfirm={ offConfirm.confirm }
					onCancel={ offConfirm.cancel }
				>
					{ offConfirm.body }
				</ConfirmModal>
			) }
		</PageCard>
	);
} );
