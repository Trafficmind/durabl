/**
 * The setup drawer's checklist (design "Set up Durabl", TM-3472): nine steps in
 * four groups, each done from the signal its own control writes, plus the
 * additional protection offered beside them. Pure, so it is tested without a
 * render; every text is the drawer's (`drawerCopy.js`).
 *
 * Three steps are the onboarding status's (`GET /onboarding`), five the setup
 * flags' (`GET /settings/setup`: own 2FA, administrators' 2FA, brute force,
 * hardening, headers), and the upload check reads its own screen
 * (`GET /scanner/upload-validation`). A source that has not answered, or whose
 * read failed, leaves its step unknown: counted as not done, offering only its
 * link.
 */

// `OnboardingService::STEP_*`, the steps read off `GET /onboarding`.
export const OnboardingStepKeys = {
	OWASP: 'owasp_block',
	IP_DETECTION: 'ip_detection',
	FIRST_SCAN: 'first_scan',
	CONNECT: 'connect',
};

export const SetupDrawerSteps = {
	IP_DETECTION: 'ip_detection',
	FIREWALL: 'firewall',
	TWO_FACTOR: 'two_factor',
	ADMIN_TWO_FACTOR: 'admin_two_factor',
	BRUTE_FORCE: 'brute_force',
	HARDENING: 'site_hardening',
	SECURITY_HEADERS: 'security_headers',
	FIRST_SCAN: 'first_scan',
	UPLOAD_CHECK: 'upload_check',
};

export const SetupDrawerGroups = {
	FIREWALL: 'firewall',
	SIGN_IN: 'sign_in',
	HARDENING: 'hardening',
	MONITORING: 'monitoring',
};

// What a pending step's button does: a one-click write, or a scan.
export const StepActions = {
	APPLY: 'apply',
	SCAN: 'scan',
};

// The additional protection rows, in the design's order.
export const AdditionalKeys = {
	CONNECT: 'connect',
	RECONNECT: 'reconnect',
	EDGE: 'edge',
	CDN: 'cdn',
	FILE_SECURITY: 'file_security',
};

// The anchors each step lands on, owned by the page that draws them.
const ANCHORS = {
	[ SetupDrawerSteps.IP_DETECTION ]: 'current-detection',
	[ SetupDrawerSteps.FIREWALL ]: 'owasp-mode',
	[ SetupDrawerSteps.ADMIN_TWO_FACTOR ]: 'sign-in-overview',
	[ SetupDrawerSteps.BRUTE_FORCE ]: 'brute-force',
	[ SetupDrawerSteps.HARDENING ]: 'site-hardening',
	[ SetupDrawerSteps.SECURITY_HEADERS ]: 'essential-headers',
	[ SetupDrawerSteps.FIRST_SCAN ]: 'scan-type',
	[ SetupDrawerSteps.UPLOAD_CHECK ]: 'upload-check',
	twoFactorSettings: 'two-factor',
	twoFactorSetup: 'two-factor-setup',
	[ AdditionalKeys.CONNECT ]: 'connection',
	[ AdditionalKeys.RECONNECT ]: 'connection',
	[ AdditionalKeys.EDGE ]: 'edge-protection',
	[ AdditionalKeys.CDN ]: 'cdn',
	[ AdditionalKeys.FILE_SECURITY ]: 'file-security',
};

const withHash = ( url, hash ) => ( url && hash ? `${ url }#${ hash }` : url );

const onboardingStep = ( steps, key ) =>
	Array.isArray( steps )
		? steps.find( ( step ) => step?.key === key )
		: undefined;

/**
 * Administrators without an active second factor, as `GET /settings/setup`
 * counts them (the network's on a network): `null` while it read no count (a
 * large installation) or there is no administrator.
 *
 * @param {?{missing: number, total: number}} [count] `admins_without_two_factor`
 * @return {?{without: number, total: number}} the count
 */
export const adminsWithoutTwoFactor = ( count ) => {
	const total = Number( count?.total );
	if ( ! Number.isFinite( total ) || total < 1 ) {
		return null;
	}
	return {
		without: Math.max( 0, Number( count.missing ) || 0 ),
		total,
	};
};

/**
 * The nine steps, in the design's order, each with its group, whether its
 * source answered, whether it is done, the button a pending one offers and the
 * place its title and chevron open.
 *
 * @param {Object}  sources
 * @param {Array}   [sources.onboarding]  `GET /onboarding`'s `steps`
 * @param {Object}  [sources.extras]      `GET /settings/setup`
 * @param {Object}  [sources.upload]      `GET /scanner/upload-validation`
 * @param {string}  [sources.owaspMode]   the OWASP mode the local firewall runs
 *                                        (`GET /onboarding`'s `running`)
 * @param {boolean} [sources.scanRunning] a scan runs now
 * @param {Object}  urls                  server-built page URLs: `ipDetection`,
 *                                        `waf`, `myTwoFactor`, `loginSettings`,
 *                                        `hardening`, `headers`, `scan`,
 *                                        `scanSettings`
 * @return {Array<Object>} the steps
 */
