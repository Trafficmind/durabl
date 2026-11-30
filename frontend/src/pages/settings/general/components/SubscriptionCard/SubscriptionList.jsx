import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';
import { Badge } from 'components/Badge';
import { TruncatedLabel } from 'components/TruncatedLabel';
import styles from './styles.module.css';
import { radioKeyDown } from 'lib/radioKeys';

// A status's tone (`subscriptionStatusView`, or a row's availability) → its badge.
export const TONE_CLASS = {
	on: styles.toneSuccess,
	warn: styles.toneCaution,
	critical: styles.toneCritical,
	off: styles.toneNeutral,
};

/**
 * A list of the account's plans to pick one from (Settings design: the
 * Subscription card with no plan on this site, and the Switch subscription
 * dialog) — a radio per row, the plan, its seats, its end date and its status,
 * and an optional menu per row. A row that cannot take this site cannot be
 * picked.
 *
 * @param {Object}   props
 * @param {string}   props.name         the radio group's name
 * @param {Array}    props.rows         normalized subscription rows
 * @param {string}   props.selectedId   the picked row
 * @param {Function} props.onSelect     ( id ) => void
 * @param {boolean}  [props.disabled]   a write is in flight
 * @param {Function} [props.renderMenu] ( row ) => the row's ⋮ menu
 */
export const SubscriptionList = ( {
	name,
	rows,
	selectedId,
	onSelect,
	disabled = false,
	renderMenu,
} ) => (
	<div
		className={ classNames( styles.list, ! renderMenu && styles.noMenu ) }
		role="radiogroup"
		aria-label={ __( 'Plan' ) }
	>
		<div
			className={ classNames( styles.row, styles.head ) }
			aria-hidden="true"
		>
			<span />
			<span>{ __( 'Plan' ) }</span>
			<span>{ __( 'Seats' ) }</span>
			<span>{ __( 'Expires' ) }</span>
			<span>{ __( 'Status' ) }</span>
			{ renderMenu && <span /> }
		</div>
		{ rows.map( ( row ) => {
			const checked = row.id === selectedId;
			const pickable = ! disabled && row.canSelect;
			return (
				<div
					key={ row.id }
					className={ classNames(
						styles.row,
						styles.item,
						checked && styles.selected,
						pickable && styles.pickable
					) }
					onClick={ ( event ) => {
						if (
							pickable &&
							! checked &&
							event.currentTarget.contains( event.target ) &&
							! event.target.closest( `.${ styles.menuCell }` )
						) {
							onSelect( row.id );
						}
					} }
				>
					<input
						type="radio"
						className={ styles.radio }
						// A Tab stop of its own: the arrows move between the
						// plans without choosing, Enter chooses as Space does
						// (`lib/radioKeys`).
						name={ `${ name }-${ row.id }` }
						id={ `${ name }-${ row.id }` }
						checked={ checked }
						disabled={ disabled || ! row.canSelect }
						onChange={ () => onSelect( row.id ) }
						onKeyDown={ radioKeyDown }
					/>
					<TruncatedLabel
						bare
						as="label"
						className={ styles.plan }
						htmlFor={ `${ name }-${ row.id }` }
						text={ row.plan }
					/>
					<span>
						{ sprintf(
							/* translators: 1: seats in use, 2: seats in the plan */
							__( '%1$d/%2$d used' ),
							row.keysUsed,
							row.quantity
						) }
					</span>
					<span>{ row.trialEndsAt ?? row.paidUntil ?? '—' }</span>
					<span>
						{ row.statusLabel && (
							<Badge
								className={ classNames(
									styles.badge,
									TONE_CLASS[ row.statusTone ] ??
										styles.toneNeutral
								) }
							>
								{ row.statusLabel }
							</Badge>
						) }
					</span>
					{ renderMenu && (
						<span className={ styles.menuCell }>
							{ renderMenu( row ) }
						</span>
					) }
				</div>
			);
		} ) }
	</div>
);
