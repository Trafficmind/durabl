import classNames from 'classnames';
import { __ } from 'lib/i18n';
import styles from './styles.module.css';

/**
 * Compact 2-option segmented control (Figma 111:6394) — same visual language
 * as `components/SegmentedTabs`' `sm` variant, but that one is fixed at 242px
 * for page-level tab bars; this is a per-row control sized to its own content.
 *
 * @param {Object}   props
 * @param {boolean}  props.enabled    which segment is selected
 * @param {Function} props.onChange   `(enabled: boolean) => void`
 * @param {boolean}  [props.disabled]
 */
const RuleStatePill = ( { enabled, onChange, disabled } ) => {
	// Selecting the already-active segment is a no-op, not a change — skip the
	// call so clicking a settled "Enabled"/"Disabled" repeatedly can't fire a
	// mutation every time.
	const select = ( value ) => {
		if ( value !== enabled ) {
			onChange( value );
		}
	};

	return (
		<div className={ styles.track }>
			<button
				type="button"
				className={ classNames( styles.tab, {
					[ styles.tabActive ]: ! enabled,
				} ) }
				onClick={ () => select( false ) }
				disabled={ disabled }
				aria-pressed={ ! enabled }
			>
				{ __( 'Disabled' ) }
			</button>
			<button
				type="button"
				className={ classNames( styles.tab, {
					[ styles.tabActive ]: enabled,
				} ) }
				onClick={ () => select( true ) }
				disabled={ disabled }
				aria-pressed={ enabled }
			>
				{ __( 'Enabled' ) }
			</button>
		</div>
	);
};

export default RuleStatePill;
