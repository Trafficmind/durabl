import classNames from 'classnames';
import styles from './styles.module.css';

const TONES = {
	primary: styles.primary,
	secondary: styles.secondary,
	disabled: styles.disabled,
	success: styles.success,
};

/**
 * The bordered square an icon sits in, beside a title and a description
 * (Login Security's option cards, lists, stats and settings rows). Decorative:
 * the text beside it says what it is, so it is hidden from assistive tech.
 *
 * @param {Object}  props
 * @param {Node}    props.children    the icon: 24px in `md`, 20px in `sm`
 * @param {string}  [props.tone]      `primary` (default) | `secondary` | `disabled` — the icon's colour;
 *                                    `success` also tints the ground and drops the
 *                                    border (the "2FA is enabled" dialog)
 * @param {string}  [props.size]      `md` (default, 48px) | `sm` (40px with 4px of
 *                                    padding; an icon drawn larger is scaled to 20px —
 *                                    Login Security's settings rows)
 * @param {boolean} [props.scaleIcon] `false` with `sm`: the 40px tile round the icon as
 *                                    drawn, with its own size and stroke and no
 *                                    padding (Settings' switch rows, Origin
 *                                    protection's precautions); ignored with `md`
 * @param {boolean} [props.rounded]   12px corners (Radius/x3) in place of 8px — the 2FA
 *                                    tab's cards
 * @param {string}  [props.className] the caller's own rule (CDN's host cards, the
 *                                    ruled setting rows' 40px tile)
 */
export const IconTile = ( {
	children,
	tone = 'primary',
	size = 'md',
	scaleIcon = true,
	rounded = false,
	className,
} ) => (
	<span
		className={ classNames(
			styles.tile,
			TONES[ tone ] ?? styles.primary,
			'sm' === size && ( scaleIcon ? styles.sm : styles.smUnscaled ),
			rounded && styles.rounded,
			className
		) }
		aria-hidden="true"
	>
		{ children }
	</span>
);
