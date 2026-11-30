import classNames from 'classnames';
import { EllipsisVerticalIcon } from 'assets/icons';
import { Dropdown } from 'components/Dropdown';
import styles from './styles.module.css';

/**
 * The ⋮ menu in the header of General's Subscription and Domain cards
 * (Settings design): a 28px trigger and its menu, destructive items in red.
 *
 * @param {Object}  props
 * @param {string}  props.label      accessible name of the trigger and the menu
 * @param {Array}   props.items      `{ key, label, Icon, onClick, danger?, strokeWidth? }`,
 *                                   `strokeWidth` for an icon drawn on a 20-unit grid
 * @param {boolean} [props.disabled] makes the trigger inert
 */
export const CardMenu = ( { label, items, disabled = false } ) => (
	<Dropdown
		fixedMenu
		align="right"
		disabled={ disabled }
		menuClassName={ styles.menu }
		trigger={ ( open ) => (
			<button
				type="button"
				className={ classNames( styles.trigger, open && styles.open ) }
				aria-label={ label }
				aria-haspopup="menu"
				aria-expanded={ open }
				disabled={ disabled }
			>
				<EllipsisVerticalIcon size={ 20 } strokeWidth={ 1.56 } />
			</button>
		) }
	>
		{ ( close ) => (
			<div role="menu" aria-label={ label } className={ styles.items }>
				{ items.map(
					( {
						key,
						label: text,
						Icon,
						onClick,
						danger,
						strokeWidth,
					} ) => (
						<button
							key={ key }
							type="button"
							role="menuitem"
							className={ classNames(
								styles.item,
								danger && styles.danger
							) }
							onClick={ () => {
								close();
								onClick();
							} }
						>
							<span className={ styles.icon } aria-hidden="true">
								<Icon
									size={ 20 }
									strokeWidth={ strokeWidth ?? 1.56 }
								/>
							</span>
							{ text }
						</button>
					)
				) }
			</div>
		) }
	</Dropdown>
);
