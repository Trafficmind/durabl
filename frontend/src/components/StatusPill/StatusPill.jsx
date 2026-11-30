import classNames from 'classnames';
import styles from './styles.module.css';

export const PillTones = {
	SUCCESS: 'success',
	CAUTION: 'caution',
	CRITICAL: 'critical',
	NEUTRAL: 'neutral',
	ACCENT: 'accent',
};

const TONE_CLASS = {
	[ PillTones.SUCCESS ]: styles.success,
	[ PillTones.CAUTION ]: styles.caution,
	[ PillTones.CRITICAL ]: styles.critical,
	[ PillTones.NEUTRAL ]: styles.neutral,
	[ PillTones.ACCENT ]: styles.accent,
};

/**
 * Rounded status pill (Figma: Active / Pending / Failed / Disabled / Accent):
 * 24px tall, 14px text, a subdued tint by default or a filled ground with white
 * text when `solid`. Neutral (Disabled) has no solid form.
 *
 * @param {Object}  props
 * @param {string}  [props.tone]      one of {@link PillTones} (default neutral)
 * @param {boolean} [props.solid]     filled ground instead of the subdued tint
 * @param {string}  [props.className]
 * @param {Node}    props.children
 */
export const StatusPill = ( {
	tone = PillTones.NEUTRAL,
	solid = false,
	className,
	children,
} ) => (
	<span
		className={ classNames(
			styles.pill,
			TONE_CLASS[ tone ] ?? styles.neutral,
			solid && PillTones.NEUTRAL !== tone && styles.solid,
			className
		) }
	>
		{ children }
	</span>
);
