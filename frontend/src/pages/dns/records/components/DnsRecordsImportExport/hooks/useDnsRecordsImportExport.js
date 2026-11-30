import { useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { useToast } from 'components/Toast';
import {
	useExportDnsRecordsMutation,
	useImportDnsRecordsMutation,
} from '../../../hooks/useDnsRecordsApi';

// Matches the formats advertised in the dropzone copy ("Supports .txt, .zone,
// .bind"). Checked by extension, not `file.type` — browsers don't reliably
// report a MIME type for non-standard zone-file extensions like .zone/.bind
// (often empty or `application/octet-stream`), so a MIME check would silently
// reject files the UI claims to support.
const ALLOWED_EXTENSIONS = [ '.txt', '.zone', '.bind' ];
const isAllowedDnsFile = ( file ) =>
	!! file &&
	ALLOWED_EXTENSIONS.some( ( ext ) =>
		file.name.toLowerCase().endsWith( ext )
	);

const formatFileMeta = ( file ) => {
	if ( ! file ) {
		return '';
	}

	const extension = file.name.split( '.' ).pop().toUpperCase();
	const kb = file.size / 1024;
	const size =
		kb < 1024
			? /* translators: %s: file size in kilobytes. */
			  sprintf( __( '%s KB' ), kb.toFixed( 2 ) )
			: /* translators: %s: file size in megabytes. */
			  sprintf( __( '%s MB' ), ( kb / 1024 ).toFixed( 2 ) );

	/* translators: %1$s: file extension (e.g. TXT), %2$s: formatted file size. */
	return sprintf( __( '%1$s file %2$s' ), extension, size );
};

export const useDnsRecordsImportExport = () => {
	const [ isModalOpen, setIsModalOpen ] = useState( false );
	const [ proxyEnabled, setProxyEnabled ] = useState( false );
	const [ selectedFile, setSelectedFile ] = useState( null );
	const [ importResult, setImportResult ] = useState( null );
	const [ isDragActive, setIsDragActive ] = useState( false );

	const exportMutation = useExportDnsRecordsMutation();
	const importMutation = useImportDnsRecordsMutation();
	const toast = useToast();

	const isUploading = importMutation.isPending;
	const isExporting = exportMutation.isPending;

	const handleExport = () => {
		exportMutation.mutate( undefined, {
			onSuccess: ( response ) => {
				const url = window.URL.createObjectURL(
					new Blob( [ response.data ] )
				);
				const a = document.createElement( 'a' );
				a.href = url;
				a.download = response.filename || 'dns-records.txt';
				document.body.appendChild( a );
				a.click();
				a.remove();
				window.URL.revokeObjectURL( url );
				setIsModalOpen( false );
			},
		} );
	};

	const handleImport = () => {
		if ( ! selectedFile ) {
			return;
		}

		importMutation.mutate(
			{ file: selectedFile, proxyEnabled },
			{
				onSuccess: ( response ) => {
					if ( response?.status === 200 || response ) {
						setSelectedFile( null );
						if ( response?.data?.failed_records?.length > 0 ) {
							// Partial import: the result modal lists the failures.
							setImportResult( response.data );
						} else {
							toast.success( __( 'DNS records imported' ) );
							setIsModalOpen( false );
						}
					}
				},
			}
		);
	};

	const handleFileChange = ( e ) => {
		const file = e.target.files[ 0 ];
		if ( isAllowedDnsFile( file ) ) {
			setSelectedFile( file );
			setImportResult( null );
		} else if ( file ) {
			toast.error( __( 'Unsupported file type' ), {
				description: __(
					'Only .txt, .zone, and .bind files are supported'
				),
			} );
		}
	};

	const handleBack = () => {
		setSelectedFile( null );
		setImportResult( null );
	};

	const handleDragOver = ( e ) => {
		e.preventDefault();
		if ( ! selectedFile ) {
			setIsDragActive( true );
		}
	};

	const handleDragLeave = ( e ) => {
		e.preventDefault();
		setIsDragActive( false );
	};

	const handleDrop = ( e ) => {
		e.preventDefault();
		setIsDragActive( false );
		const file = e.dataTransfer.files[ 0 ];
		if ( isAllowedDnsFile( file ) ) {
			setSelectedFile( file );
			setImportResult( null );
		} else if ( file ) {
			toast.error( __( 'Unsupported file type' ), {
				description: __(
					'Only .txt, .zone, and .bind files are supported'
				),
			} );
		}
	};

	const onHide = () => {
		setIsModalOpen( false );
		setImportResult( null );
		setSelectedFile( null );
		setProxyEnabled( false );
		setIsDragActive( false );
	};

	return {
		isModalOpen,
		setIsModalOpen,
		proxyEnabled,
		setProxyEnabled,
		selectedFile,
		selectedFileMeta: formatFileMeta( selectedFile ),
		setSelectedFile,
		importResult,
		setImportResult,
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
	};
};
