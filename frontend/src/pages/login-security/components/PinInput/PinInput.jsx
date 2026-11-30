import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';
import { FieldBubble } from 'components/FieldBubble';
import { usePinInput } from './hooks/usePinInput';
import styles from './styles.module.css';

/**
 * @param {Object}   props
 * @param {number}   [props.length]       boxes (default 6)
 * @param {number}   [props.groupSize]    a gap after every N boxes (0 = none)
 * @param {boolean}  [props.allowLetters] letters as well as digits (backup codes)
 * @param {Function} props.onChange       receives the joined value
 * @param {string}   [props.error]        message under the boxes; marks them invalid
 *                                        and describes each box
 * @param {string}   [props.errorBubble]  `stack` or `above`: the message in a
 *                                        `FieldBubble` under or over the boxes,
 *                                        floating, instead of a line under them
 *                                        (Settings' Connect account dialog,
 *                                        the Plans checkout's sign-up, Login
 *                                        Security's code dialog)
 * @param {string}   props.label          accessible name of the group
 * @param {boolean}  [props.disabled]
 */
export const PinInput = ( {
	length = 6,
	groupSize = 0,
	allowLetters = false,
	onChange,
	error,
	errorBubble,
	label,
	disabled = false,
} ) => {
	const {
		values,
		errorId,
		inputMode,
		setRef,
		handleChange,
		handleKeyDown,
		handlePaste,
	} = usePinInput( { length, allowLetters, onChange } );

	return (
		<div className={ styles.wrapper }>
			<div className={ styles.boxes } role="group" aria-label={ label }>
				{ values.map( ( value, index ) => (
					<input
						// eslint-disable-next-line react/no-array-index-key
						key={ index }
						ref={ setRef( index ) }
						type="text"
						className={ classNames(
							styles.box,
							error && styles.invalid,
							groupSize > 0 &&
								index > 0 &&
								0 === index % groupSize &&
								styles.groupStart
						) }
						value={ value }
						inputMode={ inputMode }
						autoComplete={ 0 === index ? 'one-time-code' : 'off' }
						autoCapitalize="off"
						spellCheck={ false }
						maxLength={ length }
						disabled={ disabled }
						// The dialog focuses the first box when it opens; autoFocus when the
						// boxes are replaced (switching to a backup code).
						data-dialog-autofocus={ 0 === index ? '' : undefined }
						// eslint-disable-next-line jsx-a11y/no-autofocus
						autoFocus={ 0 === index }
						aria-invalid={ Boolean( error ) }
						aria-describedby={ error ? errorId : undefined }
						aria-label={ sprintf(
							/* translators: 1: position of the character, 2: number of characters */
							__( 'Character %1$d of %2$d' ),
							index + 1,
							length
						) }
						onChange={ ( event ) => handleChange( index, event ) }
						onKeyDown={ ( event ) => handleKeyDown( index, event ) }
						onPaste={ ( event ) => handlePaste( index, event ) }
						onFocus={ ( event ) => event.target.select() }
					/>
				) ) }
			</div>
			{ error && errorBubble && (
				<FieldBubble
					id={ errorId }
					stack={ 'stack' === errorBubble }
					above={ 'above' === errorBubble }
				>
					{ error }
				</FieldBubble>
			) }
			{ error && ! errorBubble && (
				<span id={ errorId } className={ styles.error } role="alert">
					{ error }
				</span>
			) }
		</div>
	);
};
