import classNames from 'classnames';

import { __, sprintf } from 'lib/i18n';
import { CheckmarkIcon, FilesLucideIcon } from 'assets/icons';

import { useCopyText } from 'hooks/useCopyText';
import { TruncatedLabel } from 'components/TruncatedLabel';
import styles from './styles.module.css';

/**
 * A code field that copies its code: the whole field is the control. On hover
 * it darkens and its glyph turns accent; once clicked the glyph becomes the
 * accent check (Figma "icon-hover").
 *
 * The copy glyph leads the code, where the hidden field has its lock, in a 20px box the
 * check takes over, so the code never moves beside it.
 *
 * The button is named after the code it copies, and the confirmation goes to a
 * polite live region beside it: a screen reader does not reliably announce a
 * change on the control that has focus.
 *
 * @param {Object} props
 * @param {string} props.text the promo code
 */
export const CopyField = ( { text } ) => {
	const { copied, handleCopy } = useCopyText( text );
	const confirmation = __( 'Promo code copied' );

	return (
		<>
			<button
				type="button"
				className={ classNames(
					styles.field,
					styles.code,
					styles.copyField,
					copied && styles.copied
				) }
				onClick={ handleCopy }
				aria-label={ sprintf(
					/* translators: %s: a promo code, e.g. "APX-9K71-M8AS". */
					__( 'Copy promo code %s' ),
					text
				) }
			>
				<span className={ styles.copyGlyph }>
					{ copied ? (
						<span className={ styles.check }>
							{ /* 12px check at the mockup's 1.3px stroke. */ }
							<CheckmarkIcon size={ 12 } strokeWidth={ 2.6 } />
						</span>
					) : (
						<FilesLucideIcon size={ 20 } strokeWidth={ 1.44 } />
					) }
				</span>
				<TruncatedLabel bare className={ styles.text } text={ text } />
			</button>
			<span className={ styles.srOnly } role="status">
				{ copied ? confirmation : '' }
			</span>
		</>
	);
};
