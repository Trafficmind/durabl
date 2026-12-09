<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Hardening\CspLearning;
use Durabl\Plugin\LoginSecurity\CompromisedPasswordSignInGuard;
use Durabl\Plugin\LoginSecurity\GeneralPolicy;
use Durabl\Plugin\Service\ActionLogsService;
use Durabl\Plugin\Service\ActionLogsShipper;
use Durabl\Plugin\LoginSecurity\NewDeviceAlert;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaEmailVerification;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaPolicy;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopRecaptcha;
use Durabl\Plugin\Service\ConsentService;
use Durabl\Plugin\Service\LiveTrafficSettingsService;
use Durabl\Plugin\Service\LoginAttemptsService;
use Durabl\Plugin\Service\LoginFailuresReporter;
use Durabl\Plugin\Service\MetricLogsRetentionService;
use Durabl\Plugin\Service\RecaptchaStatsService;
use Durabl\Plugin\Tools\Analytics\AnalyticsTier;
use Durabl\Plugin\TwoFactor\TwoFactorService;
use Durabl\Plugin\Waf\Challenge\ChallengeService;
use Durabl\Plugin\Waf\LoginLimit\LockoutUnlock;
use Durabl\Plugin\Waf\LoginLimit\LoginLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * Suggested privacy-policy text for the site's own policy, contributed to core's
 * Privacy Settings postbox with `wp_add_privacy_policy_content()`.
 *
 * The handbook asks every plugin that collects, uses or stores visitor data — or
 * passes it to a third party — to offer text an administrator can paste into
 * their policy. This plugin does all three: the request log keeps a row per
 * request with the visitor's IP address, user agent and referer, and the service
 * is consulted about a visitor IP before a block.
 *
 * Three things about the shape of this class:
 *
 * - **It carries no {@see \Durabl\Plugin\Access\Scope} gate, because the
 *   screen that renders it is a site-admin screen.** Settings → Privacy lives in
 *   each blog's own admin and has no Network Admin counterpart, so
 *   `Scope::served_here( Scope::NETWORK )` is false exactly where the suggestion
 *   has to exist: a `NETWORK` gate would unregister it on the only screen that
 *   displays it. Note this is *not* about widening who can read the policy —
 *   core maps `manage_privacy_options` to `manage_network` on multisite
 *   (`wp-includes/capabilities.php`), so only a super administrator, browsing a
 *   blog's own admin, ever opens that screen.
 * - **Every retention figure is read from its owner, never restated.** A window
 *   quoted from memory would go stale the first time someone changed the
 *   setting, and a privacy policy that misstates retention is worse than one
 *   that omits it. The request-log window is an administrator-set option, the
 *   visitor-analytics one a constant, and the aggregate one the longest window
 *   {@see AnalyticsTier} keeps — so all three follow their source.
 * - **It describes what the plugin stores, not what the platform does with it.**
 *   The upstream side is the service's own privacy policy, linked from the
 *   external services disclosure; duplicating it here would create a second
 *   copy to keep in step.
 *
 * Keep this in agreement with the external services disclosure — the summary in
 * `readme.txt`'s External services section and the full description in
 * `external-services.pdf`, under the same item letters: they describe the same
 * data to two audiences — the site's visitors and wordpress.org's reviewers — so
 * a change to what the plugin collects belongs in all of them, and
 * `tests/Unit/PrivacyPolicyContentTest.php` pins the parts that can be checked
 * mechanically.
 */
class PrivacyPolicyContent {

	/** The name the suggestion is filed under in the Privacy Settings postbox. */
	private const PLUGIN_NAME = 'Durabl';

	public function register(): void {
		// admin_init is what the handbook names, and it matters: the postbox is
		// built on the Privacy Settings screen, so a suggestion added later than
		// this is simply not there when core renders it.
		add_action( 'admin_init', array( $this, 'add_content' ) );
	}

	public function add_content(): void {
		// `admin-ajax.php` fires `admin_init` too, and the plugin's own admin UI
		// makes dozens of `durabl_api` calls per screen through it. Building
		// the suggestion there costs four settings reads, the tier walk and a
		// `wp_kses_post()` pass over ~3KB of markup for a postbox that request
		// never renders.
		if ( wp_doing_ajax() ) {
			return;
		}

		wp_add_privacy_policy_content( self::PLUGIN_NAME, $this->suggested_text() );
	}

