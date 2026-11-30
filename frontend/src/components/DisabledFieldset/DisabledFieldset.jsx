import styles from './styles.module.css';

/**
 * Disables every form control inside `children` via native
 * `fieldset[disabled]` — real semantics, not a `pointer-events` hack, and it
 * covers new controls automatically. `display: contents` keeps it invisible
 * to layout.
 *
 * @param root0          Props.
 * @param root0.disabled Whether to disable the wrapped controls.
 * @param root0.children The controls to gate.
 */
export const DisabledFieldset = ( { disabled, children } ) => (
	<fieldset disabled={ disabled } className={ styles.fieldset }>
		{ children }
	</fieldset>
);