export const buildSetupSteps = ( sources, urls ) => {
	const {
		onboarding,
		extras,
		upload,
		owaspMode,
		scanRunning = false,
	} = sources;
	const fromOnboarding = Array.isArray( onboarding );
	const fromExtras = Boolean( extras );
	const toEnable = Array.isArray( extras?.hardening_to_enable )
		? extras.hardening_to_enable
		: [];
	const twoFactorOpen = Boolean( extras?.two_factor_available );
	const twoFactorOn = Boolean( extras?.two_factor_enabled );

	const steps = [
		{
			key: SetupDrawerSteps.IP_DETECTION,
			group: SetupDrawerGroups.FIREWALL,
			known: fromOnboarding,
			done: Boolean(
				onboardingStep( onboarding, OnboardingStepKeys.IP_DETECTION )
					?.done
			),
			action: null,
			href: withHash( urls.ipDetection, ANCHORS.ip_detection ),
		},
		{
			key: SetupDrawerSteps.FIREWALL,
			group: SetupDrawerGroups.FIREWALL,
			known: fromOnboarding,
			done: Boolean(
				onboardingStep( onboarding, OnboardingStepKeys.OWASP )?.done
			),
			action: StepActions.APPLY,
			href: withHash( urls.waf, ANCHORS.firewall ),
			// Off, not Detection only: the pending line says which.
			off: 'off' === owaspMode,
		},
		{
			key: SetupDrawerSteps.TWO_FACTOR,
			group: SetupDrawerGroups.SIGN_IN,
			known: fromExtras,
			done: Boolean( extras?.two_factor ),
			action: null,
			// Setup is closed to this account (2FA off, or a role policy): the
			// 2FA card on Login Security → Settings says why.
			href: twoFactorOpen
				? withHash( urls.myTwoFactor, ANCHORS.twoFactorSetup )
				: withHash( urls.loginSettings, ANCHORS.twoFactorSettings ),
		},
		{
			key: SetupDrawerSteps.ADMIN_TWO_FACTOR,
			group: SetupDrawerGroups.SIGN_IN,
			known: fromExtras,
			done: Boolean( extras?.admin_two_factor ),
			// With 2FA off installation-wide requiring it finishes nothing: the
			// 2FA card on Login Security → Settings is where it is turned on.
			action: twoFactorOn ? StepActions.APPLY : null,
			href: withHash(
				urls.loginSettings,
				twoFactorOn
					? ANCHORS.admin_two_factor
					: ANCHORS.twoFactorSettings
			),
			count: adminsWithoutTwoFactor( extras?.admins_without_two_factor ),
		},
		{
			key: SetupDrawerSteps.BRUTE_FORCE,
			group: SetupDrawerGroups.SIGN_IN,
			known: fromExtras,
			done: Boolean( extras?.brute_force ),
			action: StepActions.APPLY,
			href: withHash( urls.loginSettings, ANCHORS.brute_force ),
		},
		{
			key: SetupDrawerSteps.HARDENING,
			group: SetupDrawerGroups.HARDENING,
			known: fromExtras,
			done: Boolean( extras?.site_hardening ),
			action: StepActions.APPLY,
			href: withHash( urls.hardening, ANCHORS.site_hardening ),
			count: toEnable.length,
		},
		{
			key: SetupDrawerSteps.SECURITY_HEADERS,
			group: SetupDrawerGroups.HARDENING,
			known: fromExtras,
			done: Boolean( extras?.security_headers ),
			action: StepActions.APPLY,
			href: withHash( urls.headers, ANCHORS.security_headers ),
		},
		{
			key: SetupDrawerSteps.FIRST_SCAN,
			group: SetupDrawerGroups.MONITORING,
			known: fromOnboarding,
			done: Boolean(
				onboardingStep( onboarding, OnboardingStepKeys.FIRST_SCAN )
					?.done
			),
			action: StepActions.SCAN,
			busy: scanRunning,
			href: withHash( urls.scan, ANCHORS.first_scan ),
		},
		{
			key: SetupDrawerSteps.UPLOAD_CHECK,
			group: SetupDrawerGroups.MONITORING,
			known: Boolean( upload ),
			done: true === upload?.enabled,
			action: StepActions.APPLY,
			href: withHash( urls.scanSettings, ANCHORS.upload_check ),
		},
	];

	// A step offers its button only while it is known and still to do.
	return steps.map( ( step ) => ( {
		...step,
		action: step.known && ! step.done ? step.action : null,
	} ) );
};

