import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { CircleCheckIcon, CopyIcon } from 'assets/icons';
import { useCopyText } from 'hooks/useCopyText';
import styles from './styles.module.css';

/**
 * Icon-only button that copies `text` to the clipboard (CDN → SFTP credentials,
 * the WAF log-snapshot detail). After a successful
 * copy it shows a check for as long as `useCopyText` keeps `copied` set, and
 * its label reads "Copied". The confirmation is also put in a polite live
 * region, because a screen reader does not reliably announce a label change on
 * the control that has focus.
 *
 * @param {Object}          props
 * @param {string|Function} props.text        what the button puts on the clipboard, or a
 *                                            function answering a promise of it
 * @param {string}          [props.label]     accessible label before a copy (default "Copy")
 * @param {number}          [props.size]      icon size in px (default 16)
 * @param {string}          [props.className]
 * @param {Object}          [props.Icon]      the glyph before a copy (default `CopyIcon`)
 * @param {Function}        [props.onError]   told why a copy failed
 */
export const CopyButton = ( {
	text,
	label,
	size = 16,
	className,
	Icon = CopyIcon,
	onError,
} ) => {
	const { copied, handleCopy } = useCopyText( text, onError );
	const copiedLabel = __( 'Copied' );
	const current = copied ? copiedLabel : label ?? __( 'Copy' );

	return (
		<>
			<button
				type="button"
				className={ classNames( styles.copyButton, className ) }
				onClick={ handleCopy }
				aria-label={ current }
				title={ current }
			>
				{ copied ? (
					// The circle is drawn 1.5 in from its 18-unit box, the copy
					// glyph 0.5 in from its 16: cropped to 16 units it is as
					// large as the glyph it replaces, on the same 1px stroke.
					<CircleCheckIcon
						size={ size }
						viewBox="1 1 16 16"
						aria-hidden="true"
					/>
				) : (
					<Icon size={ size } aria-hidden="true" />
				) }
			</button>
			<span className={ styles.srOnly } role="status">
				{ copied ? copiedLabel : '' }
			</span>
		</>
	);
};