	/**
	 * The suggested text, as the paragraph markup core's postbox expects.
	 *
	 * Run through `wp_kses_post()` like core's own contributors do: the strings
	 * are ours, but they are translatable, and a translation is external input
	 * that must not be able to inject markup into an admin screen.
	 */
	private function suggested_text(): string {
		$request_log_days = LiveTrafficSettingsService::max_age_days();
		$analytics_days   = MetricLogsRetentionService::MAX_AGE_DAYS;
		$aggregate_days   = $this->aggregate_retention_days();

		$sections = array(
			'<p class="privacy-policy-tutorial">' . esc_html__(
				'This text is a starting point, not a finished policy: it describes what the plugin records by default, and you should edit it to match the settings you actually run and the law that applies to you.',
				'durabl'
			) . '</p>',

			'<h2>' . esc_html__( 'Security logging', 'durabl' ) . '</h2>',

			'<p>' . $this->logging_scope_sentence() . '</p>',

			'<p>' . esc_html__(
				'Each entry can include your IP address (and any forwarded-for address the server in front of this site reported), the address of the page you requested including any parameters in it, the referring page, your browser\'s user-agent string, the country your IP address is registered in, and — if you were signed in — your username and user ID. When a sign-in or password reset is refused because of repeated failed attempts, the entry also records the username that was entered.',
				'durabl'
			) . '</p>',

			$this->log_privacy_paragraph(),

			'<p>' . sprintf(
				/* translators: %d: number of days request log entries are kept. */
				esc_html__(
					'Log entries are deleted automatically after %d days, and sooner if the log reaches its size limit.',
					'durabl'
				),
				$request_log_days
			) . '</p>',

			// The same text in every learning state, so starting or ending a review never
			// marks the suggested policy as changed.
			'<p>' . sprintf(
				/* translators: %d: number of days after a review ends within which its reports are deleted. */
				esc_html__(
					'While this site reviews its Content Security Policy, your browser may report which other sites a page loaded resources from. Those reports hold the page address without its query string and the address of the other site; they do not hold your IP address, and they are deleted within %d days after the review ends.',
					'durabl'
				),
				CspLearning::RETENTION_DAYS
			) . '</p>',

			'<h2>' . esc_html__( 'Visitor statistics', 'durabl' ) . '</h2>',

			$this->page_performance_section( $analytics_days ),

			'<p>' . sprintf(
				/* translators: %d: number of days summarised traffic counts are kept. */
				esc_html__(
					'Alongside the logs, the site keeps counts summarised by hour and day — requests, page views, countries and the like — for up to %d days. Per-visitor counts in those summaries are keyed by a shortened one-way fingerprint of your IP address rather than by the address itself; because that fingerprint can be matched back to an address, the site still treats it as personal data. Where the firewall blocked some of your requests, the IP address itself is kept with those counts too, as the request log held it, so that the firewall reports can list the addresses blocked most often.',
					'durabl'
				),
				$aggregate_days
			) . '</p>',

			$this->cookie_section(),

			'<h2>' . esc_html__( 'What is shared with the Trafficmind service', 'durabl' ) . '</h2>',

			'<p>' . esc_html__(
				'This site uses the Durabl security plugin, which relies on Trafficmind, a hosted security service operated by TMN SA (Lausanne, Switzerland), so some data leaves the site.',
				'durabl'
			) . '</p>',

			$this->ip_reputation_section(),

			'<p>' . esc_html__(
				'If this site\'s hostname is served by the Trafficmind edge network, requests reach it before they reach this server, so the same connection data is processed there as well.',
				'durabl'
			) . '</p>',

			// External services item (o) (external-services.pdf, summarised in readme.txt)
			// discloses the same transfer; they change together.
			'<p>' . esc_html__(
				'If this site\'s domain is linked to a Trafficmind account, its firewall rules are copied to the service and kept in step with it — including the IP addresses and countries the access rules allow, block or challenge, and the notes added to them.',
				'durabl'
			) . '</p>',

			// External services item (k) (external-services.pdf, summarised in readme.txt)
			// discloses the same transfer; they change together.
			'<p>' . esc_html__(
				'When the site emails a security report or an alert, the copy for the owner of the connected Trafficmind account is sent through the service: the report — the site name and address and its figures, such as the scan time, the number of findings and a link to the report, or for a firewall report the IP addresses blocked most often with their country and network — or the alert — the site name and address, the kind of event and the facts it is about, such as the time, an IP address, an account name or the plugin affected — goes to the service, which emails it to the address of the Trafficmind account this site is connected to. On a paid plan with a domain linked to that account, the verified email addresses on the recipient list are sent with it, and the service emails each of them too. Otherwise every other verified address on the recipient list is mailed from this server by WordPress. A site that is not connected to an account sends everything from this server. When the service cannot take a report or an alert, this site sends it from this server instead, to the account owner and to the addresses it was for.',
				'durabl'
			) . '</p>',

			// External services item (k) (external-services.pdf, summarised in readme.txt)
			// discloses the same transfer; they change together.
			'<p>' . esc_html__(
				'Before an email address joins the recipient list, it is sent to the service with the IP address of the administrator who asks for the code, and the service emails that address a code to confirm it; the email shows that IP address. For this the site registers a key with the service, with or without a Trafficmind account, and sends that key with these requests and with the reports and alerts that name recipients. The service keeps a confirmed address under this site\'s key, and uses it only to email this site\'s reports and alerts, with no time limit: until an administrator removes it from the list or the recipient unsubscribes. Disconnecting this site from its Trafficmind account, connecting another account and deleting the plugin do not remove it from the service. On a site that may be a copy of the connected site, removing an address removes it from that site\'s list only. The exception is the WordPress administrator email address, which the plugin adds to the list when it is installed: it is not passed to the service for verification or delivery. Where the service emails the owner of the connected Trafficmind account and this is that owner\'s address, it receives the service\'s email. Otherwise this server emails it the reports and alerts, on a paid plan with a domain linked to a Trafficmind account too, until it is confirmed with a code like any other address; from then on it is emailed like any other confirmed address. Each email to a confirmed address on the recipient list links to a form on this site where a recipient can unsubscribe. The copy for the owner of the connected Trafficmind account has no such link, and neither has the copy the WordPress administrator email address receives before it is confirmed, nor any email from a site that may be a copy of the connected site. When the address entered there is a confirmed address on the list, other than the account owner\'s, that address and the IP address of the visitor who submits the form are sent to the service, which emails that address a code to confirm the request; the email shows that IP address and the time of the request. The service also keeps that IP address, or for IPv6 its network, with the code to limit repeated requests. Once the code is confirmed, the service deletes the address and this site removes it from the list.',
				'durabl'
			) . '</p>',

			// The city lookup of the alert addresses and the download of the country maps.
			'<p>' . esc_html__(
				'While country detection is switched on and this site is connected to a Trafficmind account, the IP addresses an alert or an email to an account holder is about — the address of a sign-in, a lockout, a banned address or a newly added passkey, and of the recent sign-in attempts and active sessions it lists — are sent to the service when the email is prepared, so that the email can name the city they are in. The full address is sent, even while this site shortens addresses in its logs. The service answers with the city, its region and its coordinates, which this site keeps for a day per address. The map of a new sign-in alert and of a new passkey email is a map of the country, which this site downloads from cdn.durabl.net when it prepares the email: that request names the country and, like every request WordPress makes, this site\'s address.',
				'durabl'
			) . '</p>',

			'<p>' . esc_html__(
				'A scan report sent through the service also includes up to 25 new findings with their severity, type, component, name, version and path when available, a vulnerability\'s advisory count, the version an update would install, the missing security header and the firewall state. A core-file alert includes the changed-file count, the WordPress version, the scan time and the report link, and up to 25 files with their severity, path, change kind, size and modified time when available. An alert that a rate limiting rule blocked an IP address includes that address with its country and network, the rule and the length of the ban, the browser and operating system families of the visitor (never the full user-agent string), and up to five recent requests from that address with their time, method, path and status code. While IP addresses are anonymized in the request log, the address is shortened and only the request that triggered the block is included.',
				'durabl'
			) . '</p>',

			'<p>' . esc_html__(
				'A report or alert email is kept in each recipient\'s mailbox for as long as they keep it: it is not removed when this site deletes the logs it was built from, and an erasure of personal data on this site does not reach it.',
				'durabl'
			) . '</p>',

			// External services item (k) (external-services.pdf, summarised in readme.txt)
			// discloses the same request; they change together.
			'<p>' . esc_html__(
				'The emails about this site — reports, alerts and emails to account holders, such as sign-in codes, whether this site sends them itself or the Trafficmind service sends them for it — load their header, country flags and icons from Durabl\'s image host, cdn.durabl.net, when the recipient opens them: the recipient\'s mail program, or its mail provider, then sends that host its IP address and user agent. The image addresses are the same for every site and carry no site, account or recipient data; a flag\'s address names its country. Until they are on that host, the header\'s logo and background and one status icon in an email this site sends itself are loaded from this site instead, so opening that email also sends this site that request. The maps and charts of a report this site sends itself are carried inside the message. WordPress turns an emoji in an email\'s text, such as one in a site name, into an image the recipient\'s mail program loads from WordPress.org.',
				'durabl'
			) . '</p>',

			// External services item (m) (external-services.pdf, summarised in readme.txt)
			// discloses the same transfer; they change together.
			'<p>' . sprintf(
				/* translators: %d: days between two sign-in checks of one account's unchanged password. */
				esc_html__(
					'When a password is set or changed for an account covered by the breached-password check — and, where the check at sign-in is switched on, when such an account signs in, at most once every %d days per account — the first five characters of the password\'s SHA-1 hash are sent to the service, which looks them up in the Have I Been Pwned Pwned Passwords database. The password itself and the rest of its hash never leave this site. While this site is not connected to a Trafficmind account, this happens only after an administrator turns on the "Breached password check" agreement.',
					'durabl'
				),
				intdiv( CompromisedPasswordSignInGuard::RECHECK_INTERVAL, DAY_IN_SECONDS )
			) . '</p>',

			$this->audit_history_section(),

			// External services item (w) (external-services.pdf, summarised in readme.txt)
			// discloses the same transfer; they change together.
			'<p>' . esc_html__(
				'When an administrator sends a request to Durabl support from the Site Information screen, the description they type, the email address they enter for the reply, this site\'s address and a technical report of the server and of the plugin\'s settings are sent to the service, which emails them to Durabl support. The report carries no visitor data, and its IP addresses and file paths are masked. The service deletes the report once the email is delivered.',
				'durabl'
			) . '</p>',

			'<p>' . esc_html__(
				'Page or post content, account passwords or full password hashes, and the contents of visitor requests are never sent to the service.',
				'durabl'
			) . '</p>',

			// External services items (c) and (d) (external-services.pdf, summarised in
			// readme.txt) disclose the same transfer; they change together.
			'<p>' . esc_html__(
				'Once this site is connected to a Trafficmind account, the service sends it the email address of that account. It is stored on this site, shown only to the administrators who manage the plugin\'s settings (on a multisite network, its super administrators), and deleted when the site is disconnected.',
				'durabl'
			) . '</p>',

			$this->recaptcha_section( $request_log_days ),

			'<h2>' . esc_html__( 'Accounts on this site', 'durabl' ) . '</h2>',

			'<p>' . esc_html__(
				'For accounts on this site, the time of the last sign-in is stored against the account so that unexpected administrator activity can be spotted.',
				'durabl'
			) . '</p>',

			// Login Security → Activity → Logged-in users (`LoginSecurity\SessionActivity`):
			// the export and the eraser act on it. An entry goes at sign-out, when its session
			// is ended here, at the account's next recorded activity, and otherwise at the
			// hourly sweep (`LoginSessionsService::sweep_activity()`).
			'<p>' . esc_html__(
				'For each signed-in session, the IP address the session was started from and the time it was last active are stored against the account, so that administrators can see who is signed in. They are removed when the user signs out or an administrator ends the session. A session that ends in another way, for example when it expires or is signed out from another device, has them removed by a cleanup that runs every hour.',
				'durabl'
			) . '</p>',

			'<p>' . sprintf(
				/* translators: %d: number of days sign-in attempts are kept. */
				esc_html__(
					'Every sign-in attempt, successful or not, is recorded with the username or email address that was entered, the IP address it came from and the country that address is registered in, the browser\'s user-agent string, the site it was made on and the time. These records are deleted automatically after %d days.',
					'durabl'
				),
				LoginAttemptsService::MAX_AGE_DAYS
			) . '</p>',

			LoginLimiter::is_enabled() && LoginFailuresReporter::is_enabled() ? '<p>' . esc_html__(
				'The IP address and country of failed sign-in attempts, with how many there were and when, are also sent to the Trafficmind service. When the visitor’s public Internet address can be determined reliably and the failure came from a wrong password or an unknown account, the latest time of such a failure is included. The service uses these reports to identify addresses that fail to sign in on sites of several different accounts. After a wrong password or an unknown account on this site, the IP address is checked against that list, and an address on it is blocked from signing in here for a limited time. A correct password is never checked. Usernames, passwords and other sign-in details are not sent.',
				'durabl'
			) . '</p>' : '',

			// Named because Login Security → Activity → Blocked users lists them by IP
			// address (`Waf\LoginLimit\LockoutIndex`). The figure is the longest lockout
			// the settings accept; an ended entry is deleted by the next write or by the
			// hourly login-history purge (`LockoutIndex::prune()`), whichever comes first.
			'<p>' . sprintf(
				/* translators: %d: the longest lockout, in hours. */
				esc_html__(
					'While an IP address is locked out after too many failed sign-ins, the address — and the username, when the lockout applies to that username only — is kept in a list of active lockouts so that an administrator can lift it. A lockout lasts at most %d hours, and its entry is deleted within about an hour after it ends.',
					'durabl'
				),
				intdiv( LoginLimiter::MAX_LOCKOUT_MINUTES, 60 )
			) . '</p>',

			// `Waf\LoginLimit\LockoutUnlock`: the request's address and country go into the
			// email, a queued row holds them until it is sent, and the link's token is kept as
			// a hash for its lifetime. The eraser and the account's deletion take the tokens.
			'<p>' . sprintf(
				/* translators: %d: minutes an unlock link stays valid. */
				esc_html__(
					'An administrator whose sign-in is blocked from their IP address can ask for an unlock link by email. The email contains the time of the request, the IP address it came from and that address\'s country, why sign-in was blocked and until when. Until it is sent, the request waits in a queue on this site. The link works once, for %d minutes, and only from the address the request came from; it is stored only as a one-way hash.',
					'durabl'
				),
				intdiv( LockoutUnlock::LINK_TTL, MINUTE_IN_SECONDS )
			) . '</p>',

			// Named because the export and the eraser both act on it, and a policy that
			// lists what is stored against an account has to list this too. No secret of
			// the account holder's is involved: a passkey leaves its private half on their
			// own device, and what this site keeps is the public half.
			'<p>' . esc_html__(
				'If an account registers a passkey, this site stores the public half of that key, the name the account holder gave it, and when it was created and last used. The private half never leaves their device.',
				'durabl'
			) . '</p>',

			// Named for the same reason: the exporter reports it, and the address emailed
			// codes go to is personal data kept apart from the account's own email.
			'<p>' . esc_html__(
				'If an account turns on two-factor authentication, this site stores which method it uses and when it was turned on, the authenticator secret in encrypted form, and its backup codes as one-way hashes. When codes are sent by email, it also stores the address they are sent to, which stays the same if the account\'s email address changes until the account holder moves it.',
				'durabl'
			) . ' ' . esc_html(
				sprintf(
					/* translators: %d: number of wrong sign-in codes whose details are kept. */
					_n(
						'When a wrong code is entered at sign-in, it keeps the time, the IP address and that address\'s country of the latest wrong code, up to %d, until the next correct code, to tell the account holder about them.',
						'When a wrong code is entered at sign-in, it keeps the time, the IP address and that address\'s country of the latest wrong codes, up to %d, until the next correct code, to tell the account holder about them.',
						TwoFactorService::MAX_FAILURES,
						'durabl'
					),
					TwoFactorService::MAX_FAILURES
				)
			) . '</p>',

			// The audit log (`action_logs`): the export and the eraser act on it. A quick
			// action and the firewall switch of `wp durabl firewall` are recorded whatever
			// the mode, so a disabled log still names those.
			'<p>' . ( ActionLogsService::MODE_DISABLED === ActionLogsService::mode()
				? esc_html__(
					'When an administrator runs a quick action — signing everyone out, requiring new passwords, reinstalling plugins or WordPress, running a scan, purging the cache, exporting or importing settings, downloading diagnostics — or switches the firewall off or on from the server\'s command line, the action, its result and the time are recorded with the administrator\'s account, its email address and role, the IP address and country it came from, the browser\'s user agent, and the request that made it.',
					'durabl'
				)
				: esc_html__(
					'When a recorded change is made to the site or to its security settings, the change and the time are recorded with the account that made it, its email address and role, the IP address and country it came from, the browser\'s user agent, and the request that made it.',
					'durabl'
				) ) . ' ' . esc_html(
					sprintf(
						/* translators: %d: number of days an audit log record is kept. */
						_n( 'These records are deleted automatically %d day after they are made.', 'These records are deleted automatically %d days after they are made.', ActionLogsService::retention_days(), 'durabl' ),
						ActionLogsService::retention_days()
					)
				) . '</p>',
		);

		// An inapplicable section renders as an empty string rather than as a conditional
		// branch around the array, so the order of the text stays readable in one place.
		return wp_kses_post(
			implode(
				"\n",
				array_filter(
					$sections,
					static function ( string $section ): bool {
						return '' !== $section && '0' !== $section;
					}
				)
			)
		);
	}

