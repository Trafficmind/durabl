import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { __ } from 'lib/i18n';
import { menuPageUrl } from 'lib/adminMenu';
import { isPendingEdge, pendingEdgeNote } from 'lib/pendingEdge';
import { queryKeys } from 'lib/queryKeys';
import { vettedErrorMessage } from 'lib/apiError';
import { CONSENT_COPY } from 'lib/consentCopy';
import { useToast } from 'components/Toast';
import { useOnboardingQuery } from 'hooks/useOnboardingApi';
import { useWafEnforcementQuery } from 'hooks/useWafEnforcement';
import {
	useScanStatusQuery,
	useStartScanMutation,
} from 'hooks/useScanStatusApi';
import {
	useApplySetupStepMutation,
	useSetupExtrasQuery,
} from '../../../hooks/useSetupApi';
import {
	useCustomerAgreementsQuery,
	useUpdateCustomerAgreementMutation,
} from '../../../hooks/useCustomerAgreementsApi';
import {
	ESSENTIAL_HEADERS_SECTION_ID,
	SCAN_REPORTS_SECTION_ID,
} from '../../../../sections';
import { BRUTE_FORCE_ANCHOR } from '../../../../../login-security/settings/components/BruteForceSettingsCard/anchor';
import { TWO_FACTOR_SETTINGS_ANCHOR } from '../../../../../login-security/settings/components/TwoFactorSettingsCard/anchor';
import { SettingsTabs } from '../../../../tabs';
import { useFormDirty } from 'components/UnsavedChanges';
import { HeaderPolicies } from '../../../../headers/headerKinds';
import { headerFormId } from '../../../../headers/securityHeaders';
import {
	DetectionOutcomes,
	FirewallOutcomes,
	firewallOutcome,
	ipDetectionNeedsPage,
	scanRunning,
	securityHeadersRefused,
	SetupSteps,
	setupChecklist,
	stepControl,
	stepStatus,
} from '../../../setupChecklist';

const { adminUrls = {} } = window.durabl ?? {};

// A server-built URL with the anchor the page scrolls to on arrival.
const withHash = ( url, hash ) => ( url ? `${ url }#${ hash }` : null );

// What a detection run here reports, by its outcome. Every string translated up
// front and chosen by key, never by a ternary between two `__()` calls.
const DETECTION_TOAST = {
	[ DetectionOutcomes.DETECTED ]: {
		type: 'success',
		message: __( 'Visitor IP address detected' ),
		description: null,
	},
	[ DetectionOutcomes.NOT_FOUND ]: {
		type: 'warning',
		message: __( 'Visitor IP address not detected' ),
		description: __(
			'No request header carries the visitor IP address. Open IP Detection before you rely on IP rules or rate limits.'
		),
	},
	[ DetectionOutcomes.UNAVAILABLE ]: {
		type: 'warning',
		message: __( 'Visitor IP detection could not run' ),
		description: __(
			'The visitor IP could not be detected from here. Open IP Detection to try again.'
		),
	},
};

// The visitor-IP step's action: run the detection here, or open its page once
// a detection found nothing. Chosen by key, like the toasts above.
const IP_ACTION = {
	run: __( 'Check' ),
	page: __( 'Review' ),
};

const OPEN_IP_DETECTION = __( 'Open IP Detection' );

// What a firewall action here reports, by `firewallOutcome()`. The pending-edge
// note is `lib/pendingEdge`'s own line, per site or per network.
const FIREWALL_TOAST = {
	[ FirewallOutcomes.APPLIED ]: {
		type: 'success',
		message: __( 'Firewall set to Blocking' ),
	},
	[ FirewallOutcomes.PENDING_EDGE ]: {
		type: 'info',
		message: __( 'Firewall set to Blocking' ),
	},
	[ FirewallOutcomes.SAVED ]: {
		type: 'info',
		message: __( 'Firewall mode saved' ),
	},
};

// The two-factor step's action: set it up on the account's own 2FA tab, or,
// where setup is closed (2FA off installation-wide, or a role policy that does
// not allow this account to set it up), review that on Login Security → Settings,
// landing on its two-factor card.
const TWO_FACTOR_ACTION = {
	setup: __( 'Set up' ),
	policy: __( 'Review' ),
};

// What a step's chevron is named by: the place it opens, not the step's title.
export const CHEVRON_LABEL = {
	[ SetupSteps.TWO_FACTOR ]: __( 'Open two-factor authentication' ),
	[ SetupSteps.BRUTE_FORCE ]: __( 'Open brute force protection settings' ),
	[ SetupSteps.FIREWALL ]: __( 'Open firewall settings' ),
	[ SetupSteps.IP_DETECTION ]: OPEN_IP_DETECTION,
	[ SetupSteps.FIRST_SCAN ]: __( 'Open Vulnerability Scanner' ),
	[ SetupSteps.SCAN_REPORTS ]: __( 'Open scan report email settings' ),
	[ SetupSteps.SECURITY_HEADERS ]: __(
		'Open essential security headers settings'
	),
};

