=== Durabl ===
Contributors: durabl
Tags: security, firewall, waf, rate limiting, access control
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.1
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WordPress security platform with a web firewall, login security, vulnerability scanning, file security and hardening.

== Description ==

Durabl combines local WordPress security with hosted services operated by TMN SA, Lausanne, Switzerland, through Trafficmind.

= Durabl Free =

* Web Firewall: OWASP rules, custom rules, access control and rate limiting.
* Login Security: brute force protection, passkeys, two-factor authentication and custom login URL.
* Security Scan, File Security, Site Hardening, Crawl Control, local traffic reports and audit log.

Local protection needs no account or subscription; the firewall checks requests reaching WordPress. Some checks use hosted intelligence.

= Hosted services =

Optional hosted services: Deep File Inspection, enhanced intelligence, hosted audit history, tracked tests, Edge Protection and Trafficmind CDN. Open-source rights survive subscription expiry.

Pricing: https://durabl.net/pricing/

== Installation ==

1. Install via Plugins or upload to wp-content/plugins/durabl/.
2. Activate (see 1(a) below).
3. Agree & Install Durabl accepts the terms/privacy policy and enables all ten agreements. Cancel installation deactivates the plugin.
4. Configure protection and verify visitor IP detection.

Requires WordPress 6.2+, PHP 7.1+, MySQL 5.7+ or MariaDB 10.3+. WooCommerce integration: 3.6.7+.

== External services ==

See external-services.pdf, Appendix A, for details. Public assets are local unless reCAPTCHA or CDN/edge delivery is enabled.

= 1. TMN SA hosted services (Trafficmind) =

Hosted threat intelligence, analysis, tests, alerts, storage and edge services. API: https://api.durabl.net/plugin/v1 (configurable). Requests carry server IP, headers, plugin user agent and applicable authenticated-request time zone.

* Service: https://trafficmind.com/
* Terms of Service: https://durabl.net/terms-of-service/
* Privacy Policy: https://durabl.net/privacy-policy/
* Data Processing Agreement: https://durabl.net/data-processing-agreement/
* List of Sub-Processors: https://durabl.net/list-of-sub-processors/

(a) Activation: unauthenticated proxy preset download at activation, then daily; standard metadata only. No requests before activation; other downloads/scans wait for setup acceptance.

(b-d) Proxy checks send callback URL/nonce on request or if automatic checks enabled. Account connection sends installation ID, URLs, proof, email, codes, consent, applicable billing country/key. Hourly connected heartbeat sends URLs, versions, environment, webhook/alert settings and multisite count/fingerprint.

(e-g) IP feeds require IP reputation protection; domain feeds/signature descriptions require hosted entitlements. Country detection enables GeoIP downloads. Candidate IP matches send visitor IP for confirmation, not request bodies/cookies.

(h) Daily/manual scans: enabled vulnerability lookup sends installed versions; integrity lookup sends component/slug/version/locale and applicable checksum. Enabled site reputation sends hostname/outbound IP; candidate linked domains are checked remotely. Connected sites with Remote malware analysis enabled upload eligible code/hashes (1.8 MB/file; excludes configuration files, media and database dumps). Included AI analysis returns aggregate totals at most weekly; Deep File Inspection adds per-file results and background analysis. TMN SA uses Anthropic's commercial Claude API (US processing/storage, no training by default, ordinary retention up to 30 days subject to exceptions).

Anthropic legal documentation: https://www.anthropic.com/legal

(i-j) Infrastructure screens/jobs send zone/host, settings, report parameters, selected CDN assets via SFTP, custom CDN hostname and performance test URL. Host proof uses callbacks. Enabled CDN/edge caching rewrites asset URLs; Edge Protection processes served traffic. Multisite changes send IDs, hosts, paths.

(k-l) Connected reports send site details, findings, IPs, account names/roles, paths and traffic summaries. Eligible paid linked domains send verified recipient addresses. Verification/unsubscribe sends email, requester IP and code. Recipients persist until removed/unsubscribed, even after deletion. Enabled Country detection sends full event IPs on connected sites for city lookup despite local anonymization. Edge SSL alerts send hostname when enabled. Enabled Diagnostic logs sends scrubbed lines (site URL/ID if unconnected); eligible plans add audit records (account ID/login/role, masked email, shortened IP, user agent, filtered parameters) retained two years or until disconnect. Local erasure cannot erase hosted history.

(m-n) Enabled password checks send five SHA-1 hash characters, not passwords/full hashes; TMN SA queries Pwned Passwords. Unconnected sites require Breached password check. Optional shared failed sign-ins sends public IP, country, counts/times only on connected sites, off by default.

Pwned Passwords: https://haveibeenpwned.com/Passwords
Terms of Use: https://haveibeenpwned.com/TermsOfUse
Privacy Policy: https://haveibeenpwned.com/Privacy

