import classNames from 'classnames';
import { Badge, BadgeTones } from 'components/Badge';
import { IconTile } from 'components/IconTile';
import { clickableRowProps } from '../../../../lib/rowClick';
import styles from './styles.module.css';

// A row's `badgeTone` names one of Badge's own tones.
const BADGE_TONE = {
	accent: BadgeTones.ACCENT,
	caution: BadgeTones.CAUTION,
};

/**
 * The Settings design's switch list (Privacy and data, Site hardening): each row
 * an icon in a 40px bordered tile, the name with an optional badge, the
 * description in the design's 888px column, and the row's switch on the right.
 *
 * A row is `{ key, Icon, title, description, control, badge?, badgeTone?,
 * onClick?, muted? }`; `badgeTone` is `caution` (default) or `accent`; `onClick`,
 * given while the switch can be used, makes the whole row its click target and
 * fills it on hover, clicks on the row's own controls left to them; `muted`
 * fades the row's icon and text for a row whose switch is inapplicable (its
 * group is off) — the control keeps its own disabled look.
 *
 * @param {Object}        props
 * @param {Array<Object>} props.rows
 * @param {boolean}       [props.ruledEnd] the last row keeps its rule and 16px
 *                                         under it, for content that follows
 * @param {boolean}       [props.edges]    the list fills a card with no header:
 *                                         the first and last rows' hover takes
 *                                         the card's rounded corners
 * @param {boolean}       [props.stack]    on a narrow screen a row's control goes
 *                                         under its text instead of beside it,
 *                                         for a control wider than a switch
 *                                         (Email notifications' parameters)
 */
export const SwitchRows = ( {
	rows,
	ruledEnd = false,
	edges = false,
	stack = false,
} ) => (
	<ul
		className={ classNames(
			styles.rows,
			ruledEnd && styles.ruledEnd,
			edges && styles.edges,
			stack && styles.stack
		) }
	>
		{ rows.map( ( { key, Icon, title, description, control, ...row } ) => (
			// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions -- the row's switch is its keyboard route
			<li
				key={ key }
				className={ classNames(
					styles.row,
					row.onClick && styles.interactive,
					row.muted && styles.muted
				) }
				{ ...clickableRowProps( row.onClick ) }
			>
				<div className={ styles.item }>
					<IconTile size="sm" scaleIcon={ false }>
						{ Icon && <Icon size={ 20 } strokeWidth={ 1.5 } /> }
					</IconTile>
					<div className={ styles.content }>
						<span className={ styles.titleRow }>
							<span className={ styles.title }>{ title }</span>
							{ row.badge && (
								<Badge
									tone={
										BADGE_TONE[ row.badgeTone ?? 'caution' ]
									}
								>
									{ row.badge }
								</Badge>
							) }
						</span>
						<span className={ styles.description }>
							{ description }
						</span>
					</div>
				</div>
				{ control }
			</li>
		) ) }
	</ul>
);
