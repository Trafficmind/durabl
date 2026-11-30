import { useDisabledLook } from './hooks/useDisabledLook';
import { useRestoreFocus } from './hooks/useRestoreFocus';
import styles from './styles.module.css';

/**
 * Pill switch (brand blue when on). Shared across the dashboard and analytics.
 * @param {Object}   props
 * @param {boolean}  props.active                on/off state — ignored while `unknown`
 * @param {boolean}  [props.unknown]             the real value hasn't loaded (still
 *                                               fetching, or the read failed) — renders a
 *                                               neutral, centered-thumb state instead of a
 *                                               plausible on/off so a failed load can't be
 *                                               read as "confirmed off"
 * @param {boolean}  props.disabled              disables interaction; a switch that
 *                                               loses the focus by being disabled (a save
 *                                               in flight) gets it back once enabled again
 * @param {boolean}  [props.disabledLookDelayed] hold the grey look back when the
 *                                               switch becomes disabled (a save in flight);
 *                                               false greys it at once, for a switch a choice
 *                                               on the screen makes inapplicable
 * @param {Function} props.onClick               click handler
 * @param {string}   props.label                 accessible label
 */
export const Toggle = ( {
	active,
	unknown = false,
	disabled,
	disabledLookDelayed = true,
	onClick,
	label,
} ) => {
	const disabledLook = useDisabledLook( disabled, disabledLookDelayed );
	const focusProps = useRestoreFocus( disabled );
	return (
		// ARIA 1.2 forbids `mixed` on `switch` — AT either ignores it or falls back
		// to "off", which is the exact misreading `unknown` exists to prevent.
		// `checkbox` is the one role where `mixed` is valid, so the unknown state
		// borrows it; the on/off states stay a switch.
		<button
			{ ...focusProps }
			type="button"
			role={ unknown ? 'checkbox' : 'switch' }
			aria-checked={ unknown ? 'mixed' : active }
			aria-label={ label }
			className={ `${ styles.toggle } ${
				unknown
					? styles.toggleUnknown
					: active
					? styles.toggleOn
					: styles.toggleOff
			} ${ disabledLook ? styles.toggleDisabled : '' }` }
			disabled={ disabled }
			onClick={ onClick }
		>
			<span
				className={ `${ styles.toggleThumb } ${
					unknown ? styles.toggleThumbUnknown : ''
				}` }
			/>
		</button>
	);
};
