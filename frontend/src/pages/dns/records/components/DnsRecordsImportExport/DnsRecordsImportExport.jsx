import { useRef } from '@wordpress/element';
import classNames from 'classnames';
import { __ } from 'lib/i18n';
import {
	UploadCloud2Icon,
	DownloadIcon,
	CloudUpload2Icon,
	CircleCheckIcon,
	PencilLucideIcon,
	ArrowLeftIcon,
} from 'assets/icons';
import { Button } from 'components/Button';
import { PageModal } from 'components/PageModal';
import Checkbox from 'components/Checkbox';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { ImportResultContent } from '../ImportResultModal';
import { useDnsRecordsImportExport } from './hooks/useDnsRecordsImportExport';
import styles from './styles.module.css';

// Looked up, never chosen by a ternary between two `__()` calls, which the
// minifier folds into one call the extractor cannot read.
const MODAL_TITLE = {
	result: __( 'Import result' ),
	upload: __( 'Import DNS records' ),
};

// Figma's 1.3px strokes: at the 16px the toolbar's buttons draw their icon
// (the set's s) and at the 20px the modal's footer draws them (the set's m).
const exportIcon = (
	<DownloadIcon width={ 16 } height={ 16 } strokeWidth={ 1.95 } />
);
const footerExportIcon = (
	<DownloadIcon width={ 20 } height={ 20 } strokeWidth={ 1.56 } />
);
const importIcon = (
	<CloudUpload2Icon width={ 20 } height={ 20 } strokeWidth={ 1.17 } />
);

