import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { ChevronRightIcon } from 'assets/icons';
import styles from './styles.module.css';

/**
 * Shared row-expander chevron — the leading control on an expandable
 * `components/DataTable` row (WAF → Advanced's IP access list, AI Bot
 * Detection → Logs). One 26px box that rotates its chevron 90° and tints its
 * background while open, so a table's expanded rows read the same on every
 * page; each table keeps only its own 26px lead column.
 *
 * The rotation lives on the icon, not the button, so the hover/open background
 * stays a square and doesn't visibly tilt with it.
 *
 * @param {Object}   props
 * @param {boolean}  props.expanded whether the row is currently open
 * @param {Function} props.onClick
 * @param {string}   [props.label]  accessible name (default "Toggle details")
 * @param {string}   [props.size]   'md' (default) | 'lg' — a 20px chevron in a
 *                                  28px box, 4px corners at rest and 8px while
 *                                  open (AI Bot Detection → Logs, Figma
 *                                  12120:376121)
 */
export const ExpandToggle = ( { expanded, onClick, label, size = 'md' } ) => (
	<button
		type="button"
		className={ classNames( styles.toggle, {
			[ styles.open ]: expanded,
			[ styles.lg ]: 'lg' === size,
		} ) }
		onClick={ onClick }
		aria-expanded={ !! expanded }
		aria-label={ label ?? __( 'Toggle details' ) }
	>
		{ 'lg' === size ? (
			<ChevronRightIcon size={ 20 } strokeWidth={ 1.56 } />
		) : (
			<ChevronRightIcon size={ 18 } />
		) }
	</button>
);