// A security headers step the essential policy's rules refused: a ticked row
// the step does not touch holds a value the server refuses.
const HEADERS_REFUSED = __( 'Recommended security headers not turned on' );
const HEADERS_REFUSED_DESCRIPTION = __(
	'A header ticked on Security headers has a value that is not supported. Correct it or untick it, then try again.'
);
const OPEN_SECURITY_HEADERS = __( 'Open Security headers' );
// Why "Turn on" waits: the essential headers card holds an edit, which the
// step's answer would replace.
const HEADERS_DRAFT_OPEN = __(
	'Save or discard your changes on Security headers first'
);

const SCAN_STARTED = __( 'Scan started' );
const VIEW_SCAN = __( 'View scan' );

/**
 * Settings → General's Getting started checklist: each step's copy, whether it
 * is done, which control its row ends with, and what its action does. Brute
 * force protection, the firewall, visitor IP detection and the recommended
 * security headers are switched on right here (`POST /settings/setup/{step}`),
 * the IP reputation consent has its switch here as well as on Privacy and data
 * (`PUT /consent/ip_blacklist`, one query key, so the two never disagree),
 * and the first scan starts here (`POST /scanner/runs`); two-factor
 * authentication and scan report emails need the operator's input, so they open
 * their page or tab — Login Security → Settings for 2FA while this account
 * cannot set it up.
 *
 * @param {Object}   props
 * @param {Function} props.onOpenTab opens a Settings tab
 */
