import { __ } from 'lib/i18n';
import { PageHeader } from 'components/PageHeader';

/**
 * Vulnerability Scanner page header.
 */
export const ScannerHeader = () => (
	<PageHeader
		title={ __( 'Vulnerability Scanner' ) }
		subtitle={ __(
			'Scan WordPress core, plugins, themes and server settings for vulnerabilities and malware'
		) }
		showPeriod={ false }
	/>
);
