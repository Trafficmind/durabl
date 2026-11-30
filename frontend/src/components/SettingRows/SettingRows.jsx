import classNames from 'classnames';
import { Badge, BadgeTones } from 'components/Badge';
import { IconTile } from 'components/IconTile';
// Relative, as `lib/rowClick` below: every test rendering these rows resolves it.
import { TruncatedLabel } from '../TruncatedLabel';
import { keepWordsUnselected, rowClickHandler } from '../../lib/rowClick';
import styles from './styles.module.css';

// A row's `badgeTone` names one of Badge's own tones.
const BADGE_TONE = {
	accent: BadgeTones.ACCENT,
	caution: BadgeTones.CAUTION,
};

const VARIANT = {
	ruled: styles.ruled,
	boxed: styles.boxed,
	padded: styles.padded,
};

const CONTROL_ALIGN = {
	start: styles.controlStart,
	end: styles.controlEnd,
	lead: styles.controlLead,
};

const rowClick = ( row ) =>
	row.disabled ? undefined : rowClickHandler( row.onClick );

/**
 * The leading mark of a row: `leading` as given, else the icon in a 40px tile —
 * a 24px icon in a ruled row, a 20px one in a boxed row. A boxed row always keeps
 * its tile, so the text lines up down the card.
 *
 * @param {Object}  row
 * @param {boolean} boxed
 * @return {Node} the mark, or null for a ruled row with none
 */
const leadingOf = ( row, boxed ) => {
	if ( row.leading ) {
		return row.leading;
	}
	const { Icon } = row;
	const icon = Icon ? (
		<Icon size={ boxed ? 20 : 24 } strokeWidth={ 1.3 } />
	) : (
		row.icon
	);
	if ( ! icon && ! boxed ) {
		return null;
	}

	return (
		<IconTile
			tone={ row.disabled ? 'disabled' : 'primary' }
			// A ruled row keeps its 24px icon: the default tile cut to 40px, out of
			// reach of `sm`'s scaling to 20px.
			size={ boxed ? 'sm' : 'md' }
			className={ boxed ? undefined : styles.ruledTile }
		>
			{ icon }
		</IconTile>
	);
};

/**
 * Rows of settings, one each: a leading mark (an icon in a 40px tile, or
 * another mark such as a checklist's done circle), the setting's name with an
 * optional badge, its description, an optional note under them, and its control
 * on the right. A row grows with its content.
 *
 * Three looks:
 * - `ruled` (default, Tools → Settings): bare rows ruled off from each other,
 *   the 24px icon in a 40px tile, the control in a 160px slot aligned right; a row
 *   without a control has no slot.
 * - `boxed` (Login Security settings, Figma 11292:100733): rows straight in the
 *   card, ruled off from each other, the icon in a 40px tile beside the text
 *   and level with its top, and the control in a 300px column that a field
 *   fills, kept even when empty so the controls line up. `align: 'end'` keeps
 *   a switch at its own width at the right edge, so its text runs on toward
 *   it. `align: 'lead'` sizes the column to its content, for a control that
 *   keeps its 300px and puts a lead (a site address) before it: the column
 *   grows to the left and the text gives way, rather than the lead hanging
 *   over the text. The fields, selects and buttons in the column take the
 *   design's 44px size.
 * - `padded` (Caching → Configuration, Figma 13084:127239): rows straight in a
 *   card with no padding of its own (`PageCard` `padding="none"`), each 16px
 *   all round, the rule between two rows running from edge to edge; the title
 *   and the one-line description 16px on 20px lines, 4px apart, and the
 *   control at its own width at the right, 16px from the text.
 *
 * A row is `{ key, title, description, Icon?, icon?, leading?, badge?,
 * badgeTone?, note?, control?, labelFor?, titleId?, align?, disabled?, active?,
 * spacedTop?, ruledTop?, onClick? }`:
 * a `ruled` or `padded` row's text description stays on one line, cut with an ellipsis,
 * and shows in full in a hover card once the pointer has rested on it for
 * `OPEN_DELAY_MS` (`TruncatedLabel`, selectable);
 * `Icon` is an icon component drawn at the tile's size, `icon` an icon element
 * as given (scaled to 20px in a boxed tile); `leading` replaces the tile;
 * `badgeTone` is `accent` (default) or `caution`;
 * `labelFor` makes the title the `<label>` of a field with that id; `titleId`
 * gives the title an id for a control named by `aria-labelledby`; `align` is
 * `start` | `end` | `lead`; `disabled` greys the row's text and icon out, for a setting
 * that waits on another one (its control is disabled by the caller); `active`
 * darkens the description while the row's switch is on (left out while its
 * value is unknown); `ruledTop` draws a rule above a boxed row that follows
 * something other than a row (reCAPTCHA's Test mode under its chart);
 * `spacedTop` puts 16px rather than 12px above a boxed row
 * (the Brute Force card's selects, as Figma draws them); `onClick` makes the
 * whole row its control's click target (a switch row) and fills it on hover,
 * clicks on the row's own buttons and links left to them.
 *
 * @param {Object}        props
 * @param {Array<Object>} props.rows
 * @param {string}        [props.variant]   `ruled` (default) | `boxed` | `padded`
 * @param {string}        [props.id]        id of the rows' container
 * @param {boolean}       [props.ruleAbove] a `ruled` list's rule over its first
 *                                          row too, the row's hover ground reaching
 *                                          it (Live Traffic's switches under its
 *                                          recording settings)
 * @param {boolean}       [props.continues] a `ruled` list that more of the same
 *                                          box follows: its last row's hover ground
 *                                          keeps square corners instead of the
 *                                          card's (Live Traffic's switches, split
 *                                          around the static file notes)
 */
