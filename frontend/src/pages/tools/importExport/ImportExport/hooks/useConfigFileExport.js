import { refusedFilePost, submitFilePost } from 'lib/filePost';
import { exportBlockedBy } from 'lib/networkScope';
import { toastBus } from 'lib/toastBus';

/**
 * Export of a server configuration file (`.htaccess`, `wp-config.php`) as a
 * native POST in a new tab. The server re-checks every condition behind
 * `exportBlockedBy()`; the token only decides whether the buttons are
 * offered and why not.
 *
 * @return {{exportBlocked: string, exportFile: Function}} `exportFile( kind )`
 *         must run synchronously in the click handler (popup rules).
 */
export const useConfigFileExport = () => ( {
	exportBlocked: exportBlockedBy(),
	exportFile: ( kind ) => {
		// A refused submission opens no tab, so the click says so.
		if ( ! submitFilePost( 'durabl_config_file_export', { kind } ) ) {
			toastBus.error( refusedFilePost().message );
		}
	},
} );