	/**
	 * The opening sentence of the logging section, which states what is logged.
	 *
	 * Read from {@see LiveTrafficSettingsService::logging_mode()} for the same
	 * reason the retention figures are read: `security_only` does not log an
	 * ordinary pass-through request that scored nothing, so the unconditional
	 * sentence overstated the collection on an install running that mode.
	 */
	private function logging_scope_sentence(): string {
		if ( LiveTrafficSettingsService::MODE_SECURITY_ONLY === LiveTrafficSettingsService::logging_mode() ) {
			return esc_html__(
				'To detect and block attacks, this site keeps a log of the requests a firewall rule acted on or that scored as suspicious. Ordinary requests are not recorded.',
				'durabl'
			);
		}

		return esc_html__(
			'To detect and block attacks, this site keeps a log of incoming requests.',
			'durabl'
		);
	}

	/** What the log's privacy switches leave out, or '' while both are off. */
	private function log_privacy_paragraph(): string {
		$sentences = array();
		if ( LiveTrafficSettingsService::anonymize_ip() ) {
			$sentences[] = esc_html__(
				'Entries recorded since IP anonymization was turned on store IP addresses without their last part (the last number of an IPv4 address, the second half of an IPv6 address), so such an entry does not hold your full address. Entries recorded before that keep the full address until they are deleted, as described below.',
				'durabl'
			);
		}
		if ( LiveTrafficSettingsService::exclude_personal_data() ) {
			$sentences[] = esc_html__(
				'If you are not signed in, the referring page and the parameters in the page address are not stored.',
				'durabl'
			);
		}

		return array() === $sentences ? '' : '<p>' . implode( ' ', $sentences ) . '</p>';
	}

