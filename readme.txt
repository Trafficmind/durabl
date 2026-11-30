=== Durabl ===
Contributors: durabl
Tags: security, firewall, waf, rate limiting, access control
Requires at least: 4.7
Tested up to: 7.1
Requires PHP: 7.1
Stable tag: 1.0.0-rc.9
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Durabl provides WordPress firewall tools for OWASP rules, custom rules, access rules, and rate limiting.

== Description ==

Durabl adds a web application firewall to WordPress. It can inspect incoming requests, apply OWASP-style protections, enforce custom access rules, rate limit suspicious traffic, lock an IP out of the login and password reset forms after repeated failed attempts, and hide which usernames exist.

**Durabl is the WordPress client for the Trafficmind platform, a hosted (SaaS) security service.** The firewall's threat intelligence, the malware scanner's analysis, the DNS/CDN/SSL/caching controls and the traffic reports are produced by that service, so the plugin communicates with it — including once at activation. What the plugin sends, and when, is summarised under **External services** below and described in full in the external-services.txt file, which ships in the plugin's folder and is published with each version's source code at https://github.com/Trafficmind/durabl. Please read them before installing.

= Database requirements =

In addition to WordPress' own minimums, Durabl requires **MySQL 5.7+ or MariaDB 10.3+**. Applying real-time entitlement/DNS-sync updates pushed from the Trafficmind platform can hold several named advisory locks (`GET_LOCK()`) on the same database connection at once. A MySQL server older than 5.7 only supports one such lock per connection and silently releases the previous one when a second is acquired, which would defeat that serialization. This floor is intentionally above WordPress core's own official minimum (MySQL 5.5.5) for this reason.

= Older WordPress releases =

Durabl runs on WordPress 4.7 and later. Its admin screens use the React that WordPress itself provides from 6.2 and load a copy shipped with the plugin on older releases, so they need nothing from the block editor, and their translations load on any release. A few features depend on what the installed WordPress provides:

* The Site Health tests appear from WordPress 5.2, and the application password protections apply from 5.6, the releases that introduced those features.
* The privacy policy text and the personal data export and erasure need WordPress 4.9.6 or later.
* "Check passwords on update" covers password resets, profile saves and REST updates on every release. Below WordPress 6.2 it does not see other direct password changes made by code, and below 5.8 new accounts are checked by the scheduled scan rather than when they are created.
* Tools → Database measures Files on disk again a few minutes after a plugin or theme is installed, updated or deleted. Below WordPress 5.8 a deleted theme is measured by the daily recalculation instead.
* The WooCommerce integration works with WooCommerce 3.6.7 and later. That is the last WooCommerce release that installs on WordPress 4.7 and 4.8; on 4.9 it is 3.8.3. Before WooCommerce 3.7, a store account whose generated username would be "admin" is refused rather than given another username while that username is reserved.

= GeoIP databases: DB-IP attribution and licensing =

Durabl resolves visitor IP addresses to country codes and autonomous-system numbers **locally**, using the free DB-IP Lite databases. The plugin never contacts DB-IP: the database files are delivered by the Trafficmind platform (see **External services** for when that download happens and what it sends) and are then read from disk.

The GeoIP data is provided by DB-IP and is licensed under the Creative Commons Attribution 4.0 International License (CC BY 4.0). Two DB-IP Lite databases are used: **DB-IP Country Lite** for per-request country lookups, and **DB-IP ASN Lite** for the autonomous-system breakdown in the traffic reports.