const DnsRecordsImportExport = ( {
	exportEnabled = true,
	importEnabled = true,
	disabled = false,
	openButtonTitle = __( 'Import/Export' ),
} ) => {
	const fileInputRef = useRef( null );

	const {
		isModalOpen,
		setIsModalOpen,
		proxyEnabled,
		setProxyEnabled,
		selectedFile,
		selectedFileMeta,
		importResult,
		isDragActive,
		isUploading,
		isExporting,
		handleExport,
		handleImport,
		handleFileChange,
		handleDragOver,
		handleDragLeave,
		handleDrop,
		handleBack,
		onHide,
	} = useDnsRecordsImportExport();

	// Both labels are translated unconditionally and only the value is chosen:
	// Terser folds `c ? __( 'A' ) : __( 'B' )` into `__( c ? 'A' : 'B' )`, which the
	// extractor (reading the minified bundle) cannot see.
	const exportingLabel = __( 'Exporting…' );
	const exportLabel = __( 'Export DNS records' );

	// Import withheld (a lapsed zone is read-only): nothing is left for the modal
	// to offer but the export, so the button does that directly.
	if ( ! importEnabled ) {
		return exportEnabled ? (
			<Button
				variant="secondary"
				icon={ exportIcon }
				onClick={ handleExport }
				disabled={ isExporting }
			>
				{ isExporting ? exportingLabel : exportLabel }
			</Button>
		) : null;
	}

	// Three different action pairs across two states — Cancel sits beside
	// either Import (a file is staged), Export (none is), or Back (on the
	// result screen) — which is why this modal supplies its own footer instead
	// of PageModal's Cancel/submit pair. Cancel takes the room the other
	// button leaves (Figma).
	const cancelAction = (
		<Button
			variant="secondary"
			size="lg"
			className={ styles.cancelButton }
			onClick={ onHide }
		>
			{ __( 'Cancel' ) }
		</Button>
	);

	const importFooter = (
		<>
			{ cancelAction }
			{ selectedFile ? (
				<Button
					size="lg"
					icon={ importIcon }
					onClick={ handleImport }
					disabled={ isUploading }
				>
					{ __( 'Import DNS records' ) }
				</Button>
			) : (
				exportEnabled && (
					<Button
						size="lg"
						icon={ footerExportIcon }
						onClick={ handleExport }
						disabled={ isExporting }
					>
						{ __( 'Export DNS records' ) }
					</Button>
				)
			) }
		</>
	);

	const resultFooter = (
		<>
			{ cancelAction }
			<Button
				variant="secondary"
				size="lg"
				icon={ <ArrowLeftIcon /> }
				onClick={ handleBack }
			>
				{ __( 'Back' ) }
			</Button>
		</>
	);

	return (
		<>
			<Button
				variant="secondary"
				onClick={ () => setIsModalOpen( true ) }
				disabled={ disabled }
			>
				{ openButtonTitle }
			</Button>

			<PageModal
				open={ isModalOpen }
				onClose={ onHide }
				title={ MODAL_TITLE[ importResult ? 'result' : 'upload' ] }
				subtitle={
					importResult
						? undefined
						: __(
								'Upload a DNS zone file to import your existing records'
						  )
				}
				footer={ importResult ? resultFooter : importFooter }
				footerClassName={ styles.footer }
				divided
				width="fit-content"
				maxWidth="100%"
				className={ styles.dialog }
				backdropClassName={ styles.dialogBackdrop }
			>
				{ ! importResult ? (
					<div className={ styles.body }>
						{ /* A label, so a click on the text reaches the box
						     natively and the box has one handler. */ }
						<label
							className={ styles.controls }
							htmlFor="tm-dns-import-proxy"
						>
							<Checkbox
								filled
								id="tm-dns-import-proxy"
								checked={ proxyEnabled }
								onChange={ ( e ) =>
									setProxyEnabled( e.target.checked )
								}
							/>
							<span className={ styles.controlLabel }>
								{ __( 'Enable proxy for imported records' ) }
							</span>
						</label>

						<div
							className={ classNames( styles.dropZone, {
								[ styles.dropZoneActive ]: isDragActive,
								[ styles.dropZoneFilled ]: !! selectedFile,
							} ) }
							onDragOver={ handleDragOver }
							onDragLeave={ handleDragLeave }
							onDrop={ handleDrop }
							onClick={ () => fileInputRef.current?.click() }
						>
							{ ! selectedFile ? (
								<div className={ styles.dropZoneInner }>
									<UploadCloud2Icon strokeWidth={ 1.3 } />
									<div className={ styles.dropZoneCopy }>
										<span className={ styles.dropZoneText }>
											{ __(
												'Drag & drop your DNS file or click to browse'
											) }
										</span>
										<span
											className={ styles.dropZoneSubtext }
										>
											{ __(
												'Supports .txt, .zone, .bind'
											) }
										</span>
									</div>
								</div>
							) : (
								<div className={ styles.selectedFile }>
									<div className={ styles.selectedFileInfo }>
										<div
											className={
												styles.selectedFileText
											}
										>
											<TruncatedLabel
												bare
												className={
													styles.selectedFileName
												}
												text={ selectedFile.name }
											/>
											<span
												className={
													styles.selectedFileMeta
												}
											>
												{ selectedFileMeta }
											</span>
										</div>
										<div
											className={
												styles.selectedFileStatus
											}
										>
											<CircleCheckIcon
												strokeWidth={ 1.3 }
											/>
											<span>
												{ __( 'Ready to import' ) }
											</span>
										</div>
									</div>
									<div className={ styles.replaceFile }>
										<PencilLucideIcon
											strokeWidth={ 1.73 }
										/>
										<span>{ __( 'Replace file' ) }</span>
									</div>
								</div>
							) }
							<input
								type="file"
								accept=".txt,.zone,.bind"
								ref={ fileInputRef }
								onChange={ handleFileChange }
								className={ styles.hiddenInput }
							/>
						</div>
					</div>
				) : (
					<div className={ styles.resultBody }>
						<ImportResultContent
							createdCount={ importResult.created_count }
							failedRecords={ importResult.failed_records }
						/>
					</div>
				) }
			</PageModal>
		</>
	);
};

export default DnsRecordsImportExport;