	/**
	 * The page-performance paragraph, which depends on the data-collection consent.
	 *
	 * Conditional for the same reason {@see self::logging_scope_sentence()} reads the
	 * logging mode: with the consent withheld no browser reports anything at all
	 * ({@see \Durabl\Plugin\Service\MetricLogService::collection_active()} gates
	 * both the beacon's injection and its ingestion), so the sentence described a
	 * measurement that never happens — and the conditional it used to open with ("If
	 * page-performance measurement is enabled") left the reader to work out which it
	 * was. The consent is the right thing to read rather than that predicate: once the
	 * site's hostname is served at the edge the measurement continues there while the
	 * local beacon stands down, so the data is collected either way.
	 *
	 * With the consent withdrawn the paragraph shrinks rather than vanishing: no new
	 * measurement is taken, but the `metric_logs` rows already collected stay until
	 * the retention pass removes them, so the policy still names what they hold and
	 * when they go. It states the retention window instead of querying the table.
	 *
	 * The counts in the paragraph below are **not** conditional — the request recorder
	 * and the rollups keep them whatever this consent says.
	 */
	private function page_performance_section( int $analytics_days ): string {
		if ( ! ConsentService::granted( ConsentService::AGREEMENT_METRIC_STATUS ) ) {
			return '<p>' . sprintf(
				/* translators: %d: number of days page-performance records are kept. */
				esc_html__(
					'This site does not currently measure how quickly its pages load, so your browser reports no page-load timings. Any such records collected earlier hold the page address, the referring page, and your country, browser, operating system and device type; they do not hold your IP address or your full user-agent string, and they are deleted within %d days of being collected.',
					'durabl'
				),
				$analytics_days
			) . '</p>';
		}

		return '<p>' . sprintf(
			/* translators: %d: number of days page-performance records are kept. */
			esc_html__(
				'This site measures how quickly its pages load: your browser reports how long a page took to load. Those records hold the page address, the referring page, and your country, browser, operating system and device type; they do not hold your IP address or your full user-agent string, and they are deleted after %d days.',
				'durabl'
			),
			$analytics_days
		) . '</p>';
	}

