import classNames from 'classnames';
import infoIcon from 'assets/icons/info.svg';
import styles from './styles.module.css';

/**
 * Info icon with a hover/focus tooltip. Uses a CSS tooltip (no portal) so it
 * stays inside a Shadow-DOM root. Extracted from `InfoToggle` so any "info
 * icon + explanatory text" spot can reuse the same tooltip without a toggle.
 *
 * @param {Object}         props
 * @param {string}         props.tooltip       tooltip body text (plain string — always
 *                                             used for the accessible label)
 * @param {number}         [props.iconSize]    info icon size in px (default 16)
 * @param {Node}           [props.tooltipNode] visual override for the tooltip body —
 *                                             pass this (e.g. with a manual <br/> at a
 *                                             sensible break) when `tooltip` wraps onto
 *                                             two very unevenly-sized lines and leaves a
 *                                             gap on the shorter one; `tooltip` itself
 *                                             stays plain text for the aria-label either way
 * @param {'start'|'end'}  [props.align]       which icon edge the tooltip lines up
 *                                             with: `start` (default) opens rightwards,
 *                                             `end` opens leftwards — for an icon near a
 *                                             container's right edge, where a rightward
 *                                             tooltip would overflow and be clipped
 * @param {'bottom'|'top'} [props.side]        which side of the icon the tooltip opens on:
 *                                             `bottom` (default) or `top`, for an icon
 *                                             whose tooltip would otherwise cover the
 *                                             content right below it
 * @param {boolean}        [props.nowrap]      keep a short tooltip on one line instead of
 *                                             wrapping it at the default 170px
 * @param {boolean}        [props.muted]       paint the icon in Icon/Disabled, for an icon
 *                                             beside muted text
 */
export const InfoTooltip = ( {
	tooltip,
	iconSize = 16,
	tooltipNode,
	align = 'start',
	side = 'bottom',
	nowrap = false,
	muted = false,
} ) => (
	<span
		className={ styles.info }
		tabIndex={ 0 }
		role="img"
		aria-label={ tooltip }
	>
		<span
			className={ classNames( styles.icon, muted && styles.iconMuted ) }
			aria-hidden="true"
			style={ {
				width: iconSize,
				height: iconSize,
				maskImage: `url(${ infoIcon })`,
				WebkitMaskImage: `url(${ infoIcon })`,
			} }
		/>
		<span
			className={ classNames(
				styles.tooltip,
				'end' === align && styles.tooltipEnd,
				'top' === side && styles.tooltipTop,
				nowrap && styles.tooltipNowrap
			) }
			role="tooltip"
		>
			{ tooltipNode ?? tooltip }
		</span>
	</span>
);
