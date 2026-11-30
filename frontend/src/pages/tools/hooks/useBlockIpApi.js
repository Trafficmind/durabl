import { useMutation } from '@tanstack/react-query';
import { manualBlockIP } from '@api';
import { __ } from 'lib/i18n';

// Block IP: one access-rule write behind every Block IP button on the page —
// Live Traffic's grouped rows, its row details, Whois Lookup and Audit Log.
export const useBlockIpMutation = () =>
	useMutation( {
		mutationFn: ( ip ) => manualBlockIP( { ip } ),
		meta: { successToast: __( 'IP address blocked' ) },
	} );