* DB-IP: [https://db-ip.com](https://db-ip.com)
* License: [Creative Commons Attribution 4.0 International (CC BY 4.0)](https://creativecommons.org/licenses/by/4.0/)

= Third-party credits =

Durabl is licensed GPLv2 or later; the full licence text ships as **license.txt** in the plugin directory. The bundled third-party work — PHP packages, the JavaScript compiled into the admin interface, fonts, icons and flags — is listed with its copyright and permission notices in **CREDITS.txt** beside it.

The firewall's OWASP rules are derived from the [OWASP CRS (Core Rule Set)](https://github.com/coreruleset/coreruleset) 4.25.2 — Copyright (c) 2006-2020 Trustwave and contributors, Copyright (c) 2021-2025 CRS project — and are redistributed under the Apache License 2.0; the licence text ships as **src/Waf/OWASP/LICENSE**.

Four of those rules (941100, 941101, 942100, 942101) detect SQL injection and cross-site scripting with a PHP port of [libinjection-go](https://github.com/corazawaf/libinjection-go) 0.3.5 — Copyright (c) 2022-Present, Coraza, a port of libinjection by Nick Galbreath — redistributed under the BSD 3-Clause License; the licence text ships as **src/Waf/OWASP/Libinjection/LICENSE**.

The world map in the email reports and alerts is drawn from [world-atlas](https://github.com/topojson/world-atlas) 2.0.2 — Copyright 2013-2019 Michael Bostock, ISC licence — the TopoJSON form of the 1:110m countries of [Natural Earth](https://www.naturalearthdata.com/), whose data is in the public domain; it ships as **resources/email-graphics/world.png** and **resources/email-graphics/meta.php**, and its notice is in **CREDITS.txt**.

== External services ==

This section summarises the eight services Durabl contacts: who operates each, when it is contacted, what is sent, and its terms and privacy policy. **Every request, with its endpoint, conditions and fields, is described in full in the external-services.txt file in the plugin's folder** (also in each version's source code at https://github.com/Trafficmind/durabl), under the same numbers and letters. Your public pages load nothing from a third party unless an administrator turns on reCAPTCHA (item 3) or a delivery feature in item 1 (i).

= 1. The Trafficmind platform =

The hosted security service (SaaS) behind the plugin, operated by TMN SA (Lausanne, Switzerland), the company that develops Durabl. It supplies threat intelligence, malware analysis, the account and subscription, CDN storage, and the DNS, SSL and caching edge.

* Service: [https://trafficmind.com/](https://trafficmind.com/)
* Terms of use: [https://durabl.net/terms-of-service/](https://durabl.net/terms-of-service/)
* Privacy policy: [https://durabl.net/privacy-policy/](https://durabl.net/privacy-policy/)

Your server sends HTTPS requests to `https://api.trafficmind.com` (paths under `/plugin/v1`; the `DURABL_TM_API_BASE_URL` constant can change it) with its IP address and the user agent `Durabl/<version> (WordPress)`, and uploads CDN files over SFTP to the storage host issued to your installation. The opt-in agreements are off by default, under Settings → Privacy and data.

**a) Activation.** Activation schedules one **unauthenticated** background `GET /plugin/v1/trusted-proxy-presets`, repeated daily. It sends no site data and returns the proxy and CDN IP ranges the firewall needs. Activation also schedules the crawler IP ranges download described in (p). Installing without activating makes no request.

**b) Proxy detection.** The site's callback URL and a nonce, when an administrator runs the check, and automatically only after “Automatic proxy detection” is turned on.

**c) Connecting an account.** Only when an administrator connects: the installation ID, the site URLs, the email address entered, the billing country when connecting from the Plans checkout, the sign-in codes, the terms acceptance and, if registered, the restricted key (r).

**d) Heartbeat (hourly, once connected).** The site URLs, plugin and WordPress versions, environment, webhook URL and alert settings; on multisite, the site count and a fingerprint of the site list. No content, user accounts or visitor data.

**e) Threat-intelligence downloads.** IP blocklists only after “IP reputation protection” is turned on, the domain blocklist only with a subscription that includes it, and malware signatures. They send only the cached copy's validator and, for the blocklists, the time zone setting.

**f) GeoIP databases.** Only after “Country detection” is turned on; no site data.

**g) Firewall IP check.** While “IP reputation protection” is on, a visitor IP address matching the local blocklist is confirmed by sending it with the time zone setting.

**h) Scans (daily by default).** Checksum lookups by component, slug and version; the installed core, PHP, plugin and theme versions, only after “Vulnerability database lookup” is turned on; the site's address for spam and reputation lists, only after “Site reputation checks” is turned on; domain names from your content that match the blocklist; and, only after “Remote malware analysis” is turned on, the digests and contents of core, plugin and theme code files that are modified or not in the official release (never configuration files, at most 1.8 MB each). Background file monitoring sends these only with its own switch on. The Vulnerability Scanner page reads the reputation provider list, with no site data.

**i) DNS, CDN, SSL, caching and performance screens.** While an administrator uses them and on the jobs they arm: the settings shown, the media selected for the CDN (its SSH host key is trusted on the first connection), a custom CDN domain's host name, which its certificate makes public, and the address of a page to test, which the platform fetches. With “Replace links” or edge caching on, visitors' browsers load those assets from the CDN storage host (for example `sabcdefghijklmn2.cdn.access.cloud`), your custom CDN domain or the edge host under `tmcdn.com`.

