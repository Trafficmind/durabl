import classNames from 'classnames';
import { Dropdown } from 'components/Dropdown';
import { EllipsisVerticalIcon } from 'assets/icons';

import styles from './styles.module.css';

/**
 * Row-level "⋮" menu (Figma: 4px-padded menu, 36px icon + label items) — the
 * trailing actions of a table or list row (Crawl Control's crawlers, Login
 * Security's passkeys). Built on `Dropdown`, so it portals nowhere and works
 * inside a shadow root; `fixedMenu` lets it escape a scrolling container.
 *
 * Each item closes the menu after running its own handler — unless it sets
 * `keepOpen`, for an action whose result is shown in the menu itself (Crawl
 * Control's Copy Agent swapping its icon for a check).
 *
 * @param {Object}  props
 * @param {string}  props.label           accessible name of the ⋮ trigger
 * @param {Array}   props.items           [{ key, label, icon, onClick, keepOpen?, danger? }] —
 *                                        `danger` draws a destructive item in red
 * @param {boolean} [props.disabled]      makes the trigger inert
 * @param {boolean} [props.hug]           the newer menu: sized to its items, without
 *                                        the 153px floor, on 12px corners, 15/16
 *                                        labels 8px from their icon (Tools →
 *                                        Settings' exclusion rules, the rule
 *                                        drawers' condition rows)
 * @param {string}  [props.menuClassName] extra class on the menu, for a design
 *                                        that draws it differently (WAF → Custom Rules)
 * @param {boolean} [props.large]         a 20px ⋮ in the same 28px box (the rule
 *                                        drawers' condition rows, Figma 10595:222124)
 */
export const RowActionsMenu = ( {
	label,
	items,
	disabled = false,
	hug = false,
	menuClassName,
	large = false,
} ) => (
	<Dropdown
		menuClassName={ classNames(
			styles.menu,
			hug && styles.hug,
			menuClassName
		) }
		fixedMenu
		align="right"
		disabled={ disabled }
		trigger={ ( open ) => (
			<button
				type="button"
				className={ classNames(
					styles.trigger,
					large && styles.large,
					open && styles.open
				) }
				aria-label={ label }
				aria-expanded={ open }
				disabled={ disabled }
			>
				<EllipsisVerticalIcon size={ large ? 20 : 18 } />
			</button>
		) }
	>
		{ ( close ) =>
			items.map( ( item ) => (
				<button
					key={ item.key }
					type="button"
					className={ classNames(
						styles.item,
						item.danger && styles.danger
					) }
					onClick={ () => {
						item.onClick();
						if ( ! item.keepOpen ) {
							close();
						}
					} }
				>
					{ item.icon }
					<span>{ item.label }</span>
				</button>
			) )
		}
	</Dropdown>
);
