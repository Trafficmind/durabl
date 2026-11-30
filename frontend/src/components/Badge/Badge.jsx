import classNames from 'classnames';
import styles from './styles.module.css';

/**
 * The tones a Badge comes in. The subdued ones (a tinted ground, coloured text)
 * tag a status, action, type or category; the `severity*` ones are the solid
 * grounds of the scanner's severity scale.
 */
export const BadgeTones = {
	SILVER: 'silver',
	SUCCESS: 'success',
	// The Surface iteration's success (the 2FA tab's "Recommended"): its 8% tint
	// under the deeper green text.
	SUCCESS_SURFACE: 'successSurface',
	// The Surface iteration's caution and critical (the SSL/TLS status chips):
	// the tone's Surface low tint under the tone's text colour.
	CAUTION_SURFACE: 'cautionSurface',
	CRITICAL_SURFACE: 'criticalSurface',
	ACCENT: 'accent',
	CAUTION: 'caution',
	CRITICAL: 'critical',
	PINK: 'pink',
	TEAL: 'teal',
	SEVERITY_CRITICAL: 'severityCritical',
	SEVERITY_HIGH: 'severityHigh',
	SEVERITY_MEDIUM: 'severityMedium',
	SEVERITY_LOW: 'severityLow',
};

/**
 * Shared pill-shaped badge base (12px/600 semibold label, 5px/6px top/bottom
 * padding — 26px tall) — used for status/action/type/category tags across
 * the redesigned pages. Colour it with `tone`; `className` stays for layout
 * (and for a colour no tone covers).
 *
 * @param {Object} props
 * @param {string} [props.tone]      one of {@link BadgeTones}; none leaves the base uncoloured
 * @param {string} [props.size]      'md' (default, 26px) | 'sm' (22px: 3px/4px top/bottom,
 *                                   6px sides — the 2FA tab's "Recommended")
 * @param {string} [props.className]
 * @param          props.children
 */
export const Badge = ( { tone, size = 'md', className, children } ) => (
	<span
		className={ classNames(
			styles.badge,
			tone && styles[ tone ],
			'sm' === size && styles.sm,
			className
		) }
	>
		{ children }
	</span>
);