**j) Multisite registry.** When the site list changes: site IDs, hostnames and paths.

**k) Email reports and alerts (once connected).** Unless “Send through WordPress” is on, the account owner's copy goes through the service with the site name and the event's facts (counts, IP addresses, account names, paths), never passwords or page content; its images load from `https://cdn.durabl.net/email/`. For a site served through the edge, the SSL expiry alert sends the site's host name daily.

**l) Diagnostic logs.** Only after “Diagnostic logs” is turned on: scrubbed diagnostic lines (without an account, with the site address) and, with a subscription, the audit log with email addresses masked and IP addresses shortened, kept for two years.

**m) Compromised passwords (once connected).** With “Block compromised passwords” at its default, “For admins only”, setting an administrator's password sends the first 5 characters of its SHA-1 hash, which the service looks up in Have I Been Pwned. “Check passwords at sign-in” (off by default) repeats this at most once every 7 days per account.

* Pwned Passwords: [https://haveibeenpwned.com/Passwords](https://haveibeenpwned.com/Passwords)
* Privacy policy: [https://haveibeenpwned.com/Privacy](https://haveibeenpwned.com/Privacy)

**n) Failed sign-ins.** Only after “Share failed sign-ins with Trafficmind” is turned on: failing IP addresses with their country, counts and times; never usernames or passwords.

**o) Firewall configuration (once a domain is linked).** The custom rules, rate limits, access rules with their notes, OWASP settings, Under Attack Mode and blocked AI crawlers, uploaded to the zone and read back hourly.

**p) Crawler IP ranges (daily, in the background).** **Unauthenticated** `GET /plugin/v1/crawler-ips/database` and `/plugin/v1/crawler-ips/codes`, first scheduled at activation; no site data.

**q) Response times (once connected).** While the Dashboard or CDN page is open: the hostname and up to ten visitor country codes; the service then probes your server.

**r) Restricted key.** A random key with the installation's public identifier and time zone setting, registered when “IP reputation protection” is turned on without an account, or when the VPN Security screen (or, without an account, the Performance screen) is opened. It authenticates (e), (g), (i) and (s) without an account.

**s) VPN promo codes.** While VPN Security is open: the restricted key and time zone setting. The service fetches the codes from **ApexGuard**, a VPN provider your site never contacts.

* ApexGuard: [https://www.apexguard.com/](https://www.apexguard.com/)
* Terms of service: [https://www.apexguard.com/terms-of-service/](https://www.apexguard.com/terms-of-service/)
* Privacy policy: [https://www.apexguard.com/privacy-policy/](https://www.apexguard.com/privacy-policy/)

**t) Whois lookups (once connected).** The address or domain looked up.

**u) Connection test.** On request only: one unauthenticated request to the platform or `https://wordpress.org/`, and `GET /plugin/v1/client-address`; no site data.

**v) Plans.** Before an account is connected, Durabl → Plans reads the public price list, unauthenticated, with the billing interval and the billing country chosen. Once connected, on Durabl → Plans and the plan and card actions in Settings: the plan chosen and the billing country, postal code and VAT ID, which reach Stripe through the platform for tax. Card details go to Stripe only (item 8).

**w) Support requests.** When an administrator sends one: the message, reply address, site URL and site information report.

= 2. WordPress.org =

The official WordPress project's infrastructure. Scans fetch checksums the platform did not supply from `https://api.wordpress.org/core/checksums/1.0/` and `https://downloads.wordpress.org/plugin-checksums/` (versions, slugs, locale); a file's diff view fetches it from `https://core.svn.wordpress.org/`, `https://plugins.svn.wordpress.org/` or `https://themes.svn.wordpress.org/`. The reinstall quick actions use `https://api.wordpress.org/plugins/info/`, `https://downloads.wordpress.org/plugin/` and `https://downloads.wordpress.org/release/` (WordPress version, language, site address); WordPress then reports to `https://api.wordpress.org/core/version-check/` (also PHP and database versions, user count).

