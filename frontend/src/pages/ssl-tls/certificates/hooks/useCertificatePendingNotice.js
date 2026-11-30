import { useEffect } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { useToast } from 'components/Toast';
import { useSslSettings } from '../../hooks/useSslSettings';

// Shows a toast while the zone's free certificate is still being issued.
export const useCertificatePendingNotice = () => {
	const { settings } = useSslSettings( false );
	const toast = useToast();

	const isSslCertificatePending = Boolean(
		settings.is_ssl_certificate_pending
	);

	// The "certificate in progress" notice moved from an always-on card to a
	// toast — surface it once whenever the certificate loads as (or flips into)
	// pending. `toast` is a stable memoized API, so it never re-fires on its own.
	useEffect( () => {
		if ( isSslCertificatePending ) {
			toast.info( __( 'Certificate in Progress' ), {
				description: __(
					'Your free SSL certificate is being issued for this domain'
				),
			} );
		}
	}, [ isSslCertificatePending, toast ] );
};
