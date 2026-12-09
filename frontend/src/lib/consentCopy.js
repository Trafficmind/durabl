import { __ } from 'lib/i18n';

/**
 * The name and one-line description of each `ConsentService` agreement, keyed by
 * agreement — the one copy every surface that offers a consent reads: Settings'
 * Privacy and data card (`useCustomerAgreements`) and Getting started's IP
 * reputation step. A switch must never go by two names, so no surface writes
 * its own.
 *
 * Safe to share between entries: only `node_modules` and injected stylesheet
 * text move into the shared chunks (`webpack.config.js`), so each page's bundle
 * carries these strings itself and its translation file finds them.
 */
export const CONSENT_COPY = {
	file_audit: {
		label: __( 'Remote malware analysis' ),
		// Without Deep File Inspection the analysis is a weekly preview reported as
		// one summary (`MalwareFileScanPolicy::full_analysis_entitled()`); the copy
		// says so. Without an account nothing is sent, the preview included
		// (`remote_analysis_permitted()`), and the copy says that too, since the
		// setup screen turns this consent on for every site.
		description: __(
			'Send eligible WordPress, plugin and theme files that differ from official releases to Trafficmind for remote malware analysis. Configuration files are excluded. Plans without remote analysis receive a summary preview. Requires a connected Trafficmind account.'
		),
	},
	geo_ip: {
		label: __( 'Country detection' ),
		// The local firewall's country rules depend on it as much as the reports
		// do: without it `GeoIpResolver` resolves no country and they never match.
		description: __(
			'Use visitor IP addresses to determine country for rules and reports, and send the full IP addresses that alert and account emails are about, including those of active sessions, to Trafficmind to find their city'
		),
	},
	log_sharing: {
		label: __( 'Diagnostic logs' ),
		// Two transfers under one agreement: the diagnostic lines serve the vendor
		// (`LogShipper`), the audit log history serves the site and needs a
		// subscription (`ActionLogsShipper`). Not "anonymous": a connected site
		// ships under its installation token.
		description: __(
			'Send plugin warning and error logs to Durabl hourly for diagnostics. This does not provide additional site protection.'
		),
	},
	// Also gates the official-checksum lookups of a site without an account
	// (`ChecksumsFetcher::platform_lookup_permitted()`); a connected site makes them
	// under its account either way.
	vulnerability_scan: {
		label: __( 'Vulnerability database lookup' ),
		description: __(
			'Send WordPress, PHP, plugin and theme versions for vulnerability checks and comparison with official releases'
		),
	},
	// The breached-password lookup of a site without an account
	// (`ConsentService::AGREEMENT_BREACHED_PASSWORDS`); a connected site makes it
	// under its account, so Privacy and data shows this row only while the site is
	// not connected.
	breached_passwords: {
		label: __( 'Breached password check' ),
		description: __(
			"When a password is set for an account covered by “Block compromised passwords”, or an account covered by “Check passwords at sign-in” signs in with its password, send the first 5 characters of the password's SHA-1 hash and this installation's key to Trafficmind to check it against known data breaches. The password never leaves the site."
		),
	},
	// The response-time measurement of a site without an account
	// (`ConsentService::AGREEMENT_SITE_LATENCY`): the Dashboard and the CDN page
	// read it when opened, so a view alone is no consent. A connected site
	// measures under its account, so Privacy and data shows this row only while
	// the site is not connected.
	site_latency: {
		label: __( 'Response time measurement' ),
		description: __(
			"Send this site's hostname, the busiest visitor countries and this installation's key to Trafficmind, which verifies that the site controls the hostname and measures response times to it from those countries."
		),
	},
	// Gates the scanner's domain reputation and spam checks
	// (`ConsentService::AGREEMENT_SITE_REPUTATION`).
	site_reputation: {
		label: __( 'Site reputation checks' ),
		description: __(
			'During scans, send your site URL and server IP address to Trafficmind for reputation checks'
		),
	},
	// Gates the automatic proxy-detection round trip — the scanner, the firewall's
	// booking (`ConsentService::AGREEMENT_PROXY_DETECTION`).
	// The IP Detection button is an explicit request and runs without it.
	proxy_detection: {
		label: __( 'Automatic proxy detection' ),
		description: __(
			'Detect proxies and CDNs to identify the correct visitor IP address'
		),
	},
	// Gates the firewall's IP blacklist layer end to end: the registration of a
	// site without an account (`IpBlacklistRegistration`), the snapshot download,
	// the candidate confirmation and the enforcement of the block rows the layer
	// wrote (`IpBlacklistFirewall::enforces_generated_rules()`). No account is
	// needed, so the description names the registration instead.
	ip_blacklist: {
		label: __( 'IP reputation protection' ),
		description: __(
			'Registers the installation with Trafficmind and downloads an IP reputation feed every 30 days, or daily with an eligible plan. Visitor IP addresses are checked remotely only when a possible local match is found. Request bodies, cookies and form data are not sent. Usage limits apply.'
		),
	},
	// The one consent whose flag is not in the consent option
	// (`WebAnalyticsService::OPTION_METRIC_STATUS`). The same flag is the "Data
	// Collection" toggle in Visitor Analytics' Visitor Sessions header, and this
	// wording is carried over from it so the two read as one consent. Where the
	// measurements go depends on the edge, so a surface that has to say it does so
	// beside this copy, not in it.
	metric_status: {
		label: __( 'Data collection' ),
		description: __(
			'Measure page-load timing and Core Web Vitals in visitors’ browsers. Aggregated visit counts are retained regardless of this setting.'
		),
	},
};
