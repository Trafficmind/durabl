import { __, sprintf } from 'lib/i18n';
import { FeatureKeys } from 'lib/featureKeys';
import { feature } from 'lib/requirements';
import { useGate } from 'hooks/useFeatureGate';
import { useAddonFor } from 'hooks/useAddonCatalog';
import {
	useHeldByAnotherAccount,
	useReconnectRequired,
} from 'hooks/useLicense';
import { CircleAlertIcon } from 'assets/icons';
import { UpgradePremiumButton } from 'components/UpgradePremiumButton';

import styles from './styles.module.css';

/**
 * Standing notice over the Records tab while a zone is still bound without the
 * `edge` capability (an expired plan, a released seat or a plan without it —
 * nothing local tells which, so the copy names none): why the table has no write
 * controls, that the zone still answers for the domain, and that its records can
 * be exported before the nameservers are changed. Not an error — nothing failed
 * — so it is not an `ErrorBanner`; a failed read is reported by the table's own
 * empty state.
 *
 * @param {Object} root0
 * @param {string} root0.domainName the bound zone's name, when known.
 */
export const ZoneReadOnlyNotice = ( { domainName = '' } ) => {
	// Editing the records needs the edge capability, so the offer names the
	// add-on granting it. Passive: the DNS page already refreshes the license.
	const { reason, capability } = useGate( [ feature( FeatureKeys.EDGE ) ], {
		passive: true,
	} );
	// While the panel rejects the token the licence reads free whatever the site
	// holds (the button reconnects), and a partner's plan is changed from that
	// account (the button renders nothing): neither names an add-on.
	const reconnect = useReconnectRequired();
	const elsewhere = useHeldByAnotherAccount();
	const addon = useAddonFor(
		reconnect || elsewhere ? null : FeatureKeys.EDGE
	);
	// Both sentences are translated unconditionally and only the result is
	// chosen, so the minifier cannot fold the two calls into one.
	const forDomain = sprintf(
		/* translators: %s: the domain the Trafficmind zone answers for */
		__(
			'The Trafficmind zone for %s still exists and, unless you have changed its nameservers since, still answers for the domain. Its records are shown read-only — export a copy before you change the nameservers.'
		),
		domainName
	);
	const forSite = __(
		'The Trafficmind zone for this site still exists and, unless you have changed its nameservers since, still answers for the domain. Its records are shown read-only — export a copy before you change the nameservers.'
	);
	const named = addon
		? sprintf(
				/* translators: %s: add-on name, e.g. "Edge Protection". */
				__( 'Editing the records needs the %s add-on' ),
				addon.name
		  )
		: '';
	const generic = __(
		'Editing the records needs a plan that includes the edge network'
	);
	const rejected = __(
		"Trafficmind rejected this installation's connection token. Reconnect the account to restore cloud features."
	);
	const partner = __(
		'This site’s plan belongs to another Trafficmind account. Change it from that account.'
	);
	let offer = named || generic;
	if ( reconnect ) {
		offer = rejected;
	} else if ( elsewhere ) {
		offer = partner;
	}

	return (
		<section
			className={ styles.notice }
			aria-labelledby="tm-dns-readonly-title"
		>
			<CircleAlertIcon size={ 18 } className={ styles.icon } />
			<div className={ styles.text }>
				<p id="tm-dns-readonly-title" className={ styles.title }>
					{ __( 'Read-only DNS records' ) }
				</p>
				<p className={ styles.body }>
					{ domainName ? forDomain : forSite } { offer }
				</p>
			</div>
			<div className={ styles.action }>
				<UpgradePremiumButton
					reason={ reason ?? 'needsSubscription' }
					capability={ capability ?? FeatureKeys.EDGE }
				/>
			</div>
		</section>
	);
};