	/**
	 * The IP reputation paragraph, read from its consent
	 * ({@see ConsentService::AGREEMENT_IP_BLACKLIST}) like the page-performance one:
	 * without it the site sends no visitor address for confirmation at all, so the
	 * sentence that used to be unconditional described a transfer that never
	 * happens. External services items (e), (g) and (r) (external-services.pdf,
	 * summarised in readme.txt) disclose the same transfers; the texts change together.
	 */
	private function ip_reputation_section(): string {
		if ( ! ConsentService::granted( ConsentService::AGREEMENT_IP_BLACKLIST ) ) {
			return '<p>' . esc_html__(
				'This site does not currently check visitor IP addresses against the service\'s IP reputation list, so no visitor IP address is sent to the service for that purpose.',
				'durabl'
			) . '</p>';
		}

		return '<p>' . esc_html__(
			'This site checks visitors against an IP reputation list it downloads from the service. Before a visitor is blocked on the strength of a local match, the visitor\'s IP address alone is sent to the service for confirmation; that request carries no page address, cookie, form field or account detail. Ordinary traffic is matched on this server and sends nothing. A site without a Trafficmind account takes part through a registration of its own, which identifies this installation to the service; the service limits that registration by this server\'s IP address and its network.',
			'durabl'
		) . '</p>';
	}