(o-r) Linked firewall settings/rules/notes and blocked AI crawlers upload on link or applicable subscription activation and read back hourly. Crawler data downloads after setup, checked daily. Dashboard/CDN measurements send hostname and country codes; unconnected sites require authorization and host proof. Restricted key registration for hosted checks, recipients and VPN offers sends persistent credential, installation ID and time zone without creating an account.

(s-w) VPN screen/reveal sends key, time zone and code ID; TMN SA uses ApexGuard. Administrator Whois sends queried IP/domain; connection tests use standard metadata only. Plans/checkout sends billing interval/country, chosen services, postal code, VAT ID and subscription/license IDs as applicable. Explicit support submission sends message, reply email, site URL and diagnostic PDF.

ApexGuard: https://www.apexguard.com/
Terms of Service: https://www.apexguard.com/terms-of-service/
Privacy Policy: https://www.apexguard.com/privacy-policy/

= 2. WordPress.org =

Scans fetch core/plugin checksums (version/slug/locale); diffs fetch originals. Reinstall/update checks send WordPress version/language/site URL/software metadata; core checks add PHP/database versions and user/site counts. Connection tests also use WordPress.org.

Terms of Service: https://wordpress.org/about/terms/
Privacy Policy: https://wordpress.org/about/privacy/

= 3. Google reCAPTCHA =

Off by default. When configured, login/registration forms load reCAPTCHA v3; Google receives browser/interaction signals and may set cookies. Server sends token, secret and visitor IP; saving keys also verifies them.

Terms of Service: https://policies.google.com/terms
Privacy Policy: https://policies.google.com/privacy

= 4. Public Suffix List =

Passkey/Whois suffix list: downloads after setup if missing, first passkey registration (at most daily) or manual update; metadata/validator only.

Service and license (MPL 2.0): https://publicsuffix.org/list/
No separate endpoint privacy notice identified.

= 5. Qualys SSL Labs =

SSL/TLS screen reads service messages; manual SSL Health checks send hostname for unpublished TLS assessment.

Terms of Use: https://www.ssllabs.com/about/terms.html
Privacy Policy: https://www.qualys.com/company/privacy/

= 6. Local robots.txt observation =

After setup, Crawl Control fetches the site’s robots.txt hourly if enabled and not proxied. No third-party service or visitor data. Disable Collect crawler data under Tools > Live Traffic > Logging mode.

= 7. RDAP/IANA =

On Whois lookup when unconnected or hosted lookup fails, downloads IANA lists and sends queried domain/IP to the registry. Registry terms also apply.

RDAP: https://about.rdap.org/
IANA: https://www.iana.org/
Terms of Use: https://www.icann.org/privacy/tos
Privacy Policy: https://www.icann.org/privacy/policy

= 8. Stripe =

Checkout/card update loads Stripe.js in administrator browser; card data goes directly to Stripe, which may collect device signals. Billing data reaches Stripe via TMN SA for tax. Optional PayPal, Klarna, Apple Pay and Google Pay use provider approval; Klarna receives account email/country. Other payment provider policies are in Appendix A.8 of external-services.pdf.

Terms of Service: https://stripe.com/legal/ssa
Privacy Policy: https://stripe.com/privacy

= 9. Durabl email image host =

https://cdn.durabl.net/email/ supplies static email images. Server fetches sign-in/passkey alert maps (country code/metadata; one-week cache). Mail clients/proxies send IP, user agent and filename, no unique recipient/site ID. Some images are local; charts/maps embedded. Durabl terms/privacy apply.

== Frequently Asked Questions ==

= Can I control external processing? =

Disable agreements under Settings > Privacy and data; see administrator-guide.txt for feature controls.

= What happens if I delete Durabl? =

Deletion removes local data/backups, disconnects the original installation and releases CDN storage. Subscriptions, domains and recipients persist. See administrator-guide.txt before deletion.

= Where is operational guidance and source code? =

See administrator-guide.txt. React source: https://github.com/Trafficmind/durabl, tag v1.0.2, frontend; run npm ci and npm run build.

== Third-party credits ==

GPLv2 or later: license.txt. Component notices: CREDITS.txt and administrator-guide.txt.

= GeoIP databases: DB-IP attribution and licensing =

DB-IP Country Lite and ASN Lite, delivered via Trafficmind and used locally; no direct DB-IP request.

DB-IP: https://db-ip.com
License (CC BY 4.0): https://creativecommons.org/licenses/by/4.0/

== Changelog ==

= 1.0.2 =

* Sanitized request input and escaped block-page output.
* Block-page branding off by default.
* Only proxy/CDN ranges download before setup acceptance.
* Removed pre-WordPress 6.2 compatibility code.
* Translations loaded from translate.wordpress.org.

= 1.0.1 =

* Initial release.
