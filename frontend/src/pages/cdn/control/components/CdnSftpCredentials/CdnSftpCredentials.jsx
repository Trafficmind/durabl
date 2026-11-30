import { useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import classNames from 'classnames';

import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { CopyButton } from 'components/CopyButton';
import { IconButton } from 'components/IconButton';
import {
	RefreshCwLucideIcon,
	EyeClosedIcon,
	EyeIcon,
	FilesIcon,
} from 'assets/icons';
import {
	keepWordsUnselected,
	rowClickHandler,
} from '../../../../../lib/rowClick';
import { useCdnSftpCredentials } from './hooks/useCdnSftpCredentials';
import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';
import { NoData } from 'components/NoData';
import { TruncatedLabel } from 'components/TruncatedLabel';

const ACTION_LABEL = {
	refresh: __( 'Refresh' ),
	generate: __( 'Generate' ),
};

// Figma 10786:201186 draws every glyph at 16px: the fields' copy and eye at a
// 1.2px stroke, the connection example's copy and the Refresh glyph at 1.3px.
// The strokes are in the icons' own units: 20 for FilesIcon and the eyes, 24 for
// the lucide refresh.
const ICON_SIZE = 16;
const FIELD_STROKE = ( 1.2 * 20 ) / ICON_SIZE;
const COMMAND_STROKE = ( 1.3 * 20 ) / ICON_SIZE;
const REFRESH_STROKE = ( 1.3 * 24 ) / ICON_SIZE;

const FieldCopyIcon = ( props ) => (
	<FilesIcon { ...props } strokeWidth={ FIELD_STROKE } />
);
const CommandCopyIcon = ( props ) => (
	<FilesIcon { ...props } strokeWidth={ COMMAND_STROKE } />
);

const PASSWORD_TOGGLE_LABEL = {
	shown: __( 'Hide password' ),
	hidden: __( 'Show password' ),
};

// Rotating the credentials signs every SFTP client out at once, so it is asked first.
const REFRESH_CONFIRM_TEXT = __(
	'The current username and password stop working immediately, including any SFTP client that uses them. The plugin receives the new credentials automatically. Continue?'
);

const copyFromRow = rowClickHandler( ( event ) => {
	const buttons = event.currentTarget.querySelectorAll( 'button' );
	buttons[ buttons.length - 1 ]?.click();
} );

/**
 * One credential: its label over a read-only input box holding the value, with
 * the field's control at the box's right end (Figma "Fields"). A field given
 * `copyText` copies it, from its copy control or from a click anywhere on the
 * field; the password is not copied, it is shown by its eye (`children`).
 *
 * @param {Object} props
 * @param {string} props.label
 * @param {string} props.value       what is shown ('' renders a dash)
 * @param {string} [props.copyText]  what the copy control copies
 * @param {string} [props.copyLabel] the copy control's name, one per field so
 *                                   they are told apart (not two "Copy")
 * @param {Node}   [props.children]  the control at the box's end instead of a
 *                                   copy control (the eye toggle)
 */
const Field = ( { label, value, copyText, copyLabel, children } ) => {
	const copyable = Boolean( value && copyText );

	return (
		<div
			className={ classNames(
				styles.field,
				copyable && styles.fieldCopyable
			) }
			onClick={ copyable ? copyFromRow : undefined }
			onMouseDown={ copyable ? keepWordsUnselected : undefined }
		>
			<span className={ styles.fieldLabel }>{ label }</span>
			<div className={ styles.fieldBox }>
				<TruncatedLabel
					bare
					className={ styles.value }
					text={ value || '—' }
				/>
				{ copyable ? (
					<CopyButton
						text={ copyText }
						label={ copyLabel }
						size={ ICON_SIZE }
						Icon={ FieldCopyIcon }
						className={ styles.iconAction }
					/>
				) : (
					children
				) }
			</div>
		</div>
	);
};

export const CdnSftpCredentials = ( { basis } ) => {
	const {
		loading,
		isError,
		noStorage,
		credentials,
		hasPassword,
		password,
		serverInfo,
		connectionExample,
		showPassword,
		togglePassword,
		handleGenerate,
		handleRefresh,
		busy,
	} = useCdnSftpCredentials();
	const [ confirmOpen, setConfirmOpen ] = useState( false );

	const handleConfirm = () => {
		setConfirmOpen( false );
		handleRefresh();
	};

	return (
		<PageCard
			contentClassName={ styles.card }
			basis={ basis }
			title={ __( 'SFTP access credentials' ) }
			subtitle={ __( 'Generate access credentials' ) }
			subtitleClassName={ styles.subtitle }
			actions={
				<Button
					// Figma 10815:86308: the set's s in its neutral outline.
					variant="secondary"
					icon={
						<RefreshCwLucideIcon
							size={ ICON_SIZE }
							strokeWidth={ REFRESH_STROKE }
						/>
					}
					onClick={
						credentials
							? () => setConfirmOpen( true )
							: handleGenerate
					}
					// Generate/Refresh depends on whether credentials already
					// exist — while the read has failed that isn't known, and
					// "Generate" would risk minting a second set nobody asked
					// for on top of ones we simply couldn't confirm. Without a
					// storage there is nothing to generate credentials for.
					disabled={ busy || loading || isError || noStorage }
				>
					{ ACTION_LABEL[ credentials ? 'refresh' : 'generate' ] }
				</Button>
			}
		>
			<div className={ styles.fields }>
				<Field
					label={ __( 'SFTP server' ) }
					value={ serverInfo }
					copyText={ serverInfo }
					copyLabel={ __( 'Copy SFTP server' ) }
				/>

				<Field
					label={ __( 'Username' ) }
					value={ credentials?.username }
					copyText={ credentials?.username }
					copyLabel={ __( 'Copy username' ) }
				/>

				<Field
					label={ __( 'Password' ) }
					value={
						! hasPassword
							? ''
							: showPassword && password
							? password
							: '••••••••••••'
					}
				>
					{ /* The glyph names what a click does (Figma: the open
					     eye on the masked password). */ }
					{ hasPassword ? (
						<IconButton
							className={ styles.iconAction }
							onClick={ togglePassword }
							label={
								PASSWORD_TOGGLE_LABEL[
									showPassword ? 'shown' : 'hidden'
								]
							}
						>
							{ showPassword ? (
								<EyeClosedIcon
									size={ ICON_SIZE }
									strokeWidth={ FIELD_STROKE }
								/>
							) : (
								<EyeIcon
									size={ ICON_SIZE }
									strokeWidth={ FIELD_STROKE }
								/>
							) }
						</IconButton>
					) : null }
				</Field>
			</div>

			{ /* A failed read is explained once, by the CDN page's
			     PageErrorBanner; the card only says its values could not be
			     read — the shared state, at its own height (no fixed box, so the
			     stacked glyph and sentence never overflow), where the red sentence
			     was, so the empty "—" fields cannot read as "never generated". */ }
			{ isError ? <NoData unavailable /> : null }

			{ connectionExample ? (
				<div
					className={ styles.command }
					onClick={ copyFromRow }
					onMouseDown={ keepWordsUnselected }
				>
					<div className={ styles.commandHead }>
						<span className={ styles.commandTitle }>
							{ __( 'Connection example' ) }
						</span>
						<CopyButton
							text={ connectionExample }
							label={ __( 'Copy connection example' ) }
							size={ ICON_SIZE }
							Icon={ CommandCopyIcon }
							className={ styles.commandCopy }
						/>
					</div>
					<div className={ styles.commandLine }>
						<span
							className={ styles.commandPrompt }
							aria-hidden="true"
						>
							$
						</span>
						<span className={ styles.commandText }>
							{ connectionExample }
						</span>
					</div>
				</div>
			) : null }

			<ConfirmModal
				open={ confirmOpen }
				title={ __( 'Refresh SFTP credentials?' ) }
				confirmLabel={ __( 'Refresh' ) }
				confirmVariant="danger"
				confirmIcon={ null }
				busy={ busy }
				onConfirm={ handleConfirm }
				onCancel={ () => setConfirmOpen( false ) }
			>
				{ REFRESH_CONFIRM_TEXT }
			</ConfirmModal>
		</PageCard>
	);
};