	/**
	 * The audit log history the service keeps for a site holding the audit log history
	 * capability: only while it is sent ({@see ActionLogsShipper::state()}). External
	 * services item (l) (external-services.pdf, summarised in readme.txt) discloses the
	 * same transfer; they change together.
	 */
	private function audit_history_section(): string {
		if ( ! ActionLogsShipper::enabled() ) {
			return '';
		}

		return '<p>' . esc_html(
			sprintf(
				/* translators: 1: days the service keeps the audit log, 2: days this site keeps it. */
				__( 'This site\'s audit log and its sign-in attempts are also sent to the service, which keeps them for %1$d days; this site keeps its own copy for %2$d days. A record holds the change and its time, the account that made it (its name and role, and its email address masked), the IP address shortened to its network, the country, the browser\'s user agent and the request that made it, with passwords, keys, tokens and personal contact details removed. A sign-in attempt holds the shortened IP address, the country, the site and the time, and the account\'s name only when the sign-in succeeded: the name typed into a failed attempt is not sent. An erasure of an account\'s personal data does not reach the service: its records there are deleted after %1$d days, or when this site is disconnected from the service.', 'durabl' ),
				ActionLogsService::HISTORY_DAYS,
				ActionLogsService::retention_days()
			)
		) . '</p>';
	}
	/**
	 * The cookie section, which exists only while a feature that sets one of the cookies
	 * it describes is switched on.
	 *
	 * Conditional for the same reason {@see self::logging_scope_sentence()} is: each
	 * cookie is described only while it can be written, so an install that never
	 * challenges anybody (or never alerts on a new device) does not declare a cookie it
	 * does not write. Two are described — the challenge pass token, set only by the
	 * interstitial the challenge serves ({@see ChallengeService}), and the new-device
	 * cookie, set on a sign-in only while the alert ({@see NewDeviceAlert}) or the `login.sign_in`
	 * notification event is on. The two-factor sign-in cookies are not described here.
	 * Every name and lifetime is read from its owner rather than restated, so changing
	 * one cannot leave this text describing a cookie the browser never receives.
	 *
	 * **What the challenge token is cannot be read from a constant, so it is the one
	 * claim here that has to be kept in step by hand.** `ChallengeService::build_payload()`
	 * signs `host|user agent|IP|expiry` with HMAC-SHA256 under the site's own secret, so
	 * the value is a keyed hash of the visitor's address and browser, stable for the
	 * lifetime above — pseudonymous by exactly the standard this class already applies
	 * to `traffic_visitors.ip_hash`, and not the "no identifier for you" the text used
	 * to claim. If that payload changes, this sentence changes with it.
	 */
	private function cookie_section(): string {
		$paragraphs = array();

		if ( ChallengeService::is_enabled() ) {
			$paragraphs[] = '<p>' . sprintf(
				/* translators: 1: cookie name. 2: number of minutes the cookie lasts. */
				esc_html__(
					'If you are asked to complete a verification check before reaching a page, passing it stores one cookie named %1$s in your browser so that you are not asked again on every page. It holds a timestamp and a token derived from your IP address and browser, signed with a key held only by this site — so nobody else can read what it was made from, and it records nothing about the pages you visit. It lasts %2$d minutes, and it is not sent to anyone else.',
					'durabl'
				),
				ChallengeService::COOKIE_NAME,
				(int) ceil( ChallengeService::COOKIE_TTL / MINUTE_IN_SECONDS )
			) . '</p>';
		}

		if ( GeneralPolicy::new_device_alert() || EventSettings::is_enabled( EventCatalogue::LOGIN_SIGN_IN ) ) {
			$paragraphs[] = '<p>' . sprintf(
				/* translators: 1: cookie name prefix. 2: number of days the cookie lasts. */
				esc_html__(
					'When an administrator, or another user whose sign-ins the site watches, signs in, a cookie whose name begins with %1$s is stored in their browser so that this site recognises a device the account has been used on before, and can tell the account holder or the site\'s notification recipients when it is signed in to from a new one. It holds a value derived from the account and signed with a key held only by this site. It lasts %2$d days, is renewed on every sign-in, and is not sent to anyone else.',
					'durabl'
				),
				NewDeviceAlert::COOKIE_PREFIX,
				intdiv( NewDeviceAlert::COOKIE_LIFETIME, DAY_IN_SECONDS )
			) . '</p>';
		}

		if ( array() === $paragraphs ) {
			return '';
		}

		return '<h2>' . esc_html__( 'Cookies', 'durabl' ) . '</h2>' . "\n" . implode( "\n", $paragraphs );
	}

