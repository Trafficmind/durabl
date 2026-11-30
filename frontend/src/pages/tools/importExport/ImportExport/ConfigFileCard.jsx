import { useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { CloudUploadIcon, DownloadIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { formatBytes } from 'lib/format';
import { joinSentences } from 'lib/sentences';
import { PageCard } from 'components/PageCard';
import { boardStroke } from '../../lib/iconStroke';
import styles from './styles.module.css';

// One sentence per reason token of `exportBlockedBy()`, without a closing period.
const EXPORT_BLOCKED = {
	scope: __(
		'Export is available on the network admin screen of the main site only'
	),
	file_edit: __(
		"File editing is turned off on this site, by Durabl's Block theme and plugin file editing setting, by DISALLOW_FILE_EDIT or DISALLOW_FILE_MODS in wp-config.php, or because only super administrators may edit files on a network"
	),
	network: __(
		'Export is not available on an installation that hosts several networks'
	),
};
// A token this screen does not know: claim no cause it cannot name.
const EXPORT_UNAVAILABLE = __( 'Export is not available on this site' );
const HTTPS_REQUIRED = __( 'Export requires a secure (HTTPS) connection' );
const HTTPS_PROXY_HINT = __(
	'If the site is behind a proxy, WordPress must be configured to detect HTTPS'
);

const blockedText = ( reason ) =>
	'https' === reason
		? joinSentences( HTTPS_REQUIRED, HTTPS_PROXY_HINT )
		: EXPORT_BLOCKED[ reason ] || EXPORT_UNAVAILABLE;

// One sentence per reason token of `importBlockedBy( kind )` the export does not share.
const IMPORT_BLOCKED = {
	file_mods: __(
		'File changes are turned off on this site by DISALLOW_FILE_MODS or a host setting'
	),
	process_owner: __(
		'PHP runs as the system administrator account on this server, so Durabl does not replace files'
	),
	server: __(
		'This web server (for example nginx) does not read .htaccess files, so restoring it would have no effect'
	),
};
const IMPORT_UNAVAILABLE_REASON = __( 'Import is not available on this site' );

// The tokens both actions share read as the export's sentences.
const importReasonText = ( reason ) =>
	IMPORT_BLOCKED[ reason ] ||
	( reason in EXPORT_BLOCKED || 'https' === reason
		? blockedText( reason )
		: IMPORT_UNAVAILABLE_REASON );

// The confirmation, one text per case. Both are translated unconditionally:
// a choice between two `__()` calls would leave the catalogue.
const confirmationText = ( pending ) => {
	const size = formatBytes( pending?.size );
	const replace = joinSentences(
		joinSentences(
			sprintf(
				/* translators: %s: the size of the selected file, such as "12 KB". */
				__(
					'The current file will be replaced with the selected file (%s)'
				),
				size
			),
			__(
				'Durabl checks the site right after the change and puts the current file back if the site stops working'
			)
		),
		__( 'Export the current file first to keep a copy' )
	);
	const create = joinSentences(
		sprintf(
			/* translators: %s: the size of the selected file, such as "12 KB". */
			__(
				'This file is not on the server, so the selected file (%s) will be created'
			),
			size
		),
		__(
			'Durabl checks the site right after the change and removes the new file again if the site stops working'
		)
	);

	return false === pending?.exists ? create : replace;
};

const IMPORT_UNAVAILABLE = joinSentences(
	__(
		'Restoring this file is done through your hosting provider (file manager, SFTP or control panel)'
	),
	__( 'A file with an error can make the site unavailable' )
);

// The board's 16px button icons, drawn at its 1.3px line.
const buttonIcon = ( Icon ) => (
	<Icon width={ 16 } height={ 16 } strokeWidth={ boardStroke( 16 ) } />
);

/**
 * One server configuration file's card: a backup export and an import that
 * replaces the file after a server-side check (`hooks/useConfigFileRestore`).
 *
 * @param {Object}   props
 * @param {string}   props.id            element id prefix
 * @param {string}   props.fileName      the literal file name, also the title
 * @param {string}   props.subtitle      what the file holds
 * @param {string}   props.exportLabel   label of the export button
 * @param {string}   props.importLabel   label of the import button
 * @param {string}   props.exportBlocked '' when the export is offered, otherwise the
 *                                       server's reason token
 * @param {string}   props.importBlocked '' when the import is offered, otherwise the
 *                                       server's reason token
 * @param {Function} props.onExport      runs in the click handler
 * @param {Object}   props.restore       the card's `useConfigFileRestore()` result
 */
export const ConfigFileCard = ( {
	id,
	fileName,
	subtitle,
	exportLabel,
	importLabel,
	exportBlocked,
	importBlocked,
	onExport,
	restore,
} ) => {
	const inputRef = useRef( null );
	const slotRef = useRef( null );
	const { phase, pending, pick, confirm, cancel } = restore;
	const confirmText = confirmationText( pending );
	const busy = 'checking' === phase || 'restoring' === phase;

	// The export note already says it when both are held for the same reason.
	const showReason = !! importBlocked && importBlocked !== exportBlocked;

	const choose = ( event ) => {
		const file = event.target.files?.[ 0 ];
		// Reset so the same file can be chosen again.
		event.target.value = '';
		pick( file );
	};

	// The Import button is disabled while a check or restore runs, which drops
	// the focus: give it back whenever the flow returns to idle (a refused
	// check, a finished restore or a cancel).
	const previousPhase = useRef( phase );
	useEffect( () => {
		if ( 'idle' === phase && 'idle' !== previousPhase.current ) {
			slotRef.current?.querySelector( 'button' )?.focus();
		}
		previousPhase.current = phase;
	}, [ phase ] );

	return (
		<>
			<PageCard
				basis="500px"
				title={ fileName }
				subtitle={ subtitle }
				className={ styles.card }
				contentClassName={ styles.content }
			>
				<div className={ styles.fileFooter }>
					{ !! exportBlocked && (
						<p
							className={ styles.note }
							id={ `${ id }-export-note` }
						>
							{ blockedText( exportBlocked ) }
						</p>
					) }
					{ !! importBlocked && (
						<p
							className={ styles.note }
							id={ `${ id }-import-note` }
						>
							{ showReason
								? joinSentences(
										importReasonText( importBlocked ),
										IMPORT_UNAVAILABLE
								  )
								: IMPORT_UNAVAILABLE }
						</p>
					) }
					<div className={ styles.fileButtons }>
						<Button
							icon={ buttonIcon( CloudUploadIcon ) }
							disabled={ !! exportBlocked }
							describedBy={
								exportBlocked
									? `${ id }-export-note`
									: undefined
							}
							onClick={ onExport }
						>
							{ exportLabel }
						</Button>
						<span ref={ slotRef } className={ styles.importSlot }>
							<Button
								variant="secondary"
								icon={ buttonIcon( DownloadIcon ) }
								disabled={ !! importBlocked }
								loading={ busy }
								describedBy={
									importBlocked
										? `${ id }-import-note`
										: undefined
								}
								onClick={ () => inputRef.current?.click() }
							>
								{ importLabel }
							</Button>
						</span>
						<input
							ref={ inputRef }
							type="file"
							className={ styles.srOnly }
							tabIndex={ -1 }
							aria-hidden="true"
							disabled={ !! importBlocked || busy }
							onChange={ choose }
						/>
					</div>
				</div>
			</PageCard>
			<ConfirmModal
				open={ !! pending }
				title={ sprintf(
					/* translators: %s: a file name, `.htaccess` or `wp-config.php`. */
					__( 'Replace %s?' ),
					fileName
				) }
				confirmLabel={ __( 'Replace file' ) }
				busy={ 'restoring' === phase }
				onConfirm={ confirm }
				onCancel={ cancel }
			>
				<p className={ styles.confirmText }>{ confirmText }</p>
			</ConfirmModal>
		</>
	);
};
