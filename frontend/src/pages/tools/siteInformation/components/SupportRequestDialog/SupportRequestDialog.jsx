import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { Button } from 'components/Button';
import { Checkbox } from 'components/Checkbox';
import { PageModal } from 'components/PageModal';
import { TextArea } from 'components/TextArea';
import { TextInput } from 'components/TextInput';
import { MESSAGE_MAX, characterCount } from '../../supportRequest';
import { useSupportRequestDialog } from './hooks/useSupportRequestDialog';
import styles from './styles.module.css';

// What leaves the site, one line each: the dialog is the user's only look at it.
const SENT_ITEMS = [
	__( 'Your description and reply address.' ),
	__(
		'The full site information report as a PDF: server, database, WordPress, plugins, themes, scheduled tasks, sign-in hooks, file access, firewall, client IP details, Durabl settings, open scan findings and phpinfo().'
	),
	__( 'IP addresses and server paths in the report are masked.' ),
	__(
		'Everything is sent to Durabl support through the Trafficmind service.'
	),
];

const ids = {
	message: 'durabl-support-message',
	replyTo: 'durabl-support-reply-to',
	confirm: 'durabl-support-confirm',
};

/**
 * Tools → Site Information → Send to support: the request form with a summary of
 * what is sent and a confirmation. Mounted only while open. Any failure keeps
 * the dialog open; a field the route refused shows its sentence beside it, any
 * other failure the address to email instead.
 *
 * @param {Object}   props
 * @param {Function} props.onClose closes the dialog
 */
export const SupportRequestDialog = ( { onClose } ) => {
	const dialog = useSupportRequestDialog( { onClose } );
	const { failure } = dialog;

	return (
		<PageModal
			open
			asForm
			closeButton
			onClose={ dialog.close }
			onSubmit={ dialog.submit }
			title={ __( 'Send to support' ) }
			subtitle={ __(
				'Describe the problem. The site information report is attached for you.'
			) }
			submitLabel={ __( 'Send request' ) }
			submitDisabled={ ! dialog.canSubmit }
			busy={ dialog.sending }
			width="min(560px, 92vw)"
		>
			<div className={ styles.field }>
				<label className={ styles.label } htmlFor={ ids.message }>
					{ __( 'Describe the problem' ) }
				</label>
				<TextArea
					id={ ids.message }
					rows={ 5 }
					value={ dialog.message }
					onChange={ dialog.setMessage }
					onBlur={ dialog.blurMessage }
					invalid={ Boolean( dialog.messageProblem ) }
					disabled={ dialog.sending }
				/>
				<span className={ styles.counter }>
					{ sprintf(
						/* translators: 1: characters typed, 2: the most allowed. */
						__( '%1$d / %2$d characters' ),
						characterCount( dialog.message ),
						MESSAGE_MAX
					) }
				</span>
				<span className={ styles.error } role="alert">
					{ dialog.messageProblem }
				</span>
			</div>

			<div className={ styles.field }>
				<label className={ styles.label } htmlFor={ ids.replyTo }>
					{ __( 'Reply to' ) }
				</label>
				<TextInput
					id={ ids.replyTo }
					type="email"
					size="xl"
					value={ dialog.replyTo }
					onChange={ dialog.setReplyTo }
					onBlur={ dialog.blurReplyTo }
					autoComplete="email"
					invalid={ Boolean( dialog.replyToProblem ) }
					disabled={ dialog.sending }
				/>
				<span className={ styles.error } role="alert">
					{ dialog.replyToProblem }
				</span>
			</div>

			<section className={ styles.summary }>
				<h3 className={ styles.summaryTitle }>
					{ __( 'What will be sent' ) }
				</h3>
				<ul className={ styles.summaryList }>
					{ SENT_ITEMS.map( ( item ) => (
						<li key={ item }>{ item }</li>
					) ) }
				</ul>
			</section>

			<label className={ styles.confirm } htmlFor={ ids.confirm }>
				<Checkbox
					filled
					id={ ids.confirm }
					checked={ dialog.confirmed }
					disabled={ dialog.sending }
					onChange={ ( event ) =>
						dialog.setConfirmed( event.target.checked )
					}
				/>
				<span>
					{ __(
						"I understand this report describes my server's configuration and agree to send it to Durabl support."
					) }
				</span>
			</label>

			{ failure && ! failure.field && (
				<div className={ styles.fallback } role="alert">
					<p className={ styles.fallbackText }>
						{ createInterpolateElement( failure.text, {
							mail: (
								<a href={ `mailto:${ failure.email }` }>
									{ failure.email }
								</a>
							),
						} ) }
					</p>
					{ failure.retry && (
						<p className={ styles.fallbackText }>
							{ failure.retry }
						</p>
					) }
					{ failure.download && (
						<Button
							tone="neutral"
							look="outline"
							onClick={ dialog.downloadPdf }
						>
							{ __( 'Download PDF' ) }
						</Button>
					) }
				</div>
			) }
		</PageModal>
	);
};
