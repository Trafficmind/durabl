import { __ } from 'lib/i18n';
import { Dropdown } from 'components/Dropdown';
import {
	BellIcon,
	BellOffIcon,
	ClockIcon,
	EllipsisVerticalIcon,
	FileTextIcon,
} from 'assets/icons';
import styles from '../../../scan.module.css';
import { useIgnoreButton } from './hooks/useIgnoreButton';

const ITEM_ICONS = {
	details: FileTextIcon,
	ignore: BellOffIcon,
	snooze: ClockIcon,
	unignore: BellIcon,
};

const ITEM_STROKE = { details: ( 1.3 * 18 ) / 20 };
const LUCIDE_STROKE = ( 1.3 * 24 ) / 20;

/**
 * Row actions — a kebab (⋮) that opens the ignore menu (Figma 10595:70685). Menu
 * items + state come from useIgnoreButton; this is pure render. Uses the shared
 * Dropdown (Scan is light-DOM, so the fixed menu is fine).
 * @param {Object}   root0
 * @param {Object}   root0.issue
 * @param {Function} [root0.onIgnore]
 * @param {Function} [root0.onUnignore]
 * @param {Array}    [root0.extraItems] Items listed above the ignore ones.
 */
export const IgnoreButton = ( { issue, onIgnore, onUnignore, extraItems } ) => {
	const { loading, items, run } = useIgnoreButton( {
		issue,
		onIgnore,
		onUnignore,
		extraItems,
	} );

	if ( items.length === 0 ) {
		return null;
	}

	return (
		<Dropdown
			align="right"
			fixedMenu
			disabled={ loading }
			menuClassName={ styles.rowMenu }
			trigger={ ( open ) => (
				<button
					type="button"
					className={ styles.rowKebab }
					data-open={ open }
					aria-label={ __( 'Actions' ) }
					aria-haspopup="menu"
					aria-expanded={ open }
					disabled={ loading }
				>
					<EllipsisVerticalIcon size={ 20 } />
				</button>
			) }
		>
			{ ( close ) =>
				items.map( ( item ) => {
					const Icon = ITEM_ICONS[ item.key ];
					return (
						<button
							key={ item.key }
							type="button"
							role="menuitem"
							className={ styles.rowMenuItem }
							onClick={ () => run( close, item.action ) }
						>
							<Icon
								size={ 20 }
								strokeWidth={
									ITEM_STROKE[ item.key ] ?? LUCIDE_STROKE
								}
							/>
							{ item.label }
						</button>
					);
				} )
			}
		</Dropdown>
	);
};
