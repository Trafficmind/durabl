import { useIsFetching } from '@tanstack/react-query';
import { CONSENT_COPY } from 'lib/consentCopy';
import { useScrollToHash } from 'hooks/useScrollToHash';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { useLicenseQuery } from 'hooks/useLicense';
import { knownWithoutAccount } from 'lib/accountConsent';
import {
	useCustomerAgreementsQuery,
	useUpdateCustomerAgreementMutation,
	useMetricStatusQuery,
	useUpdateMetricStatusMutation,
	useFirewallStatusQuery,
} from '../../../hooks/useCustomerAgreementsApi';
import { PRIVACY_SECTION_ID } from '../../../../sections';
import { ipReputationBadge } from './ipReputationBadge';

// Consent agreements backed by ConsentService (one option, audit-trailed). Their
// names and descriptions are `lib/consentCopy`.
// In the design's order: remote malware analysis, the other stored consents,
// then data collection (appended below).
const CONSENT_AGREEMENTS = [
	{ key: 'file_audit', ...CONSENT_COPY.file_audit },
	{ key: 'geo_ip', ...CONSENT_COPY.geo_ip },
	{ key: 'log_sharing', ...CONSENT_COPY.log_sharing },
	{ key: 'vulnerability_scan', ...CONSENT_COPY.vulnerability_scan },
	{ key: 'site_reputation', ...CONSENT_COPY.site_reputation },
	{ key: 'proxy_detection', ...CONSENT_COPY.proxy_detection },
	// Read only by a site without an account: a connected one makes the lookup
	// under its account, so the row is offered only while the site is known not
	// to be connected. Its stored value is kept on a connect and shows again
	// after a disconnect.
	{
		key: 'breached_passwords',
		...CONSENT_COPY.breached_passwords,
		withoutAccountOnly: true,
	},
	// Likewise read only without an account.
	{
		key: 'site_latency',
		...CONSENT_COPY.site_latency,
		withoutAccountOnly: true,
	},
	{
		key: 'ip_blacklist',
		...CONSENT_COPY.ip_blacklist,
		showsLayerState: true,
	},
];

// The one consent whose value does not live in the consent option:
// the flag is `durabl_metric_status`, read on every request and mirrored from
// the panel once a zone is bound, so it is read and written through its own query
// while `ConsentService` records the change (see `Service/ConsentService.php`). Its
// name and description are `lib/consentCopy` too, shared with the Dashboard's dialog.
const METRICS_KEY = 'metric_status';
const METRICS_META = {
	key: METRICS_KEY,
	...CONSENT_COPY[ METRICS_KEY ],
};

// A row's marker: for the IP reputation row, once granted, where the layer it
// switched on stands. Not a gate: the switch stays usable either way.
// Cached reads only: the Settings page's account cards own these requests.
const PASSIVE_STATUS = { enabled: false };
const PASSIVE_LICENSE = { refetchOnMount: false };

const agreementBadge = ( { showsLayerState, granted, layerState } ) => {
	if ( showsLayerState && granted ) {
		return ipReputationBadge( layerState );
	}
	return null;
};

export const useCustomerAgreements = () => {
	const consentQuery = useCustomerAgreementsQuery();
	const consentMutation = useUpdateCustomerAgreementMutation();
	const metricQuery = useMetricStatusQuery();
	const metricMutation = useUpdateMetricStatusMutation();
	const firewallQuery = useFirewallStatusQuery();
	const { data: status } = useInstallationStatusQuery( PASSIVE_STATUS );
	const { data: license } = useLicenseQuery( PASSIVE_LICENSE );
	const withoutAccount = knownWithoutAccount( { status, license } );
	// Every read on the page, not only this card's: the Subscription and Domain
	// cards above grow when theirs land, and a `#privacy` scroll taken before that
	// leaves the card below where it landed.
	const fetching = useIsFetching();
	// A link to `#privacy` (the Dashboard checklist, the country-detection
	// notice) scrolls here once the rows are drawn and the cards above have
	// stopped changing height.
	const landing = useScrollToHash(
		PRIVACY_SECTION_ID,
		! consentQuery.isLoading && ! metricQuery.isLoading && 0 === fetching
	);

	// A consent nobody has read must not render as a confirmed "off": these are the
	// records of what the operator agreed to send, so a failed REST read showing the
	// switches in the off position reads as a guarantee nothing leaves the site. Each
	// row carries its own `unknown` because the reads are independent — the consent
	// option and the data-collection flag fail separately
	// (`Toggle`'s `unknown`, the same third state `OWASPConfiguration` and
	// `HttpsTlsConnectionsCard` already use).
	const consentUnknown = consentQuery.isLoading || consentQuery.isError;
	const metricUnknown = metricQuery.isLoading || metricQuery.isError;

	// Optimistic toggles: success is silent, and failures roll back the cache
	// (in the mutation's onError) and surface via the global mutation error toast.
	// A row whose value never arrived writes nothing — the click would send the
	// negation of a value that was never read. The rows carry that as `disabled`
	// too, so the switch never invites the click; this stays as the guard for a
	// caller that renders the rows without it.
	const handleToggle = ( key ) => {
		if ( METRICS_KEY === key ) {
			if ( metricUnknown ) {
				return;
			}

			metricMutation.mutate( ! Boolean( metricQuery.data?.status ) );
			return;
		}

		if ( consentUnknown ) {
			return;
		}

		consentMutation.mutate( {
			agreement: key,
			granted: ! Boolean( consentQuery.data?.[ key ]?.granted ),
		} );
	};

	const agreements = [
		...CONSENT_AGREEMENTS.filter(
			( { withoutAccountOnly } ) => ! withoutAccountOnly || withoutAccount
		).map( ( { showsLayerState, withoutAccountOnly, ...item } ) => ( {
			...item,
			granted: Boolean( consentQuery.data?.[ item.key ]?.granted ),
			unknown: consentUnknown,
			// `unknown` folds into the write precondition: without it the switch stays
			// focusable and clickable while `handleToggle` refuses it, which is a control
			// that answers a click with nothing at all. Its twin on the same flag —
			// Visitor Sessions' `InfoToggle` — disables on `unknown` for that reason.
			disabled: consentMutation.isPending || consentUnknown,
			badge: agreementBadge( {
				showsLayerState,
				granted: Boolean( consentQuery.data?.[ item.key ]?.granted ),
				layerState: firewallQuery.data?.ip_blacklist_state,
			} ),
			// A working layer is not a warning; every other marker is.
			badgeTone:
				showsLayerState &&
				'ready' === firewallQuery.data?.ip_blacklist_state
					? 'accent'
					: undefined,
		} ) ),
		{
			...METRICS_META,
			granted: Boolean( metricQuery.data?.status ),
			unknown: metricUnknown,
			disabled: metricMutation.isPending || metricUnknown,
			badge: null,
		},
	];

	// No `error` here: both reads are queries, and a failed query is the page
	// banner's to report (`components/PageErrorBanner`) — this card printing the
	// same sentence again put two red blocks on one screen. The rows' `unknown`
	// is what keeps the switches themselves from answering for it.
	return {
		agreements,
		// The `#privacy` landing: the card's ref, and whether it was just landed on.
		landing,
		handleToggle,
	};
};
