import { __ } from 'lib/i18n';
import { joinSentences } from 'lib/sentences';
import { useApplySetupStepMutation } from '../../../../../settings/general/hooks/useSetupApi';

// What each Getting started step does, one table per text (never a ternary between calls).
const TITLE = {
	brute_force: __( 'Turn on brute force protection' ),
	firewall: __( 'Block attacks with the firewall' ),
	security_headers: __( 'Send the recommended security headers' ),
};

const BODY = {
	brute_force: __(
		'Failed sign-ins start counting towards a lockout, with the limits set on Login Security → Settings'
	),
	firewall: __(
		'The OWASP firewall rules switch from logging to blocking: the requests they match are refused'
	),
	security_headers: joinSentences(
		__(
			'Every page is sent with X-Content-Type-Options, X-Frame-Options and Referrer-Policy'
		),
		__( 'The other header cards stay as they are' )
	),
};

const CONFIRM = {
	brute_force: __( 'Turn on' ),
	firewall: __( 'Block' ),
	security_headers: __( 'Turn on' ),
};

const DONE = {
	brute_force: __( 'Brute force protection is on' ),
	firewall: __( 'The firewall now blocks attacks' ),
	security_headers: __( 'The recommended security headers are sent' ),
};

/**
 * A setting task's one-click fix: the Getting started step it shares, asked
 * first. A failure is the shared mutation toast's and leaves the dialog open.
 *
 * @param {Object}   root0
 * @param {Object}   root0.issue   the action item, `{ step }`
 * @param {Function} root0.onClose
 */
export const useSetupStepDialog = ( { issue, onClose } ) => {
	const step = issue?.step;
	const mutation = useApplySetupStepMutation( {
		successToast: DONE[ step ],
	} );

	const handleConfirm = () =>
		mutation.mutate( step, { onSuccess: () => onClose() } );

	return {
		title: TITLE[ step ] ?? '',
		body: BODY[ step ] ?? '',
		confirmLabel: CONFIRM[ step ] ?? __( 'Confirm' ),
		busy: mutation.isPending,
		handleConfirm,
		handleClose: onClose,
	};
};
