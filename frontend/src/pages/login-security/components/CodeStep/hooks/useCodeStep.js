import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { useResendCountdown } from './useResendCountdown';

export const CODE_MODE = {
	CODE: 'code',
	BACKUP: 'backup',
};

const CODE_LENGTH = 6;

/**
 * Code entry for one screen: a verification code or, where allowed, a backup code.
 * Only the length is checked here; the server checks the code.
 *
 * @param {Object}   options
 * @param {number}   options.backupLength characters per backup code
 * @param {Function} options.onSubmit     receives the code
 * @param {Function} options.onCodeEdit   clears the previous attempt's server error
 * @param {number}   [options.resendAt]   epoch ms when another email code may be sent
 * @param {string}   [options.error]      the server's answer to the last attempt, which
 *                                        focuses the first box
 */
export const useCodeStep = ( {
	backupLength,
	onSubmit,
	onCodeEdit,
	resendAt = 0,
	error,
} ) => {
	// A code refused — here, or by the server (`error`, the answer to the
	// last attempt) — focuses the first box.
	const { ref: entryRef, focusInvalid } = useFocusFirstInvalid();
	useEffect( () => {
		if ( error ) {
			focusInvalid();
		}
	}, [ error, focusInvalid ] );
	const [ mode, setMode ] = useState( CODE_MODE.CODE );
	const [ code, setCode ] = useState( '' );
	const [ validationError, setValidationError ] = useState( '' );

	const backup = CODE_MODE.BACKUP === mode;
	const resendIn = useResendCountdown( resendAt );
	const length = backup ? backupLength : CODE_LENGTH;

	const handleChange = ( value ) => {
		setCode( value );
		setValidationError( '' );
		onCodeEdit?.();
	};

	const handleToggleMode = () => {
		setMode( backup ? CODE_MODE.CODE : CODE_MODE.BACKUP );
		setCode( '' );
		setValidationError( '' );
		onCodeEdit?.();
	};

	const handleSubmit = ( event ) => {
		event?.preventDefault();

		if ( ! code ) {
			setValidationError(
				backup
					? __( 'Enter a backup code' )
					: __( 'Enter the verification code' )
			);
			focusInvalid();
			return;
		}

		if ( code.length !== length ) {
			setValidationError(
				backup
					? sprintf(
							/* translators: %d: characters per backup code */
							__( 'The backup code must contain %d symbols' ),
							length
					  )
					: sprintf(
							/* translators: %d: digits per verification code */
							__(
								'The verification code must contain %d digits'
							),
							length
					  )
			);
			focusInvalid();
			return;
		}

		onSubmit( code );
	};

	return {
		entryRef,
		mode,
		backup,
		length,
		resendIn,
		validationError,
		handleChange,
		handleToggleMode,
		handleSubmit,
	};
};
