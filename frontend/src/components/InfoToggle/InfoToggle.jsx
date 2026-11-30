import classNames from 'classnames';

import { InfoTooltip } from 'components/InfoTooltip';
import { Toggle } from 'components/Toggle';
import { clickableRowProps } from '../../lib/rowClick';
import styles from './styles.module.css';

/**
 * Section-header control: an info icon with a hover/focus tooltip, a label
 * and a pill toggle, in that order (Figma). The label is grey while the toggle
 * is off or unknown, dark once it is on. Uses a CSS tooltip (no portal) so it stays inside a
 * Shadow-DOM root. A click on the label flips the toggle too, and lights its
 * hover, unless the toggle is disabled or unknown. Originally built for Visitor Sessions' "Data Collection"
 * control; generalized for any label/tooltip/toggle-label combination.
 *
 * @param {Object}   props
 * @param {boolean}  props.active                toggle on/off state
 * @param {Function} props.onToggle              called with the next boolean state
 * @param {string}   props.label                 visible label next to the icon
 * @param {string}   props.tooltip               tooltip body text (plain string — always
 *                                               used for the accessible label)
 * @param {string}   props.toggleLabel           accessible label for the toggle button
 * @param {number}   [props.iconSize]            info icon size in px (default 20)
 * @param {string}   [props.size]                'md' (default: 14px label) | 'lg' (16/20px label,
 *                                               12px before the toggle — Visitor Sessions'
 *                                               header, Figma 8807:103686)
 * @param {boolean}  [props.disabled]            disables the toggle (e.g. while a save is pending)
 * @param {boolean}  [props.disabledLookDelayed] Toggle's: false greys the switch at
 *                                               once, for one that keeps its position
 *                                               until its save is confirmed
 * @param {boolean}  [props.unknown]             the value has not been read (loading or failed):
 *                                               renders Toggle's neutral state instead of a
 *                                               confident "off" — see components/Toggle
 * @param {Node}     [props.tooltipNode]         visual override for the tooltip body —
 *                                               pass this (e.g. with a manual <br/> at a
 *                                               sensible break) when `tooltip` wraps onto
 *                                               two very unevenly-sized lines and leaves a
 *                                               gap on the shorter one; `tooltip` itself
 *                                               stays plain text for the aria-label either way
 */
export const InfoToggle = ( {
	active,
	onToggle,
	label,
	tooltip,
	toggleLabel,
	iconSize = 20,
	size = 'md',
	disabled = false,
	disabledLookDelayed,
	unknown = false,
	tooltipNode,
} ) => (
	<div
		className={ classNames( styles.wrap, 'lg' === size && styles.lg ) }
		{ ...clickableRowProps(
			disabled || unknown ? undefined : () => onToggle( ! active )
		) }
	>
		<InfoTooltip
			tooltip={ tooltip }
			iconSize={ iconSize }
			tooltipNode={ tooltipNode }
		/>
		<span
			className={ classNames(
				styles.label,
				active && ! unknown && styles.labelActive
			) }
		>
			{ label }
		</span>
		<Toggle
			active={ active }
			unknown={ unknown }
			disabled={ disabled || unknown }
			disabledLookDelayed={ disabledLookDelayed }
			onClick={ () => onToggle( ! active ) }
			label={ toggleLabel }
		/>
	</div>
);
