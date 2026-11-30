import classNames from 'classnames';
import { ChevronDownIcon, ChevronRightIcon } from 'assets/icons';
import { boardStroke } from '../../lib/iconStroke';
import s from './styles.module.css';

/**
 * The expand control that leads a Live Traffic or Audit Log row: a 28px box
 * with a 20px chevron that points right while the row is closed and down while
 * it is open. Not the shared `components/ExpandToggle`, which the Tools boards
 * do not draw: that one is a 26px box whose 18px chevron rotates, with no
 * focus ring of its own.
 *
 * Keep it a `button` with `aria-expanded`: DataTable's `onRowClick` ignores a
 * click on a `button` (`lib/rowClick.js`), and its row-hover rule lights a
 * `button[aria-expanded]`.
 *
 * The chevron is drawn at the boards' 1.3px line, as both tables' `icon-hover`
 * in Figma (10421:176611, 10462:66177).
 *
 * @param {Object}   props
 * @param {boolean}  props.expanded whether the row is open
 * @param {Function} props.onClick  opens or closes the row
 * @param {string}   props.label    accessible name
 */
export const RowExpander = ( { expanded, onClick, label } ) => {
	const Chevron = expanded ? ChevronDownIcon : ChevronRightIcon;
	return (
		<button
			type="button"
			className={ classNames( s.expander, expanded && s.open ) }
			onClick={ onClick }
			aria-expanded={ expanded }
			aria-label={ label }
		>
			<Chevron size={ 20 } strokeWidth={ boardStroke( 20 ) } />
		</button>
	);
};
