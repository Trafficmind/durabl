import classNames from 'classnames';

import { PageCard } from '../PageCard';

import styles from './styles.module.css';

/**
 * A card whose header is a title, a subtitle and its switch (`children`).
 *
 * @param {Object}  props
 * @param {Node}    props.children                  the switch (or another control)
 * @param {Node}    props.title
 * @param {Node}    [props.subtitle]
 * @param {boolean} [props.active]                  the switch is on: the subtitle reads
 *                                                  as dark as the title (left out while
 *                                                  its value is unknown)
 * @param {string}  [props.align]                   `start` | `center` | `end`
 * @param {string}  [props.basis]                   the card's flex basis
 * @param {string}  [props.className]
 * @param {string}  [props.padding]                 PageCard's `padding`
 * @param {boolean} [props.surface]                 PageCard's `surface`: the bordered,
 *                                                  flat tile of a card inside a card
 * @param {string}  [props.contentClassName]        class of the control's slot
 * @param {string}  [props.containerClassName]      class of the header row
 * @param {string}  [props.titleClassName]          extra class of the title
 * @param {string}  [props.subtitleClassName]       extra class of the subtitle
 * @param {string}  [props.titleContainerClassName] class of the title block
 */
export const PageToggle = ( {
	children,
	title,
	subtitle,
	active = false,
	align = 'start',
	basis = '280px',
	className,
	padding,
	surface,
	contentClassName,
	containerClassName,
	titleClassName,
	subtitleClassName,
	titleContainerClassName,
} ) => {
	return (
		<PageCard
			className={ className }
			padding={ padding }
			surface={ surface }
			title={ title }
			subtitle={ subtitle }
			actions={ children }
			titleClassName={ classNames( styles.title, titleClassName ) }
			subtitleClassName={ classNames(
				styles.subtitle,
				active && styles.subtitleActive,
				subtitleClassName
			) }
			titleContainerClassName={ titleContainerClassName }
			actionsClassName={ contentClassName }
			headClassName={ classNames(
				styles.head,
				styles[ `align-${ align }` ],
				containerClassName
			) }
			basis={ basis }
		/>
	);
};