	/**
	 * The Google reCAPTCHA section, which exists only while the check is active.
	 *
	 * Conditional for the same reason {@see self::cookie_section()} is: with it off no
	 * browser loads Google's script and nothing is sent to Google. This is the one place
	 * the text names a third party other than Trafficmind. Every retention figure is
	 * read from its owner. The shop's forms are named only while they are protected on
	 * this blog ({@see ShopRecaptcha::applies()}).
	 */
	private function recaptcha_section( int $request_log_days ): string {
		if ( ! RecaptchaPolicy::is_active() ) {
			return '';
		}

		return '<h2>' . esc_html__( 'Sign-in and registration checks (Google reCAPTCHA)', 'durabl' ) . '</h2>' . "\n"
			. '<p>' . esc_html__(
				'This site uses Google reCAPTCHA to tell people from automated programs on its sign-in and registration forms. On those forms your browser loads a script from Google, which may set its own cookies and collects information about your browser, your device and how you interact with the page. When you submit the form, this site sends Google the result of that check together with your IP address and receives a score in return. Google processes this data under its own privacy policy and terms of service.',
				'durabl'
			) . ( ShopRecaptcha::applies() ? ' ' . esc_html__( 'This includes the sign-in and registration forms of the shop\'s customer accounts.', 'durabl' ) : '' ) . '</p>' . "\n"
			. '<p>' . sprintf(
				/* translators: 1: number of days request log entries are kept, 2: number of days the score statistics are kept. */
				esc_html__(
					'The score is not stored in the history of sign-in attempts. When a submission is refused, its score is recorded in that request\'s log entry, alongside the IP address and browser details described above, and is deleted with the other log entries after at most %1$d days. The site also keeps counts of scores per day, which name no visitor, for %2$d days.',
					'durabl'
				),
				$request_log_days,
				RecaptchaStatsService::MAX_AGE_DAYS
			) . '</p>' . "\n"
			. '<p>' . sprintf(
				/* translators: %d: minutes a verification link stays valid. */
				esc_html__(
					'If a sign-in with the correct password cannot be confirmed automatically, the site emails the account\'s own address a one-time link, valid for %d minutes, together with the time and IP address of the attempt.',
					'durabl'
				),
				intdiv( RecaptchaEmailVerification::EMAIL_LINK_TTL, MINUTE_IN_SECONDS )
			) . '</p>';
	}

	/**
	 * The longest window the pre-aggregated traffic tiers keep, in days.
	 *
	 * Derived rather than declared: the tiers hold one retention per
	 * kind/resolution pair and the policy only needs the outer bound, so taking
	 * the maximum means adding a tier or lengthening one cannot leave this text
	 * understating how long the counts live.
	 */
	private function aggregate_retention_days(): int {
		$longest = 0;
		foreach ( AnalyticsTier::KINDS as $kind ) {
			foreach ( AnalyticsTier::RESOLUTIONS as $resolution ) {
				$longest = max( $longest, AnalyticsTier::retention_seconds( $kind, $resolution ) );
			}
		}

		// The per-day visitor sketches and page-load sums are aggregates too, kept as long as the longest tier.
		$longest = max( $longest, AnalyticsTier::SKETCH_RETENTION_SECONDS, AnalyticsTier::PAGE_LOAD_DAY_RETENTION_SECONDS );

		return (int) ceil( $longest / DAY_IN_SECONDS );
	}
}
