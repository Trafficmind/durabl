import { __, sprintf } from 'lib/i18n';
import { FeatureKeys } from 'lib/featureKeys';
import { useFeatureGate } from 'hooks/useFeatureGate';
import { useAddonFor } from 'hooks/useAddonCatalog';
import {
	useHeldByAnotherAccount,
	useReconnectRequired,
} from 'hooks/useLicense';

import { Button } from 'components/Button';
import { SetupBanner } from 'components/SetupBanner';
import { useSslCertificateOffer } from './hooks/useSslCertificateOffer';

export const SslCertificateOffer = () => {
	const { visible, steps, action } = useSslCertificateOffer();
	// A plan with ssl_tls already includes the certificate and only the steps
	// remain; without it the offer names the add-on granting it.
	// While the panel rejects the token the licence reads free whatever the site
	// holds, and a partner's plan is changed from that account: neither names an
	// add-on to get. The rejected token wins, as everywhere else.
	const { unlocked, loading } = useFeatureGate( FeatureKeys.SSL_TLS );
	const reconnect = useReconnectRequired();
	const elsewhere = useHeldByAnotherAccount();
	const addon = useAddonFor(
		unlocked || reconnect || elsewhere ? null : FeatureKeys.SSL_TLS
	);

	if ( ! visible || loading ) {
		return null;
	}

	// Every title is translated unconditionally and only the result is chosen,
	// so the minifier cannot fold the calls into one.
	const included = __( 'Complete setup to issue your free SSL certificate' );
	const named = addon
		? sprintf(
				/* translators: %s: add-on name, e.g. "Edge Protection". */
				__( 'The %s add-on includes a free SSL certificate' ),
				addon.name
		  )
		: '';
	const generic = __(
		'A paid Durabl plan is required for a free SSL certificate'
	);
	const rejected = __(
		"Trafficmind rejected this installation's connection token. Reconnect the account to restore cloud features."
	);
	const partner = __(
		'This site’s plan belongs to another Trafficmind account. Change it from that account.'
	);
	let title = generic;
	if ( reconnect ) {
		title = rejected;
	} else if ( unlocked ) {
		title = included;
	} else if ( elsewhere ) {
		title = partner;
	} else if ( named ) {
		title = named;
	}

	return (
		<SetupBanner
			ariaLabel={ __( 'Free SSL certificate' ) }
			stackBy="card"
			title={ title }
			description={ __(
				'Trafficmind automatically issues and renews Let’s Encrypt certificates, keeping your site secure with HTTPS without manual setup or maintenance'
			) }
			steps={ steps }
			action={
				action && (
					// Figma 10686:234345: the set's s, accent main.
					<Button href={ action.href }>{ action.label }</Button>
				)
			}
		/>
	);
};
