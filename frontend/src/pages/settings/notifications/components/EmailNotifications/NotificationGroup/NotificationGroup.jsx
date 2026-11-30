import classNames from 'classnames';
import { PageCard } from 'components/PageCard';
import { Toggle } from 'components/Toggle';
import { SwitchRows } from '../../../../components/SwitchRows';
import { EventControls } from './EventControls';
import s from './styles.module.css';

/**
 * One group of the event catalogue as a card (Figma "Durabl Email
 * Notifications"): the group's master switch in the header, one row per event —
 * icon, name, description, inline parameters and the event's own switch. An off
 * group fades its rows and locks their controls, the way the design draws Site.
 * Pure: the view model is the business hook's.
 *
 * @param {Object}  props
 * @param {Object}  props.group     `{ id, title, subtitle, enabled, onToggle, rows }`; a row
 *                                  with a `requirement` is inactive and says what it needs
 * @param {boolean} props.ready     the settings are read; the group's own switch is inert until then
 * @param {Object}  [props.landing] `{ ref, landed }` — the card as a landing target
 *                                  (Getting started's scan report step lands on the scanner group)
 * @param {string}  [props.anchor]  the landing's `id`
 */
export const NotificationGroup = ( { group, ready, landing, anchor } ) => (
	<PageCard
		id={ anchor }
		ref={ landing?.ref }
		tabIndex={ landing ? -1 : undefined }
		className={ classNames(
			s.card,
			landing && s.landingTarget,
			landing?.landed && s.landed
		) }
		title={ group.title }
		subtitle={ group.subtitle }
		persistentActions={
			<Toggle
				active={ group.enabled }
				disabled={ ! ready }
				onClick={ group.onToggle }
				label={ group.title }
			/>
		}
	>
		<SwitchRows
			stack
			rows={ group.rows.map( ( row ) => ( {
				key: row.id,
				Icon: row.Icon,
				title: row.title,
				description: row.description,
				// An event shown inactive names what it needs (`requirement`).
				badge: row.requirement || undefined,
				muted: ! group.enabled || Boolean( row.requirement ),
				onClick: row.disabled ? undefined : row.onToggle,
				control: (
					<div className={ s.rowControl }>
						{ row.controls.length > 0 && (
							<EventControls
								lead={ row.lead }
								controls={ row.controls }
								disabled={ row.disabled }
							/>
						) }
						<Toggle
							active={ row.enabled }
							disabled={ row.disabled }
							disabledLookDelayed={ false }
							onClick={ row.onToggle }
							label={ row.title }
						/>
					</div>
				),
			} ) ) }
		/>
	</PageCard>
);