* Service: [https://wordpress.org/](https://wordpress.org/)
* Privacy policy: [https://wordpress.org/about/privacy/](https://wordpress.org/about/privacy/)

= 3. Google reCAPTCHA =

Google's reCAPTCHA v3, which scores whether a form is submitted by a person. Off by default; only while an administrator enables it under Login Security → Settings, visitors' browsers load `https://www.google.com/recaptcha/api.js` on the sign-in and registration forms (Google may set cookies and collect browser signals), and your server sends each token, the secret key and the visitor's IP address to `https://www.google.com/recaptcha/api/siteverify`. Saving the keys checks them once the same way.

* Service: [https://www.google.com/recaptcha/about/](https://www.google.com/recaptcha/about/)
* Terms of service: [https://policies.google.com/terms](https://policies.google.com/terms)
* Privacy policy: [https://policies.google.com/privacy](https://policies.google.com/privacy)

= 4. Public Suffix List =

A public list of domain suffixes maintained by the Mozilla Foundation and contributors, used for passkeys and Whois Lookup. `https://publicsuffix.org/list/public_suffix_list.dat` is downloaded once after activation, when a first passkey is registered (at most daily) and on "Update" under Login Security → Settings → Passkeys, with no site data.

* Service: [https://publicsuffix.org/](https://publicsuffix.org/)
* Terms of use: [https://publicsuffix.org/list/](https://publicsuffix.org/list/) (Mozilla Public License 2.0)

= 5. Qualys SSL Labs =

Qualys's TLS configuration test, used only from the SSL/TLS screen. Opening it reads `https://api.ssllabs.com/api/v3/info`, with no site data; the SSL Health check sends the site's hostname to `https://api.ssllabs.com/api/v3/analyze`, unpublished, and Qualys then connects to your site.

* Service: [https://www.ssllabs.com/](https://www.ssllabs.com/)
* Terms of use: [https://www.ssllabs.com/about/terms.html](https://www.ssllabs.com/about/terms.html)
* Privacy policy: [https://www.qualys.com/company/privacy/](https://www.qualys.com/company/privacy/)

= 6. Your site's robots.txt =

While local Crawl Control collection is on and the site is not proxied through Trafficmind, an hourly task requests your own site's `/robots.txt`, without visitor data. "Collect crawler data" under Tools → Live Traffic → Logging mode switches it off.

= 7. Domain and IP address registries (RDAP) =

The registries' RDAP (Registration Data Access Protocol) servers and the bootstrap lists of the Internet Assigned Numbers Authority (IANA). Only for a Whois lookup on an unconnected site or one the platform cannot answer (item 1, t), the plugin downloads `https://data.iana.org/rdap/dns.json`, `https://data.iana.org/rdap/ipv4.json` or `https://data.iana.org/rdap/ipv6.json`, with no site data, and sends only the address or domain looked up to the registry that list names.

* Service: [https://about.rdap.org/](https://about.rdap.org/), [https://www.iana.org/](https://www.iana.org/)
* Terms of use (IANA): [https://www.icann.org/privacy/tos](https://www.icann.org/privacy/tos)
* Privacy policy (IANA): [https://www.icann.org/privacy/policy](https://www.icann.org/privacy/policy)

= 8. Stripe =

The payment processor Trafficmind charges plans through. Only on the payment step of Durabl → Plans and in the Update card dialog, the administrator's browser loads `https://js.stripe.com/v3/` and sends card details to Stripe directly, never to your site or Trafficmind; Stripe may set cookies and collect device signals to prevent fraud. Your server never contacts Stripe.

* Service: [https://stripe.com/](https://stripe.com/)
* Terms of service: [https://stripe.com/legal/ssa](https://stripe.com/legal/ssa)
* Privacy policy: [https://stripe.com/privacy](https://stripe.com/privacy)

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/durabl` directory, or install the plugin through the WordPress plugins screen.
2. Activate the plugin through the Plugins screen in WordPress. Activation contacts the Trafficmind platform once, in the background, to download the reverse-proxy and CDN IP ranges the firewall needs to identify real visitor IPs — see **External services**, item (a).
3. Configure the firewall rules from the Durabl admin menu.

== Frequently Asked Questions ==

= Does Durabl contact a remote server when I activate it? =

Yes, background downloads and a check of your own site. Activating the plugin schedules an immediate request to `https://api.trafficmind.com/plugin/v1/trusted-proxy-presets`, which returns the IP ranges of known reverse proxies and CDNs. The firewall needs them to tell a real visitor IP from a proxy's address, so the list has to be present before the first request is filtered. The call is unauthenticated, requires no Trafficmind account, sends no data about your site, and repeats once a day. It is described in full under **External services**, item (a). Activation also downloads the Public Suffix List from `https://publicsuffix.org/list/public_suffix_list.dat` once, if no copy has been downloaded yet; it is used to choose the domain passkeys are registered to and sends no data about your site (**External services**, section 4). It also schedules a download of the IP ranges search engines and AI crawlers publish for their bots, from `https://api.trafficmind.com/plugin/v1/crawler-ips/database` and `/crawler-ips/codes`, so Crawl Control can tell a real crawler from one that only borrows its name; it is unauthenticated, sends no data about your site, and is checked once a day (**External services**, item (p)). The local Crawl Control job also checks your own public robots.txt while local collection is enabled and the hostname is not proxied (**External services**, section 6). Installing the plugin without activating it makes no request at all.

= Do I have to connect a Trafficmind account to use the plugin? =

No. The local firewall layers other than the IP blacklist, the proxy detection you start under Tools → IP Detection, the malware signatures and the trusted-proxy ranges all work on an unconnected site. Two more work there once you opt in under Settings → General → Privacy and data, since they send your site's address to the service: “Automatic proxy detection” lets scans and the firewall run the proxy detection on their own, and “Site reputation checks” runs the scanner's domain and server IP reputation checks (with a lower hourly and daily limit than a connected site). Both are off by default, on a connected site too (**External services**, items (b) and (h)). The IP-blacklist layer needs only its own opt-in: turn on “IP reputation protection” (off by default) under Settings → General → Privacy and data, and the site registers its own key with the service (**External services**, item (r)); its list is downloaded in the background and refreshed once every 30 days (daily when the subscription includes daily threat intelligence), and a visitor IP that matches it is confirmed with the service before it is blocked (**External services**, items (e) and (g)). Beyond that, connecting adds the subscription features and the platform edge (DNS, CDN, SSL, caching and the traffic reports).

= What happens when I delete the plugin? =

Deactivating the plugin stops it — the firewall layers, the scanner and the scheduled jobs all stand down — and leaves every setting, log and finding in place, so reactivating picks up where you left off.

Deleting the plugin removes it, and that reaches the Trafficmind platform as well as this site. **It cannot be undone**, and WordPress shows only its own generic confirmation, so what happens is listed here:

* **On this site:** the plugin's database tables (request logs, traffic statistics, firewall rules, scan findings), all of its settings, its scheduled jobs, the last sign-in time it stored against each account, and the private `wp-content/durabl` directory holding the diagnostic logs, the downloaded GeoIP, ASN and malware-signature files and the database backups taken under Tools → Database. Backups kept in a directory named by `DURABL_BACKUP_DIR` are deleted too; the directory itself stays. **Download any backup you want to keep before deleting the plugin.**
* **On the Trafficmind platform:** the CDN storage created for this installation is released, and the platform deletes it, with the files uploaded to it, at the end of its retention period; and this installation is disconnected from your account — which frees the subscription seat it held, so another site can use it.
* **Kept:** the domain registered in your account, its DNS records and its certificates. They belong to the account, not to this installation. The subscription is not canceled either: it keeps renewing and charging until it is canceled. **To stop it, cancel it from the Subscription card in Durabl → Settings → General before you delete the plugin.**

Reinstalling therefore starts from an empty state: the site has to be connected to your account again, and a new, empty CDN storage is created — the files have to be uploaded to it once more.

**A copy of the site, or a site that moved.** The plugin records the address of the site at the moment it is connected. When the plugin is deleted from a site that runs under a different address, for example a staging copy of the database, nothing on the Trafficmind platform is touched: the CDN storage stays and the installation stays connected, because they belong to the original site, which would otherwise go offline. Only the local cleanup above runs. A site that really moved to a new address keeps its CDN storage and seat the same way until its new address is recorded. Until then, and on any connected site whose address is not on record, Durabl does not offer Disconnect account, Unlink domain or the subscription's switch, cancel and deactivate actions, and refuses them if they are requested: on a copy they would act on the original site. Durabl → Settings shows a "Confirm the connection address" form for this, on every supported WordPress version; Tools → Site Health links to it too. Confirm only on the original site or a site that really moved. On a copy, deactivate Durabl instead.

On a multisite network the plugin is activated network-wide, so deleting it does all of the above for every site of the network at once.

= What can I turn off? =

The agreements under Settings → Privacy and data — “Country detection”, “Remote malware analysis”, “Diagnostic logs”, “Vulnerability database lookup”, “Site reputation checks”, “Automatic proxy detection”, “IP reputation protection” and “Data collection” — are **off by default**. All but “Data collection” gate their own network traffic. “Data collection” gates the page-performance measurement — page-load timing and Core Web Vitals measured by the visitor's browser, which no browser reports until it is turned on. With it on, the browser reports those measurements to the site's own REST API, not to Trafficmind; only a site whose hostname is served at the Trafficmind edge is measured there instead, and once the site is bound to a Trafficmind zone the setting itself is stored by Trafficmind. The summarised visit counts behind the visitor-statistics reports (visits and page views, broken down by browser, operating system and device) are built from the requests the site itself receives and are kept either way. The breakdown by country is not: without “Country detection” no visitor country is resolved, so the local country reports stay empty and the local firewall's country rules — country access rules, country conditions in custom rules and country filters in rate limits — never match. Without the Deep File Inspection add-on “Remote malware analysis” runs as a weekly preview during a full scan, as described in (h). reCAPTCHA (Login Security → Settings) is off by default too, and with it off no browser contacts Google. The daily scan can be set to manual on Vulnerability Scanner → Schedule, and report emails can be routed through `wp_mail()` instead of the platform on the notifications screen. Background file monitoring and its separate background remote-analysis opt-in are both on Vulnerability Scanner → Settings → Advanced: monitoring is on for a new installation and works locally, the remote opt-in is off by default and sends nothing unless “Remote malware analysis” is also granted.

Brute force protection (Login Security → Settings → Brute Force Protection) has a master switch; turning it off stops counting failed sign-ins and password reset requests. To let one locked-out client in again without turning the protection off, open Login Security → Activity → Blocked users and choose Unlock next to its IP address. A locked-out administrator can also unlock their own address: the sign-in error links to a form that emails the account a one-time link, valid for 30 minutes and only from the address that asked for it. Unlocking every address or pausing the protection is only possible in the admin screens. If the site is behind a CDN or reverse proxy, declare it under Tools → IP Detection: otherwise every visitor shares the proxy's address, and a lockout there applies to the username that was tried rather than to the address.

= Where are the database backups stored, and who can download them? =

On this server, in `wp-content/durabl/backups-<random>`: the backup files, a manifest and a log for each. Only an administrator who manages the whole network can list, download, restore or delete them, from Tools → Database. The directory and every file in it carry a random name, and on Apache and LiteSpeed the directory is closed to the web by its `.htaccess`; **nginx does not read `.htaccess`**, so add a rule denying `/wp-content/durabl/` (Site Health's “Durabl private files” test shows it). To keep backups outside the web root altogether, define `DURABL_BACKUP_DIR` in `wp-config.php` as an absolute path the web server can write to. A backup on this server cannot restore the site if the server fails, so download copies regularly and keep them elsewhere.

A backup reads the tables with plain SQL through the WordPress database connection and is restored the same way. Both run in short background steps, so neither needs `mysqldump` or a long time limit. It is not a snapshot: on a busy site rows written while a backup runs may or may not be in it, and the backup's log names any table that changed while it was copied. Views, triggers and stored procedures are not included, so a restore removes the triggers of the tables it replaces, and its log names those tables. A restore loads the backup into temporary tables and swaps them in at once, after taking a safety backup of the tables it replaces; it keeps this site's Trafficmind connection, its backup settings and Durabl active, and it may sign you out, since sessions live in the database.

= Does Durabl help me write my privacy policy? =

Yes. The plugin adds suggested text to **Settings → Privacy** (the “Policy Guide”), covering the request log's contents and retention window, the visitor statistics it keeps, the visitor IP address the firewall confirms with the service, the scan report emails that go through the service, the last sign-in time stored against accounts, the IP address and last-active time of each signed-in session, the passkeys an account has registered, an account's two-factor settings and the time, IP address and country of its latest wrong sign-in codes, the history of sign-in attempts, which is kept for 30 days, the list of active sign-in lockouts, the unlock link a locked-out administrator can request by email, the audit log and, while it is sent, its copy kept on the service for two years, the reports visitors' browsers send while the site reviews its Content Security Policy, which are deleted within 30 days after the review ends — and, while reCAPTCHA is enabled, what the visitor's browser and your server send to Google, the daily score counts kept for the chart and the verification email. Read it and edit it to match the settings you actually run — the retention figures and the logging mode shown there are read from your own configuration, but the wording is a starting point, not legal advice.

It also answers core's **Tools → Export Personal Data** and **Tools → Erase Personal Data** requests: for an account, the plugin exports and erases its request-log entries, its stored last sign-in time, the IP address and last-active time of its signed-in sessions and its registered passkeys, and it exports its successful sign-ins from the login history and its two-factor settings. Two-factor settings are kept on erasure, and the response says so: an erasure request arrives by email, and acting on it would turn off the account's second factor. The time, IP address and country of the latest wrong sign-in codes are erased but not exported: a wrong code is as often entered by a stranger who holds the password as by the account holder. The erasure removes every login-history entry under the account's username or email address, failed attempts included; those are not exported, since a failed attempt under someone's name — and the IP address it came from — is as often a stranger's as the account holder's. Log entries from signed-out visitors are keyed to an IP address rather than to an account, so they cannot be matched to a personal-data request and are removed by the retention window instead.

When an account is deleted, the plugin deletes its request-log entries, its login-history entries under the account's username or email address, and the emails still queued for it, along with its passkeys.

The audit log (Tools → Audit log) keeps its records on this site for the retention period set in the audit log settings (30 days to two years, 30 days by default), then deletes them automatically. With a subscription and the “Diagnostic logs” agreement, a copy cleaned as described in (l) of External services is also kept on the Trafficmind service for two years. Until they are deleted, an account deleted later keeps its records as the site's history. An administrator can export the records; while the copy on the service is kept, a period reaching back further than the last day is exported from that copy, cleaned as it was sent, apart from the records not sent yet. Core's **Tools → Erase Personal Data** removes the details that identify a person from an account's records on this site; it does not reach the copy on the service.

= I enabled reCAPTCHA and now nobody can sign in. How do I switch it off? =

When reCAPTCHA cannot confirm a sign-in — Google unreachable, a revoked secret key, a script blocked by the browser — the sign-in is not refused outright: when the username and password are correct, the account's own email address is sent a one-time link that lets it sign in. If email delivery is broken at the same time, switch reCAPTCHA off from the command line:

* on a multisite network: `wp site option update durabl_recaptcha_enabled 0`
* on a single site: `wp option update durabl_recaptcha_enabled 0`

A visitor allowed by an allow rule under Web Firewall → Access Rules, whether it matches the IP address or the country, is never asked for reCAPTCHA either, and neither is one whose address is on the Trusted IP addresses list under Login Security → Settings → General.

= I moved the sign-in page and lost its address. How do I get back in? =

Login Security → Settings → Custom login URL serves the sign-in page at a path you choose and answers `/wp-login.php` and `/wp-admin` with a 404 page or a redirect for anyone not signed in. `/wp-signup.php` is answered the same way on a single site, and on a multisite network once you also choose a registration path. The password-reset and new-account emails already carry the new address. To serve the sign-in page at `/wp-login.php` again, add this line to `wp-config.php`:

`define( 'DURABL_DISABLE_CUSTOM_LOGIN_URL', true );`

Remove the line once you have signed in and checked the setting. From the command line, `wp site option update durabl_custom_login_enabled 0` (multisite) or `wp option update durabl_custom_login_enabled 0` (single site) switches the setting off for good.

= The firewall blocks me from my own site. How do I switch it off? =

Signed in as an administrator, you pass every firewall layer. If the firewall keeps you from reaching the sign-in page, switch it off from the server in one of two ways:

* add `define( 'DURABL_FIREWALL_DISABLED', true );` to `wp-config.php`, above the line that says to stop editing; remove it to switch the firewall on again
* run `wp durabl firewall disable`; `wp durabl firewall enable` switches it on again, and `wp durabl firewall status` shows whether it is on and what switched it off

Either way every firewall layer stops checking requests: the OWASP rules, IP and country rules, rate limits, custom rules, the challenge, the missing header check and AI crawler blocking. Your rules are kept, and requests are still logged. On a multisite network the switch covers every site. While the site is served through the Trafficmind edge, the edge applies the firewall rules before a request reaches your server, and this switch does not change that. The origin lock has its own switch: `define( 'DURABL_ORIGIN_LOCK_DISABLED', true );`.

= Does the firewall check pages served from a page cache? =

No. A page cache answers a request before WordPress loads Durabl: a caching plugin (WP Super Cache, W3 Total Cache, WP Rocket, LiteSpeed Cache and others) does it from the very start of WordPress, and a server cache (nginx, Varnish, LiteSpeed) or a CDN does it without running WordPress at all. A page served that way is not checked by the firewall — IP and country rules, rate limits, custom rules, the OWASP rules and the challenge do not apply to it — and it does not appear in Live Traffic. Sign-in, the admin area, forms, comments and every other request the cache passes to WordPress are checked as usual.

To check every request, serve the site through the Trafficmind edge, which applies the firewall before any cache, or exclude the pages that must be protected from your page cache. **Tools → Site Health** shows whether Durabl found a page cache on the site.

= Does Durabl send cache headers to my visitors? =

Not until you switch them on. **Caching → Configuration → Page caching** is available with the Caching add-on while the site is linked to a Trafficmind zone. Its main switch is off on a new installation. While it is on, an anonymous `GET` or `HEAD` request for a front-end page — search results and 404 pages included — a feed or a permanent redirect is answered with `Cache-Control: max-age=0, s-maxage=<lifetime>`. You set one lifetime for the whole site, from 1 second up to 14 days. `max-age=0` gives the browser no freshness lifetime; `s-maxage` tells the Trafficmind edge how long to keep the page. **Serve pages when site is down** is on by default and adds `stale-if-error=86400`. **Refresh feeds and redirects in background** is on by default and adds `stale-while-revalidate=300` to feeds and permanent redirects only, never to HTML pages: the edge serves the stored response while fetching an update. That directive also reaches browsers, so they may reuse the previous feed or redirect target for up to five minutes while revalidating it; switch this option off if that is not acceptable. Signed-in users, previews, the cart, checkout and account pages, password-protected posts, responses that set a cookie and requests carrying a commenter's or a shop session's cookie never get the header, and a `Cache-Control` the theme or another plugin already set is left alone. Switch Page caching off and Durabl stops sending `Cache-Control`; a page the edge already stored stays there until its lifetime ends or the cache is purged.

While the site is linked to a Trafficmind zone, a page answered to a signed-in user also carries `Tm-Cache-Response-Scope: request`, which tells the edge the answer is that user's own. A site not linked to a zone never gets it.

= I lost my authenticator and my backup codes. How do I get back in? =

Another administrator can reset two-factor authentication for your account: on a single site any administrator, on a multisite network a super administrator. They open **Users**, edit your account, tick **Reset two-factor authentication for this account** and click **Update User**. If nobody else can sign in, someone with shell access to the server can run `wp durabl two-factor reset <user>`, where `<user>` is the user ID, login or email address; add `--skip-email` to skip the notification. Either way the account's authenticator app or email codes and its backup codes are removed, the account is signed out of every session, the account holder is emailed and the reset is recorded in the plugin log. Sign in with your password and set up two-factor authentication again. Nobody can reset their own account this way: if you can still sign in, turn it off under **Login Security → My 2FA**.

= Does Durabl load the Durabl logo from a remote CDN? =

No. The Durabl logo used by the firewall error templates is bundled with the plugin and loaded from the plugin assets directory.

= Does Durabl send every visitor request to a GeoIP service? =

No. The DB-IP country and ASN databases are downloaded periodically (delivered by the Trafficmind platform) and then used locally by the plugin. Visitor requests are not sent to DB-IP or any other GeoIP service.

= Does Durabl load fonts from Google Fonts or a remote CDN? =

No. The Inter font used by the admin UI and the firewall error pages, and the Roboto Mono font used for two-factor recovery codes, are bundled with the plugin and served from the plugin assets directory. The visitor's browser never contacts Google for fonts — the only Google service the plugin can use is reCAPTCHA, and only while you enable it (see **External services**, item 3). The bundled fonts are licensed under the SIL Open Font License 1.1 (see assets/fonts/OFL.txt for Inter and assets/fonts/RobotoMono-OFL.txt for Roboto Mono).

= Where is the source code of the admin interface? =

The admin interface is a React application, shipped compiled and minified in `frontend/build`. Its human-readable source code, together with the build configuration, is published for every version at https://github.com/Trafficmind/durabl, in the `frontend` directory of the version's tag (`vX.Y.Z`, for example `v1.0.0`). To rebuild it, run `npm ci` and `npm run build` in that directory.

== Changelog ==

= 1.0.0 =
Initial release.

* When Trafficmind rejects the site's connection, paid features stop until a request is accepted again or the site is reconnected. The stored plan is kept, so access returns as soon as Trafficmind accepts the connection.
* Removing the plugin from a copy of the site, such as a staging site cloned from the same database, leaves the Trafficmind connection, the seat and the CDN storage of the original site in place.
* A failed database update is reported in an admin notice and in Site Health instead of being retried silently.
* Sites connected with a build earlier than 1.0.0 have no address on record, so a copy of the site cannot be told apart from the original. Until an administrator confirms the address in Durabl → Settings, the actions that would disconnect the account, unlink the domain or change the subscription are unavailable; confirming makes no change to the Trafficmind account.
