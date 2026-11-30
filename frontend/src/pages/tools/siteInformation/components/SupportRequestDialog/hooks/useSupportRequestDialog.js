import { useState } from '@wordpress/element';
import { errorMessage } from 'lib/apiError';
import { __ } from 'lib/i18n';
import { toastBus } from 'lib/toastBus';
import { downloadReportPdf } from '../../../downloadReportPdf';
import {
	currentUserEmail,
	messageError,
	replyToError,
	supportFailure,
} from '../../../supportRequest';
import { useSendSupportRequestMutation } from '../../../hooks/useSiteInformationApi';

const SENT_TEXT = __( 'Your request was sent to Durabl support.' );

/**
 * Business hook for the support request dialog: the fields, their validation,
 * the confirmation and the send. The dialog is mounted only while open, so its
 * state starts fresh each time. `close` is the guarded close for Escape, the
 * backdrop, Cancel and the close button: it does nothing while a request is
 * pending, so the outcome is never lost with an unmounted dialog.
 *
 * @param {Object}   props
 * @param {Function} props.onClose closes the dialog
 */
export const useSupportRequestDialog = ( { onClose } ) => {
	const [ message, setMessage ] = useState( '' );
	const [ replyTo, setReplyTo ] = useState( currentUserEmail );
	const [ confirmed, setConfirmed ] = useState( false );
	// A field is judged once it has been left, not while it is first typed.
	const [ touched, setTouched ] = useState( {} );
	const sender = useSendSupportRequestMutation();

	const invalidMessage = messageError( message );
	const invalidReplyTo = replyToError( replyTo );
	const failure = sender.isError ? supportFailure( sender.error ) : null;
	const sending = sender.isPending;

	// Editing a field answers the earlier refusal: drop it with its failure block.
	const clearError = () => {
		if ( sender.isError ) {
			sender.reset();
		}
	};
	const edit = ( setter ) => ( value ) => {
		clearError();
		setter( value );
	};

	const submit = () => {
		if ( sending || invalidMessage || invalidReplyTo || ! confirmed ) {
			return;
		}
		sender.mutate(
			{ message: message.trim(), reply_to: replyTo.trim() },
			{
				onSuccess: () => {
					toastBus.success( SENT_TEXT );
					onClose();
				},
			}
		);
	};

	const close = () => {
		if ( ! sending ) {
			onClose();
		}
	};

	// A field the route refused shows its own sentence beside it.
	const serverMessage = ( field ) =>
		failure?.field === field ? errorMessage( sender.error ) : null;

	return {
		message,
		setMessage: edit( setMessage ),
		replyTo,
		setReplyTo: edit( setReplyTo ),
		confirmed,
		setConfirmed: edit( setConfirmed ),
		sending,
		canSubmit: ! invalidMessage && ! invalidReplyTo && confirmed,
		messageProblem:
			( touched.message && invalidMessage ) || serverMessage( 'message' ),
		replyToProblem:
			( touched.replyTo && invalidReplyTo ) ||
			serverMessage( 'reply_to' ),
		blurMessage: () =>
			setTouched( ( now ) => ( { ...now, message: true } ) ),
		blurReplyTo: () =>
			setTouched( ( now ) => ( { ...now, replyTo: true } ) ),
		failure,
		submit,
		close,
		downloadPdf: downloadReportPdf,
	};
};
