import { __ } from 'lib/i18n';
import { ConfirmModal } from 'components/ConfirmModal';

const DEFAULT_TITLE = __( 'Failed to parse the expression' );

/**
 * "The expression can't be parsed — discard and go back to the builder?"
 *
 * Shown by a rule editor when the raw expression the user typed can't be
 * mapped back onto the condition builder, so the only ways out are keeping the
 * raw text (Close) or restoring the previous conditions (Discard). The WAF
 * Rate Limiting editor uses the default title. The WAF Custom Rules editor uses
 * it for an expression that does not parse and passes its own for one that
 * parses but uses a field or operator the builder does not offer. The Caching
 * rules editor passes its own.
 *
 * @param {Object}   props
 * @param {boolean}  props.open
 * @param {Function} props.onDiscard restore the previous conditions
 * @param {Function} props.onClose   keep editing the raw expression
 * @param {string}   [props.title]   the editor's own title; a neutral one by default
 */
export const ExpressionParseErrorModal = ( {
	open,
	onDiscard,
	onClose,
	title = DEFAULT_TITLE,
} ) => (
	<ConfirmModal
		open={ open }
		title={ title }
		confirmVariant="danger"
		confirmLabel={ __( 'Discard' ) }
		cancelLabel={ __( 'Close' ) }
		onConfirm={ onDiscard }
		onCancel={ onClose }
	>
		{ __(
			'Do you want to discard changes and revert to the previous conditions?'
		) }
	</ConfirmModal>
);
