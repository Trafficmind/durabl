import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';

import { AddressLockIcon, ResetIcon } from 'assets/icons';
import errorIcon from 'assets/icons/error-icon.png';
import windowControlsIcon from 'assets/illustrations/crawl-control/window-controls.svg';
import { Select } from 'components/Select';
import { Button } from 'components/Button';
import { Note } from 'components/Note';
import { SaveCancelButtons } from 'components/SaveCancelButtons';
import { useAICrawlSettings } from './hooks/useAICrawlSettings';
import { PageCard } from 'components/PageCard';
import { PageContainer } from 'components/PageContainer';
import { TruncatedLabel } from 'components/TruncatedLabel';

import s from './styles.module.css';

// The block page's footer (Figma): an example of the request ID the edge
// prints there, so the preview reads like the real page.
const SAMPLE_RAY_ID = '391283djs2kdbc823hdsabqwey787-US-NY';

// The message's byte counter, which describes the field while it is over the
// limit (`aria-describedby`).
const MESSAGE_COUNTER_ID = 'durabl-crawl-block-message-counter';

export const AICrawlSettings = () => {
	const {
		form,
		codeOptions,
		previewStatus,
		previewMessage,
		previewHost,
		defaultMessage,
		maxLength,
		messageBytes,
		isMessageTooLong,
		isSaving,
		error,
		hasChanges,
		isSaveDisabled,
		canResetMessage,
		handleCodeChange,
		handleMessageChange,
		handleResetMessage,
		handleCancel,
		handleRetry,
		handleSave,
	} = useAICrawlSettings();

	return (
		<PageContainer>
			<PageCard
				className={ s.outlined }
				title={ __( 'Blocked crawler response' ) }
				subtitle={ __(
					'Select the HTTP response returned to blocked AI crawlers'
				) }
				contentClassName={ s.card }
			>
				<div className={ s.fields }>
					<div className={ s.codeRow }>
						<Select
							fit
							compact
							options={ codeOptions }
							value={ form.response_code }
							onChange={ handleCodeChange }
							disabled={ isSaving }
						/>
						<Button
							tone="neutral"
							look="outline"
							icon={ <ResetIcon /> }
							ariaLabel={ __(
								'Reset the message to the default'
							) }
							onClick={ handleResetMessage }
							disabled={ ! canResetMessage }
						>
							{ __( 'Reset' ) }
						</Button>
					</div>

					<div className={ s.messageField }>
						<textarea
							className={ classNames(
								s.textarea,
								isMessageTooLong && s.invalid
							) }
							value={ form.response_message }
							disabled={ isSaving }
							placeholder={ defaultMessage }
							onChange={ ( e ) =>
								handleMessageChange( e.target.value )
							}
							aria-label={ __( 'Block response body' ) }
							aria-invalid={ isMessageTooLong ? true : undefined }
							aria-describedby={
								isMessageTooLong
									? MESSAGE_COUNTER_ID
									: undefined
							}
						/>
						<span
							id={ MESSAGE_COUNTER_ID }
							className={ classNames(
								s.counter,
								isMessageTooLong && s.counterInvalid
							) }
						>
							{ sprintf(
								/* translators: 1: UTF-8 byte count of the trimmed message, 2: maximum bytes. Unlabelled, as in the design. */
								__( '%1$s/%2$s' ),
								messageBytes,
								maxLength
							) }
						</span>
					</div>
				</div>

				<Note fill>
					{ __( 'Available after you block a crawler' ) }
				</Note>

				<SaveCancelButtons
					cancelDisabled={ ! hasChanges || isSaving }
					saveDisabled={ isSaveDisabled }
					isSaving={ isSaving }
					onSave={ handleSave }
					onCancel={ handleCancel }
					error={ error }
					onRetry={ handleRetry }
				/>
			</PageCard>

			<PageCard
				className={ s.outlined }
				title={ __( 'Preview' ) }
				subtitle={ __(
					'Preview the response shown to blocked crawlers'
				) }
				contentClassName={ s.previewCard }
			>
				{ /* The block page as a blocked crawler's browser shows it
				     (Figma): window chrome, the page, the request-ID footer. */ }
				<div className={ s.window }>
					<div className={ s.chrome } aria-hidden="true">
						<img
							className={ s.dots }
							src={ windowControlsIcon }
							alt=""
							width={ 48 }
							height={ 12 }
						/>
						<span className={ s.address }>
							<AddressLockIcon />
							<TruncatedLabel
								bare
								className={ s.addressText }
								text={ `https://${ previewHost }` }
							/>
						</span>
					</div>

					<div className={ s.page }>
						<img
							className={ s.previewIcon }
							src={ errorIcon }
							alt=""
							width={ 126 }
							height={ 126 }
						/>
						<div className={ s.previewHeading }>
							<p className={ s.previewCode }>
								{ sprintf(
									/* translators: %s: HTTP status code */
									__( 'Error %s' ),
									form.response_code
								) }
							</p>
							<p className={ s.previewStatus }>
								{ previewStatus }
							</p>
						</div>
						<p className={ s.previewMessage }>{ previewMessage }</p>
					</div>

					<p className={ s.rayId }>
						{ sprintf(
							/* translators: %s: example request ID */
							__( 'Trafficmind Ray ID: %s' ),
							SAMPLE_RAY_ID
						) }
					</p>
				</div>
			</PageCard>
		</PageContainer>
	);
};
