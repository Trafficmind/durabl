import { refusedFilePost, submitFilePost } from 'lib/filePost';
import { toastBus } from 'lib/toastBus';

/**
 * Downloads the site information PDF (a native admin-ajax POST). A refused
 * submission opens no tab, so the click says so instead of doing nothing.
 */
export const downloadReportPdf = () => {
	if ( ! submitFilePost( 'durabl_site_report' ) ) {
		toastBus.error( refusedFilePost().message );
	}
};