export const useSetupChecklist = ( { onOpenTab } ) => {
	const queryClient = useQueryClient();
	const toast = useToast();
	const onboarding = useOnboardingQuery();
	const extras = useSetupExtrasQuery();
	const bruteForce = useApplySetupStepMutation( {
		successToast: __( 'Brute force protection enabled' ),
	} );
	// The firewall and the detection report their own toasts, which depend on
	// what the action found.
	const firewall = useApplySetupStepMutation();
	const ipDetection = useApplySetupStepMutation();
	// The rules' refusal is reported here, with a way to the tab that can
	// correct it; every other failure is the shared error toast's.
	const securityHeaders = useApplySetupStepMutation( {
		successToast: __( 'Recommended security headers turned on' ),
		skipErrorToast: securityHeadersRefused,
	} );
	// An edit on the essential headers card would be replaced by the policy the
	// step writes (the card reseeds from the re-read), so the step waits for it.
	const headersDraftOpen = useFormDirty(
		headerFormId( HeaderPolicies.ESSENTIAL )
	);
	const startScan = useStartScanMutation();
	// The IP reputation consent: the same read and write as Privacy and data's row.
	const consents = useCustomerAgreementsQuery();
	const consent = useUpdateCustomerAgreementMutation();
	const { data: enforcement } = useWafEnforcementQuery();
	const { data: scanStatus } = useScanStatusQuery( {
		scanActive: startScan.isPending,
	} );
	// The outcome of the detection run on this screen, if any.
	const [ ipOutcome, setIpOutcome ] = useState( null );
	// The step whose action was used last, until its chevron takes the focus.
	const actedOn = useRef( null );

	// A scan finishing may finish the first-scan step, and nothing but the scan
	// status says so: the same cached query the scan pages poll, so watching it
	// costs no request. Only a run ending re-reads the onboarding status; one
	// starting cannot finish the step.
	const running = scanRunning( scanStatus );
	const wasRunning = useRef( running );
	useEffect( () => {
		if ( wasRunning.current && ! running ) {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.onboarding(),
			} );
		}
		wasRunning.current = running;
	}, [ running, queryClient ] );

	const { rows, done, total, percent } = setupChecklist(
		onboarding.data?.steps,
		extras.data,
		consents.data
	);

	// Read once: the admin menu does not change while the page is open.
	const loginSecurity = useMemo(
		() => ( {
			twoFactor: menuPageUrl( document, 'durabl-login-security', {
				subpage: 'my-2fa',
			} ),
			settings: menuPageUrl( document, 'durabl-login-security', {
				subpage: 'settings',
			} ),
		} ),
		[]
	);

	const ipDetectionUrl = withHash(
		adminUrls.ipDetection,
		'current-detection'
	);

	const detect = () =>
		ipDetection.mutate( SetupSteps.IP_DETECTION, {
			onSuccess: ( data ) => {
				const outcome = data?.outcome?.ip_detection ?? null;
				setIpOutcome( outcome );
				const notice = DETECTION_TOAST[ outcome ];
				if ( ! notice ) {
					return;
				}
				const leadsToPage =
					DetectionOutcomes.DETECTED !== outcome && ipDetectionUrl;
				toast[ notice.type ]( notice.message, {
					description: notice.description,
					action: leadsToPage
						? {
								label: OPEN_IP_DETECTION,
								onClick: () =>
									window.location.assign( ipDetectionUrl ),
						  }
						: undefined,
				} );
			},
		} );

	// Where the Block mode runs is read at the click, like the Dashboard's apply.
	const enableFirewall = () =>
		firewall.mutate( SetupSteps.FIREWALL, {
			onSuccess: () => {
				const notice =
					FIREWALL_TOAST[
						firewallOutcome(
							enforcement,
							isPendingEdge( enforcement )
						)
					];
				const description = pendingEdgeNote( enforcement );
				toast[ notice.type ](
					notice.message,
					description ? { description } : undefined
				);
			},
		} );

	const turnOnHeaders = () =>
		securityHeaders.mutate( SetupSteps.SECURITY_HEADERS, {
			onError: ( error ) => {
				if ( ! securityHeadersRefused( error ) ) {
					return;
				}
				toast.error( HEADERS_REFUSED, {
					description:
						vettedErrorMessage( error ) ??
						HEADERS_REFUSED_DESCRIPTION,
					action: {
						label: OPEN_SECURITY_HEADERS,
						onClick: () =>
							onOpenTab(
								SettingsTabs.HEADERS,
								ESSENTIAL_HEADERS_SECTION_ID
							),
					},
				} );
			},
		} );

	const runScan = () =>
		startScan.mutate( undefined, {
			// The scanner page drives a run whose background worker stalls; this
			// screen does not, so the toast leads there.
			onSuccess: () =>
				toast.success(
					SCAN_STARTED,
					adminUrls.scan
						? {
								action: {
									label: VIEW_SCAN,
									onClick: () =>
										window.location.assign(
											adminUrls.scan
										),
								},
						  }
						: undefined
				),
		} );

	const ipOnPage = ipDetectionNeedsPage( onboarding.data?.steps, ipOutcome );
	const scanning = startScan.isPending || running;
	// After a confirmed Block the row stays busy until the re-read onboarding
	// status settles, so a second click cannot repeat the upstream write.
	const firewallBusy =
		firewall.isPending || ( firewall.isSuccess && onboarding.isFetching );
	// Neither action starts while the other is in flight.
	const detectionRunning = ipDetection.isPending;
	// Like the firewall, a confirmed detection that leaves "Check" on the row
	// holds it until the re-read onboarding status settles, so a second click
	// cannot start another run.
	const detectionBusy =
		detectionRunning ||
		( ! ipOnPage && ipDetection.isSuccess && onboarding.isFetching );
	const twoFactorOpen = Boolean( extras.data?.two_factor_available );
	// A consent never read is neither on nor off: the switch shows the third
	// state and writes nothing, as on Privacy and data.
	const consentUnknown = consents.isLoading || consents.isError;
	const ipReputationOn = true === consents.data?.ip_blacklist?.granted;

	const steps = {
		[ SetupSteps.TWO_FACTOR ]: {
			title: __( 'Set up two-factor authentication' ),
			description: __(
				'Add a second verification step so a password alone cannot access your account'
			),
			action: TWO_FACTOR_ACTION[ twoFactorOpen ? 'setup' : 'policy' ],
			href: twoFactorOpen
				? loginSecurity.twoFactor
				: withHash(
						loginSecurity.settings,
						TWO_FACTOR_SETTINGS_ANCHOR
				  ),
		},
		[ SetupSteps.BRUTE_FORCE ]: {
			title: __( 'Set up brute-force protection' ),
			description: __(
				'Temporarily block IP addresses after repeated failed sign-ins. Configure limits under Login Security.'
			),
			action: __( 'Enable' ),
			onAction: () => bruteForce.mutate( SetupSteps.BRUTE_FORCE ),
			busy: bruteForce.isPending,
			// Done, it leads to the limits in Login Security.
			href: withHash( loginSecurity.settings, BRUTE_FORCE_ANCHOR ),
		},
		[ SetupSteps.FIREWALL ]: {
			title: __( 'Enable the firewall' ),
			description: __(
				'Blocking mode rejects requests matching configured OWASP rules. Detection mode records matches without blocking.'
			),
			action: __( 'Enable' ),
			onAction: enableFirewall,
			busy: firewallBusy,
			disabled: detectionRunning,
			// The WAF Rules tab's "WAF mode" card scrolls itself into view.
			href: withHash( adminUrls.waf, 'owasp-mode' ),
		},
		[ SetupSteps.IP_DETECTION ]: {
			title: __( 'Check client IP detection' ),
			description: __(
				'Verify that visitor IP addresses are detected correctly, especially behind proxies or CDNs. Incorrect detection can block legitimate visitors. The check sends your site address to Trafficmind.'
			),
			// A detection that found nothing leaves the step with its page, which
			// shows the detected IP and the controls that fix it.
			action: IP_ACTION[ ipOnPage ? 'page' : 'run' ],
			onAction: ipOnPage ? undefined : detect,
			busy: detectionBusy,
			busyLabel: __( 'Checking…' ),
			disabled: firewallBusy,
			href: ipDetectionUrl,
		},
		[ SetupSteps.IP_REPUTATION ]: {
			title: __( 'Turn on IP reputation protection' ),
			description: CONSENT_COPY.ip_blacklist.description,
			// Disabled only while the consent is unread: a save in flight is
			// ignored instead, so the focused switch keeps the focus (the card's
			// rule, see SetupChecklist.jsx's ActionButton).
			toggle: {
				active: ipReputationOn,
				unknown: consentUnknown,
				disabled: consentUnknown,
				label: CONSENT_COPY.ip_blacklist.label,
				onClick: () => {
					if ( consentUnknown || consent.isPending ) {
						return;
					}
					consent.mutate( {
						agreement: 'ip_blacklist',
						granted: ! ipReputationOn,
					} );
				},
			},
		},
		[ SetupSteps.FIRST_SCAN ]: {
			title: __( 'Run your first security scan' ),
			description: __(
				'Scan site files, plugins and themes for malware and known vulnerabilities'
			),
			action: __( 'Run scan' ),
			onAction: runScan,
			busy: scanning,
			busyLabel: __( 'Scanning…' ),
			href: adminUrls.scan ?? null,
			// "Run scan" over an unread scan status could start a second run.
			ready: undefined !== scanStatus,
		},
		[ SetupSteps.SCAN_REPORTS ]: {
			title: __( 'Get scan reports by email' ),
			description: __(
				'Choose scan report recipients and delivery frequency'
			),
			action: __( 'Configure' ),
			onClick: () =>
				onOpenTab(
					SettingsTabs.NOTIFICATIONS,
					SCAN_REPORTS_SECTION_ID
				),
		},
		[ SetupSteps.SECURITY_HEADERS ]: {
			title: __( 'Turn on recommended security headers' ),
			description: __(
				'Enable recommended headers to reduce content-type sniffing, clickjacking and information leakage. Review them under Security headers.'
			),
			action: __( 'Turn on' ),
			onAction: turnOnHeaders,
			busy: securityHeaders.isPending,
			disabled: headersDraftOpen,
			reason: headersDraftOpen ? HEADERS_DRAFT_OPEN : undefined,
			// Done, it opens Security headers on the essential headers card.
			onClick: () =>
				onOpenTab( SettingsTabs.HEADERS, ESSENTIAL_HEADERS_SECTION_ID ),
		},
	};

	const merged = rows.map( ( row ) => {
		const step = steps[ row.key ];
		return {
			...row,
			...step,
			// A step with a switch never ends with a chevron.
			chevronLabel: step.toggle
				? undefined
				: CHEVRON_LABEL[ row.key ] ?? step.title,
			onAction:
				step.onAction &&
				( () => {
					actedOn.current = row.key;
					step.onAction();
				} ),
			// Its action just finished the step, and its button left with the
			// focus: the chevron that replaces it takes the focus over.
			chevronRef: ( node ) => {
				if ( ! node || actedOn.current !== row.key ) {
					return;
				}
				actedOn.current = null;
				const active = node.ownerDocument.activeElement;
				if ( ! active || active === node.ownerDocument.body ) {
					node.focus();
				}
			},
			// An open step whose action waits on a read of its own is not known
			// either: nothing is offered until it answers.
			known: row.known && ( row.done || false !== step.ready ),
			// Why a waiting action waits, shown only while it is offered.
			reason: row.known && ! row.done ? step.reason : undefined,
		};
	} );

	return {
		done,
		total,
		percent,
		// Each step with its copy and handlers, what its mark says and which
		// control its row ends with.
		rows: merged.map( ( step ) => ( {
			...step,
			status: stepStatus( step ),
			control: stepControl( step ),
		} ) ),
		// What a running step's button reads, for the card's live region.
		status:
			merged.find( ( row ) => row.known && ! row.done && row.busy )
				?.busyLabel ?? '',
	};
};
