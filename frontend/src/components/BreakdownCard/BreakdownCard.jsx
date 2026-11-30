import { RankedBarList } from 'components/RankedBarList';
import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

/**
 * Ranked-list breakdown card: a title over rows of `[icon? + label + value]`
 * each with a proportional progress bar. Reused across dimensions (Countries,
 * Data centers, Hosts, …). Shows a "No data" block when there are no items.
 *
 * @param {Object}  props
 * @param {string}  props.title       card heading
 * @param {Node}    [props.icon]      brand/logo icon rendered before the title
 * @param {Array}   props.items       `{ label, value, valueText?, icon? }[]`
 * @param {boolean} [props.spread]    stretch + space-between the item rows to
 *                                    fill the card height (fixed-height grids)
 * @param {boolean} [props.nested]    outlined rather than raised, for a card
 *                                    inside another card (see PageCard)
 * @param           props.className
 * @param           props.unavailable
 */
export const BreakdownCard = ( {
	title,
	icon,
	items = [],
	spread = false,
	nested = false,
	className,
	unavailable,
} ) => (
	<PageCard
		contentClassName={ styles.body }
		className={ className }
		nested={ nested }
	>
		{ /* Not PageCard's title slot: this heading is 16px/500 and may carry a
		     leading icon, where the slot renders 18px/600 over a subtitle. */ }
		<div className={ styles.header }>
			{ icon && <span className={ styles.icon }>{ icon }</span> }
			<h3 className={ styles.title }>{ title }</h3>
		</div>
		<RankedBarList
			items={ items }
			spread={ spread }
			unavailable={ unavailable }
		/>
	</PageCard>
);