export const SettingRows = ( {
	rows,
	variant = 'ruled',
	id,
	ruleAbove = false,
	continues = false,
} ) => {
	const boxed = 'boxed' === variant;

	return (
		<div
			id={ id }
			className={ classNames(
				styles.rows,
				VARIANT[ variant ] ?? styles.ruled,
				ruleAbove && styles.ruleAbove,
				continues && styles.continues
			) }
		>
			{ rows.map( ( row ) => {
				const Title = row.labelFor ? 'label' : 'span';
				const tone = row.badgeTone ?? 'accent';
				const leading = leadingOf( row, boxed );
				const body = (
					<div className={ styles.body }>
						<span className={ styles.titleRow }>
							<Title
								id={ row.titleId }
								htmlFor={ row.labelFor }
								className={ styles.title }
							>
								{ row.title }
							</Title>
							{ row.badge && (
								<Badge tone={ BADGE_TONE[ tone ] }>
									{ row.badge }
								</Badge>
							) }
						</span>
						<span
							className={ classNames(
								styles.description,
								row.active &&
									! row.disabled &&
									styles.descriptionActive
							) }
						>
							{ ! boxed && 'string' === typeof row.description ? (
								<TruncatedLabel
									text={ row.description }
									className={ styles.descriptionText }
									interactive
								/>
							) : (
								row.description
							) }
						</span>
						{ row.note && (
							<div className={ styles.note }>{ row.note }</div>
						) }
					</div>
				);
				return (
					<div
						key={ row.key }
						className={ classNames(
							styles.row,
							row.disabled && styles.disabled,
							row.spacedTop && styles.spacedTop,
							row.ruledTop && styles.ruledTop,
							row.onClick && ! row.disabled && styles.interactive
						) }
						onClick={ rowClick( row ) }
						onMouseDown={
							row.onClick && ! row.disabled
								? keepWordsUnselected
								: undefined
						}
						data-switch-row={
							row.onClick && ! row.disabled ? '' : undefined
						}
					>
						{ /* Boxed: the tile and the text as one block, the tile
						     level with the text's top while the block centres
						     against a taller control. */ }
						{ boxed ? (
							<div className={ styles.lead }>
								{ leading }
								{ body }
							</div>
						) : (
							<>
								{ leading }
								{ body }
							</>
						) }
						{ ( boxed || row.control ) && (
							<div
								className={ classNames(
									styles.control,
									CONTROL_ALIGN[ row.align ]
								) }
							>
								{ row.control }
							</div>
						) }
					</div>
				);
			} ) }
		</div>
	);
};
