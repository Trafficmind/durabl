import { __ } from 'lib/i18n';
import { DownloadIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { useDnsQueriesDownloadButton } from './hooks/useDnsQueriesDownloadButton';
import styles from './styles.module.css';

const DnsQueriesDownloadButton = ( { period, items, disabled = false } ) => {
	const { handleDownload } = useDnsQueriesDownloadButton( { period, items } );

	return (
		// The set's m in its neutral outline, like the Print button beside it
		// (Figma 11025:270574); the glyph's 1.3px stroke at the 20px it draws.
		<Button
			variant="secondary"
			size="lg"
			icon={
				<DownloadIcon width={ 20 } height={ 20 } strokeWidth={ 1.56 } />
			}
			onClick={ handleDownload }
			disabled={ disabled }
			className={ styles.download }
		>
			{ __( 'Download' ) }
		</Button>
	);
};

export default DnsQueriesDownloadButton;
