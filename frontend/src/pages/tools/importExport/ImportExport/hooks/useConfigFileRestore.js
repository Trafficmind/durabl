import { useState } from '@wordpress/element';
import { useToast } from 'components/Toast';
import { genericErrorMessage } from 'lib/apiError';
import { __, sprintf } from 'lib/i18n';
import {
	useCheckConfigFileMutation,
	useRestoreConfigFileMutation,
} from '../../hooks/useImportExportApi';

// The server refuses a larger file too (the check's `config_file_too_large`).
const MAX_BYTES = 1048576;

const FILE_NAME = { htaccess: '.htaccess', 'wp-config': 'wp-config.php' };

const IDLE = { phase: 'idle', file: null, token: '', size: 0, exists: true };

// The server's sentence when the answer is one of its errors (it carries a
// `code`); a network failure's own text is never shown.
const serverMessage = ( error ) =>
	'string' === typeof error?.code &&
	'string' === typeof error?.message &&
	error.message
		? error.message
		: genericErrorMessage();

/**
 * One configuration file card's restore flow: idle, checking the chosen file,
 * confirming (the check passed), restoring, idle again.
 *
 * @param {'htaccess'|'wp-config'} kind which file the card replaces
 * @return {{
 *   phase: string,
 *   pending: ?{file: File, token: string, size: number, exists: boolean},
 *   pick: Function,
 *   confirm: Function,
 *   cancel: Function
 * }} `pick( file )` checks a chosen file, `confirm()` replaces the file,
 *    `cancel()` drops the choice and writes nothing; `pending.exists` is false
 *    when the server has no such file and the restore creates it
 */
export const useConfigFileRestore = ( kind ) => {
	const toast = useToast();
	const [ state, setState ] = useState( IDLE );
	const check = useCheckConfigFileMutation();
	const restore = useRestoreConfigFileMutation();

	const pick = async ( file ) => {
		if ( ! file || 'idle' !== state.phase ) {
			return;
		}
		if ( file.size > MAX_BYTES ) {
			toast.error( __( 'The selected file exceeds the 1 MiB limit' ) );
			return;
		}

		setState( { ...IDLE, phase: 'checking' } );
		try {
			const { token, size, exists } = await check.mutateAsync( {
				kind,
				file,
			} );
			setState( {
				phase: 'confirming',
				file,
				token,
				size,
				exists: false !== exists,
			} );
		} catch ( error ) {
			setState( IDLE );
			toast.error( serverMessage( error ) );
		}
	};

	const confirm = async () => {
		if ( 'confirming' !== state.phase ) {
			return;
		}
		const { file, token } = state;

		setState( { ...state, phase: 'restoring' } );
		try {
			await restore.mutateAsync( { kind, file, token } );
			toast.success(
				sprintf(
					/* translators: %s: a file name, `.htaccess` or `wp-config.php`. */
					__( '%s was restored and the site passed the checks' ),
					FILE_NAME[ kind ]
				)
			);
		} catch ( error ) {
			toast.error( serverMessage( error ) );
		}
		setState( IDLE );
	};

	const cancel = () => {
		if ( 'confirming' === state.phase ) {
			setState( IDLE );
		}
	};

	return {
		phase: state.phase,
		pending:
			'confirming' === state.phase || 'restoring' === state.phase
				? {
						file: state.file,
						token: state.token,
						size: state.size,
						exists: state.exists,
				  }
				: null,
		pick,
		confirm,
		cancel,
	};
};