/**
 * Steps done out of every step — the "N of 9" the banner, the drawer and the
 * Dashboard's button show. `known` is whether every source has answered, so
 * nothing claims a count the reads may still change.
 *
 * @param {Array} steps {@see buildSetupSteps}
 * @return {{done: number, total: number, known: boolean}} the progress
 */
export const setupProgress = ( steps ) => ( {
	done: steps.filter( ( step ) => step.done ).length,
	total: steps.length,
	known: steps.every( ( step ) => step.known ),
} );

/**
 * The steps grouped as the drawer lists them.
 *
 * @param {Array} steps {@see buildSetupSteps}
 * @return {Array<{key: string, steps: Array}>} the groups, in order
 */
export const groupSteps = ( steps ) =>
	Object.values( SetupDrawerGroups ).map( ( key ) => ( {
		key,
		steps: steps.filter( ( step ) => step.group === key ),
	} ) );

/**
 * The steps "Apply all" writes: every pending one-click step. The scan is left
 * out: it runs for minutes and has its own button.
 *
 * @param {Array} steps {@see buildSetupSteps}
 * @return {Array} the steps
 */
export const applicableSteps = ( steps ) =>
	steps.filter( ( step ) => StepActions.APPLY === step.action );

/**
 * The additional protection rows: connecting the account until it is
 * connected, then each plan the licence does not grant yet, linking to its card
 * on the Plans page. None while the licence is unread. While the panel rejects
 * the token, reconnecting alone: the licence then reads free whatever the site
 * holds, so a plan row would offer what may be bought already. No plan row while
 * the plan is another account's (a partner's key): that account changes it.
 *
 * @param {Object}  sources
 * @param {Array}   [sources.onboarding] `GET /onboarding`'s `steps`
 * @param {?Array}  [sources.features]   the licence's capabilities, `null` unread
 * @param {boolean} [sources.reconnect]  the panel rejects the token
 * @param {boolean} [sources.elsewhere]  the plan is another account's
 * @param {Object}  urls                 `settings` and `plans`
 * @return {Array<{key: string, href: string}>} the rows
 */
export const buildAdditional = (
	{ onboarding, features, reconnect = false, elsewhere = false },
	urls
) => {
	if ( reconnect ) {
		return [
			{
				key: AdditionalKeys.RECONNECT,
				href: withHash( urls.settings, ANCHORS.reconnect ),
			},
		];
	}
	const rows = [];
	const connect = onboardingStep( onboarding, OnboardingStepKeys.CONNECT );
	if ( connect && ! connect.done ) {
		rows.push( {
			key: AdditionalKeys.CONNECT,
			href: withHash( urls.settings, ANCHORS.connect ),
		} );
	}
	if ( ! Array.isArray( features ) || elsewhere ) {
		return rows;
	}
	// The capability each plan grants (`FeatureKeys`); Edge protection
	// includes the CDN.
	const plans = [
		[ AdditionalKeys.EDGE, [ 'edge' ] ],
		[ AdditionalKeys.CDN, [ 'cdn', 'edge' ] ],
		[ AdditionalKeys.FILE_SECURITY, [ 'file_inspection' ] ],
	];
	plans.forEach( ( [ key, grantedBy ] ) => {
		if ( ! grantedBy.some( ( feature ) => features.includes( feature ) ) ) {
			rows.push( { key, href: withHash( urls.plans, ANCHORS[ key ] ) } );
		}
	} );
	return rows;
};

/**
 * Whether a click on a row's link opens it in this tab: a plain primary click.
 * Ctrl, Cmd, Shift or Alt, or another button, opens it elsewhere, and the
 * drawer then stays open.
 *
 * @param {MouseEvent} event The link's click.
 * @return {boolean} Whether the page itself navigates.
 */
export const followsInPlace = ( event ) =>
	! event.defaultPrevented &&
	0 === event.button &&
	! event.metaKey &&
	! event.ctrlKey &&
	! event.shiftKey &&
	! event.altKey;

/**
 * The section a row's link names on the page already open: its hash when the
 * link differs from this page only by the hash, `null` when following it loads
 * another page (which lands on the section itself).
 *
 * @param {string} href    the link's URL
 * @param {string} current this page's URL
 * @return {?string} the hash, `#` included, or `null`
 */
export const hashOnThisPage = ( href, current ) => {
	let target;
	let here;
	try {
		target = new URL( href, current );
		here = new URL( current );
	} catch {
		return null;
	}
	const samePage =
		target.origin === here.origin &&
		target.pathname === here.pathname &&
		target.search === here.search;
	return samePage && target.hash.length > 1 ? target.hash : null;
};
