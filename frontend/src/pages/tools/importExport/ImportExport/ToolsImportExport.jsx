import { __, _n, sprintf } from 'lib/i18n';
import { CloudUploadIcon, CopyIcon, DownloadIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { Checkbox } from 'components/Checkbox';
import { ConfirmModal } from 'components/ConfirmModal';
import { FieldBubble } from 'components/FieldBubble';
import { PageCard } from 'components/PageCard';
import { joinSentences } from 'lib/sentences';
import { importBlockedBy } from 'lib/networkScope';
import { SETTINGS_PARTS } from 'lib/settingsToken';
import { groupLabel } from '../settingsGroups';
import { boardStroke } from '../../lib/iconStroke';
import { ConfigFileCard } from './ConfigFileCard';
import { useConfigFileRestore } from './hooks/useConfigFileRestore';
import { useConfigFileExport } from './hooks/useConfigFileExport';
import { useImportExport } from './hooks/useImportExport';
import styles from './styles.module.css';

const PART_LABEL = {
	blocked_ips: __( 'Blocked IP addresses' ),
	rules: __( 'Firewall rules' ),
	settings: __( 'Plugin settings' ),
};

const COPY_LABEL = {
	idle: __( 'Copy' ),
	copied: __( 'Copied' ),
};

// The board's 16px button icons, drawn at its 1.3px line.
const buttonIcon = ( Icon ) => (
	<Icon width={ 16 } height={ 16 } strokeWidth={ boardStroke( 16 ) } />
);

const PartChoices = ( { idPrefix, parts, onToggle } ) => (
	<div className={ styles.include }>
		<span className={ styles.label } id={ `${ idPrefix }-include` }>
			{ __( 'Include' ) }
		</span>
		<div
			className={ styles.options }
			role="group"
			aria-labelledby={ `${ idPrefix }-include` }
		>
			{ SETTINGS_PARTS.map( ( part ) => (
				// eslint-disable-next-line jsx-a11y/label-has-associated-control -- the Checkbox renders the input inside the label
				<label key={ part } className={ styles.option }>
					<Checkbox
						solid
						checked={ parts[ part ] }
						onChange={ () => onToggle( part ) }
					/>
					{ PART_LABEL[ part ] }
				</label>
			) ) }
		</div>
	</div>
);

// The refusal the token field says, in a bubble over it, which the field names
// as its description.
const ERROR_ID = 'tm-import-token-error';

const TOKEN_REFUSED_TEXT = __(
	'This token could not be read. Copy it again from the site you exported it on.'
);

// Why a chosen file was refused; each sentence translated on its own.
const FILE_REFUSED_TEXT = {
	not_export: __(
		'This file is not a settings export. Choose a .json file downloaded from Import/Export.'
	),
	too_large: __(
		'This file is larger than 1 MB, the most one import reads. Export fewer parts, or paste the token instead.'
	),
};

// Each sentence translated on its own (frontend CLAUDE.md → i18n).
const SUMMARY_TEXT = {
	apply: __(
		'The settings you included replace the matching settings on this site. Export this site’s settings first if you may want them back.'
	),
	upToDate: __(
		'Nothing to change: this site already has these settings and rules'
	),
};

/**
 * One line per item under a count; nothing when there are none.
 *
 * @param {Object}                             props
 * @param {Array<{key: string, text: string}>} props.lines the lines
 */
const SummaryDetails = ( { lines } ) =>
	lines.length > 0 && (
		<ul className={ styles.summaryDetails }>
			{ lines.map( ( line ) => (
				<li key={ line.key }>{ line.text }</li>
			) ) }
		</ul>
	);

/**
 * What the import would do, from its preview: the settings it replaces, the
 * rules it adds, what deserves a second look, and what it leaves out.
 *
 * @param {Object}  props
 * @param {Object}  props.summary  `previewSummary()` of the preview
 * @param {boolean} props.upToDate whether nothing would change
 */
const ImportSummary = ( { summary, upToDate } ) => (
	<div className={ styles.summary }>
		<p>{ SUMMARY_TEXT[ upToDate ? 'upToDate' : 'apply' ] }</p>
		<ul className={ styles.summaryList }>
			{ summary.changes > 0 && (
				<li>
					{ sprintf(
						/* translators: %d: number of settings. */
						_n(
							'%d setting will change',
							'%d settings will change',
							summary.changes
						),
						summary.changes
					) }
					<SummaryDetails lines={ summary.changeLines } />
				</li>
			) }
			{ summary.rules > 0 && (
				<li>
					{ sprintf(
						/* translators: %d: number of WAF rules and blocked addresses. */
						_n(
							'%d rule or blocked address will be added',
							'%d rules or blocked addresses will be added',
							summary.rules
						),
						summary.rules
					) }
					<SummaryDetails lines={ summary.additionLines } />
				</li>
			) }
			{ summary.allowRules > 0 && (
				<li className={ styles.summaryWarning }>
					{ sprintf(
						/* translators: %d: number of allow rules. */
						__(
							'Allow rules among the selected entries: %d. Matching requests bypass the remaining firewall checks.'
						),
						summary.allowRules
					) }
				</li>
			) }
			{ summary.warningLines.map( ( line ) => (
				<li key={ line.key } className={ styles.summaryWarning }>
					{ line.text }
				</li>
			) ) }
			{ summary.skipped > 0 && (
				<li>
					{ sprintf(
						/* translators: %d: number of entries. */
						__(
							'Entries skipped because they do not apply to this site: %d'
						),
						summary.skipped
					) }
				</li>
			) }
			{ summary.unreadable.length > 0 && (
				<li className={ styles.summaryWarning }>
					{ sprintf(
						/* translators: %s: comma-separated settings sections. */
						__(
							'This site could not read its current %s, so they are not imported. Try again in a moment.'
						),
						summary.unreadable.map( groupLabel ).join( ', ' )
					) }
				</li>
			) }
		</ul>
	</div>
);

export const ToolsImportExport = () => {
	const {
		importFieldRef,
		exportParts,
		toggleExportPart,
		canExport,
		exporting,
		handleExport,
		handleDownload,
		exportToken,
		copied,
		handleCopy,
		importParts,
		toggleImportPart,
		importToken,
		setImportToken,
		fileRefused,
		tokenRefused,
		fileInputRef,
		openFilePicker,
		handleFileChange,
		canImport,
		checking,
		importing,
		confirming,
		summary,
		upToDate,
		askImport,
		cancelImport,
		confirmImport,
	} = useImportExport();
	const { exportBlocked, exportFile } = useConfigFileExport();
	const htaccessRestore = useConfigFileRestore( 'htaccess' );
	const wpConfigRestore = useConfigFileRestore( 'wp-config' );
	// One refusal at a time, the newest: a chosen file's outlives the token's
	// only until the next import is asked for (`useImportExport`).
	const refusal = fileRefused
		? FILE_REFUSED_TEXT[ fileRefused ]
		: tokenRefused && TOKEN_REFUSED_TEXT;

	return (
		<div className={ styles.cards }>
			<PageCard
				basis="500px"
				title={ __( 'Export Durabl settings' ) }
				subtitle={ __(
					'Copy an export token or download a JSON file containing your selected settings'
				) }
				className={ styles.card }
				contentClassName={ styles.content }
			>
				<PartChoices
					idPrefix="tm-export"
					parts={ exportParts }
					onToggle={ toggleExportPart }
				/>
				<div className={ styles.field }>
					<div className={ styles.tokenBox }>
						<div className={ styles.tokenText }>
							{ exportToken ? (
								<span className={ styles.token }>
									{ exportToken }
								</span>
							) : (
								<span className={ styles.tokenPlaceholder }>
									{ __(
										'Your export token will appear here'
									) }
								</span>
							) }
						</div>
						{ exportToken && (
							<Button
								variant="secondary"
								icon={
									<CopyIcon size={ 16 } aria-hidden="true" />
								}
								onClick={ handleCopy }
							>
								{ COPY_LABEL[ copied ? 'copied' : 'idle' ] }
							</Button>
						) }
					</div>
				</div>
				<div className={ styles.footer }>
					<Button
						icon={ buttonIcon( CloudUploadIcon ) }
						disabled={ ! canExport }
						loading={ exporting }
						onClick={ handleExport }
					>
						{ __( 'Export settings' ) }
					</Button>
					<Button
						variant="secondary"
						icon={ buttonIcon( DownloadIcon ) }
						disabled={ ! canExport }
						onClick={ handleDownload }
					>
						{ __( 'Download JSON file' ) }
					</Button>
				</div>
			</PageCard>

			<PageCard
				basis="500px"
				title={ __( 'Import Durabl settings' ) }
				subtitle={ __(
					'Paste an export token or upload a JSON file. Imported settings replace the corresponding settings on this site.'
				) }
				className={ styles.card }
				contentClassName={ styles.content }
			>
				<PartChoices
					idPrefix="tm-import"
					parts={ importParts }
					onToggle={ toggleImportPart }
				/>
				<div ref={ importFieldRef } className={ styles.field }>
					<textarea
						className={ styles.textarea }
						aria-label={ __( 'Export token' ) }
						placeholder={ __(
							'Paste the export token from another site'
						) }
						value={ importToken }
						aria-invalid={ tokenRefused || undefined }
						aria-describedby={ refusal ? ERROR_ID : undefined }
						onChange={ ( event ) =>
							setImportToken( event.target.value )
						}
					/>
					{ refusal && (
						// Over the field: the buttons under it are what the
						// user reaches for next.
						<FieldBubble id={ ERROR_ID } above>
							{ refusal }
						</FieldBubble>
					) }
				</div>
				<div className={ styles.footer }>
					<Button
						icon={ buttonIcon( CloudUploadIcon ) }
						disabled={ ! canImport }
						loading={ checking }
						onClick={ askImport }
					>
						{ __( 'Import settings' ) }
					</Button>
					<Button
						variant="secondary"
						icon={ buttonIcon( DownloadIcon ) }
						onClick={ openFilePicker }
					>
						{ __( 'Upload .json' ) }
					</Button>
					<input
						ref={ fileInputRef }
						type="file"
						accept=".json,application/json"
						className={ styles.fileInput }
						tabIndex={ -1 }
						aria-hidden="true"
						onChange={ handleFileChange }
					/>
				</div>
			</PageCard>

			<ConfigFileCard
				id="tm-htaccess"
				fileName=".htaccess"
				subtitle={ joinSentences(
					__(
						'Contains URL rewrite rules and server-level security directives'
					),
					__(
						'Export a backup before making changes, and import it to restore the previous configuration'
					)
				) }
				exportLabel={ __( 'Export .htaccess' ) }
				importLabel={ __( 'Import .htaccess' ) }
				exportBlocked={ exportBlocked }
				importBlocked={ importBlockedBy( 'htaccess' ) }
				onExport={ () => exportFile( 'htaccess' ) }
				restore={ htaccessRestore }
			/>
			<ConfigFileCard
				id="tm-wp-config"
				fileName="wp-config.php"
				subtitle={ joinSentences(
					__(
						'Contains database credentials, security keys and core WordPress configuration'
					),
					__(
						'Export a backup before making changes, and store it securely'
					)
				) }
				exportLabel={ __( 'Export wp-config.php' ) }
				importLabel={ __( 'Import wp-config.php' ) }
				exportBlocked={ exportBlocked }
				importBlocked={ importBlockedBy( 'wp-config' ) }
				onExport={ () => exportFile( 'wp-config' ) }
				restore={ wpConfigRestore }
			/>

			<ConfirmModal
				open={ confirming }
				title={ __( 'Import settings?' ) }
				confirmLabel={ __( 'Import settings' ) }
				confirmDisabled={ upToDate }
				busy={ importing }
				onConfirm={ confirmImport }
				onCancel={ cancelImport }
			>
				<ImportSummary summary={ summary } upToDate={ upToDate } />
			</ConfirmModal>
		</div>
	);
};
