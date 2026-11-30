/**
 * The config text the Origin Protection manual hands the operator: an allowlist
 * that closes the origin to everything but the Trafficmind edge. Pure, so the
 * exact bytes pasted into a production webserver are pinned by tests.
 *
 * **Both variants test the TCP peer, never the client IP a proxy header claims.**
 * nginx's `real_ip` and Apache's `mod_remoteip` rewrite `$remote_addr` /
 * `REMOTE_ADDR` to the visitor's address, so a plain `allow` / `Require ip`
 * would test the visitor and close the site to everyone. `$realip_remote_addr`
 * and `%{CONN_REMOTE_ADDR}` are the connection's own address with or without
 * those modules, so one config serves both setups.
 *
 * Loopback is always allowed: WP-Cron and the plugin's own loopback requests
 * come from the server itself.
 */

import { NetworkSiteDnsStatus } from '../../networkSites/networkSiteStatus';

export const SERVER_NGINX = 'nginx';
export const SERVER_APACHE = 'apache';
export const ACTION_INSTALL = 'install';
export const ACTION_ROLLBACK = 'rollback';

const LOOPBACK = [ '127.0.0.1', '::1' ];

export const NGINX_MAP_PATH = '/etc/nginx/conf.d/trafficmind-origin-map.conf';
export const NGINX_SNIPPET_PATH = '/etc/nginx/snippets/trafficmind-origin.conf';
export const NGINX_INCLUDE_LINE = `include ${ NGINX_SNIPPET_PATH };`;
export const NGINX_RELOAD = 'sudo nginx -t && sudo systemctl reload nginx';
export const NGINX_MKDIR = `sudo mkdir -p ${ NGINX_SNIPPET_PATH.replace(
	/\/[^/]+$/,
	''
) }`;

// Every line the include was added on, for rollback. Neither generated file
// names itself, so only the server blocks match.
export const NGINX_FIND_INCLUDES = `sudo grep -rn "${ NGINX_SNIPPET_PATH.split(
	'/'
).pop() }" /etc/nginx/`;
export const NGINX_REMOVE_FILES = `sudo rm -f ${ NGINX_SNIPPET_PATH } ${ NGINX_MAP_PATH }`;

export const APACHE_BEGIN = '# BEGIN Trafficmind Origin Protection';
export const APACHE_END = '# END Trafficmind Origin Protection';
export const APACHE_RELOAD =
	'sudo apachectl configtest && sudo systemctl reload apache2';

// First line of each file the search finds: combine its rules with the block's
// instead of replacing them. A folder the site closes stays closed.
export const APACHE_AUTH_MERGING = 'AuthMerging And';

const HEADER = '# Trafficmind Origin Protection: only the Trafficmind edge';

/**
 * Every edge entry, IPv4 first, de-duplicated. Tolerates a missing or partial
 * payload so a caller can ask before the read has answered.
 *
 * @param {{ipv4?: string[], ipv6?: string[]}} [ranges]
 * @return {string[]} entries
 */
export const edgeEntries = ( ranges ) => [
	...new Set( [ ...( ranges?.ipv4 ?? [] ), ...( ranges?.ipv6 ?? [] ) ] ),
];

/**
 * Whether there is anything to allow. With no edge entries the allowlist would
 * hold loopback alone and close the origin to the edge too, so the manual
 * withholds the install steps until the first preset refresh has landed.
 *
 * @param {{ipv4?: string[], ipv6?: string[]}} [ranges]
 * @return {boolean} true when at least one edge entry exists
 */
export const hasEdgeRanges = ( ranges ) => edgeEntries( ranges ).length > 0;

const allowed = ( ranges ) => [
	...new Set( [ ...LOOPBACK, ...edgeEntries( ranges ) ] ),
];

/**
 * nginx `http {}` part: a `geo` on the connection address. `geo` is only valid
 * in `http {}`, which stock packages read `conf.d/*.conf` into.
 *
 * @param {{ipv4?: string[], ipv6?: string[]}} ranges
 * @return {string} file content for {@link NGINX_MAP_PATH}
 */
export const buildNginxMap = ( ranges ) =>
	[
		HEADER,
		'geo $realip_remote_addr $trafficmind_origin_allowed {',
		'    default 0;',
		...allowed( ranges ).map( ( entry ) => `    ${ entry } 1;` ),
		'}',
		'',
	].join( '\n' );

/**
 * nginx `server {}` part, included into every server block of the site. Static:
 * the ranges live in the map, so an IP-list update touches one file.
 *
 * @return {string} file content for {@link NGINX_SNIPPET_PATH}
 */
export const buildNginxSnippet = () =>
	[
		HEADER,
		'if ($trafficmind_origin_allowed = 0) {',
		'    return 403;',
		'}',
		'',
	].join( '\n' );

/**
 * Apache 2.4 block for `.htaccess` or a `<Directory>` of the site. Deliberately
 * not wrapped in `<IfModule>`: a server that cannot read it should fail loudly
 * rather than silently leave the origin open. The markers are what rollback
 * deletes between.
 *
 * @param {{ipv4?: string[], ipv6?: string[]}} ranges
 * @return {string} the block, markers included
 */
export const buildApacheBlock = ( ranges ) =>
	[
		APACHE_BEGIN,
		'<RequireAny>',
		...allowed( ranges ).map(
			( entry ) =>
				`    Require expr "%{CONN_REMOTE_ADDR} -ipmatch '${ entry }'"`
		),
		'</RequireAny>',
		APACHE_END,
		'',
	].join( '\n' );

const hostOrPlaceholder = ( host ) => host || 'example.com';
const pathOrPlaceholder = ( path ) => path || 'WP_ROOT';

/**
 * One command that writes a file: the operator pastes it into a shell instead of
 * opening an editor. The quoted `'EOF'` keeps the shell from expanding the
 * `$variables` nginx needs verbatim, and a rerun overwrites the file — which is
 * what updating the IP list takes.
 *
 * @param {string} path    absolute file path
 * @param {string} content file content, ending in a newline
 * @return {string} a `sudo tee` here-document
 */
export const buildWriteFile = ( path, content ) =>
	`sudo tee ${ path } > /dev/null <<'EOF'\n${ content }EOF`;

/**
 * Step 1 as one command: write the list of allowed addresses.
 *
 * @param {{ipv4?: string[], ipv6?: string[]}} ranges
 * @return {string} the command
 */
export const buildNginxWriteMap = ( ranges ) =>
	buildWriteFile( NGINX_MAP_PATH, buildNginxMap( ranges ) );

/**
 * Step 2 as one paste: the rule file's folder may not exist yet, so it is
 * created first.
 *
 * @return {string} the commands
 */
export const buildNginxWriteSnippet = () =>
	`${ NGINX_MKDIR }\n${ buildWriteFile(
		NGINX_SNIPPET_PATH,
		buildNginxSnippet()
	) }`;

/**
 * WordPress's own `.htaccess`, where the Apache block goes. `WP_ROOT` until the
 * path is known, like `SERVER_IP` in the verify command.
 *
 * @param {string} path the WordPress folder, no trailing slash
 * @return {string} the file path
 */
export const buildHtaccessPath = ( path ) =>
	`${ pathOrPlaceholder( path ) }/.htaccess`;

/**
 * Nested `.htaccess` files with access rules of their own. Apache's default
 * (`AuthMerging Off`) lets a subfolder's `Require` *replace* the block for that
 * folder, so a `Require all granted` there reopens it to direct requests.
 * `-mindepth 2` skips the root file the block itself lives in; the anchored
 * pattern skips commented-out rules.
 *
 * @param {string} path the WordPress folder, no trailing slash
 * @return {string} a find command
 */
export const buildApacheFindNested = ( path ) =>
	`find ${ pathOrPlaceholder(
		path
	) } -mindepth 2 -name .htaccess -exec grep -lE '^[[:space:]]*(Require|Order|Allow|Deny|Satisfy)[[:space:]]' {} +`;

/**
 * Where the site's server blocks are: one printed line per `server_name` that
 * names the host, as `file:line` — usually two, HTTP and HTTPS. `grep -r` does
 * not follow the `sites-enabled` symlinks, so Debian layouts list each once.
 *
 * @param {string} host the site's host name
 * @return {string} a grep command over /etc/nginx
 */
export const buildNginxFindServers = ( host ) =>
	`sudo grep -rn "server_name" /etc/nginx/ | grep -F "${ hostOrPlaceholder(
		host
	) }"`;

/**
 * A server block with the include in place: the block's first line, at its own
 * level and never inside a `location {}`. First because `if` / `return` /
 * `rewrite` run in the order they appear, and certbot puts its redirect `if`
 * above `server_name` — an include below it never runs on that block.
 *
 * @param {string} host the site's host name
 * @return {string} an illustrative server block
 */
export const buildNginxServerExample = ( host ) =>
	[
		'server {',
		`    ${ NGINX_INCLUDE_LINE }   # <- add this line`,
		'',
		'    listen 443 ssl;',
		`    server_name ${ hostOrPlaceholder( host ) };`,
		'',
		'    # ... everything else in the block stays as it is',
		'    location / {',
		'        ...',
		'    }',
		'}',
		'',
	].join( '\n' );

/**
 * The direct-to-origin probe, one line per port: resolve the site's host to the
 * server's own address, bypassing the edge. Both ports, because a server behind
 * a proxy often serves HTTP only — a lone HTTPS probe then prints `000` and says
 * nothing about the rules. `-k` because such a server often carries an origin
 * certificate a client does not trust.
 *
 * @param {string} host the site's host name
 * @return {string} two curl commands, each expected to print 403 (or 000 for a
 *                  port the server does not listen on) once installed
 */
export const buildVerifyCommand = ( host ) => {
	const name = hostOrPlaceholder( host );
	return [
		`curl -sk -o /dev/null -w "HTTPS: %{http_code}\\n" --resolve ${ name }:443:SERVER_IP https://${ name }/`,
		`curl -s -o /dev/null -w "HTTP:  %{http_code}\\n" --resolve ${ name }:80:SERVER_IP http://${ name }/`,
	].join( '\n' );
};

/**
 * What the card can say about the proxy. `unknown` while the assignment status
 * is still being computed or could not be read: claiming "not served through
 * Trafficmind" then would be a guess dressed as a fact.
 *
 * @param {Object}  root0
 * @param {boolean} root0.registered a domain is connected
 * @param {string}  root0.syncTone   nameservers synced: on | off | unknown
 * @param {string}  root0.proxyTone  proxy record present: on | off | unknown
 * @return {'on'|'off'|'unknown'} proxy state
 */
export const proxyStateFrom = ( { registered, syncTone, proxyTone } ) => {
	if ( ! registered ) {
		return 'off';
	}
	if ( syncTone === 'unknown' || proxyTone === 'unknown' ) {
		return 'unknown';
	}
	return syncTone === 'on' && proxyTone === 'on' ? 'on' : 'off';
};

// One page of `GET /network-sites`: past it the card cannot vouch for every
// host.
export const NETWORK_PAGE_SIZE = 100;

// A host the panel has not classified yet, or could not: no claim either way.
const UNDECIDED = [
	NetworkSiteDnsStatus.UNKNOWN,
	NetworkSiteDnsStatus.NOT_REPORTED,
];

/**
 * What the network's other hosts say about the proxy. The rules do not stop at
 * the main site's host: the Apache block lives in the one `.htaccess` every blog
 * of the network is served through, and an nginx server block often answers for
 * several hosts. So a host that does not come through the edge — not proxied, no
 * record, outside the zone — would get 403 for every visitor once installed.
 *
 * `unknown` until that can be answered for every host: the settings or the page
 * have not arrived, the panel did not answer, a host is unclassified, or the
 * network is larger than one page.
 *
 * @param {Object}  root0
 * @param {boolean} [root0.multipleHosts]  `multiple_hosts` of `/network-sites/settings`; undefined until read
 * @param {Array}   [root0.sites]          rows of `GET /network-sites`
 * @param {number}  [root0.total]          the network's blog count
 * @param {boolean} [root0.panelAvailable] false when the panel did not answer
 * @return {{state: 'on'|'off'|'unknown', hosts: string[]}} state, and the hosts that bypass the edge
 */
export const networkProxyState = ( {
	multipleHosts,
	sites,
	total,
	panelAvailable,
} ) => {
	if ( multipleHosts === false ) {
		return { state: 'on', hosts: [] };
	}
	if (
		multipleHosts !== true ||
		! Array.isArray( sites ) ||
		panelAvailable === false
	) {
		return { state: 'unknown', hosts: [] };
	}

	// The main site's host is decided by its own assignment status.
	const others = sites.filter( ( site ) => ! site?.is_main );
	const status = ( site ) =>
		site?.dns_status
			? String( site.dns_status )
			: NetworkSiteDnsStatus.NOT_REPORTED;

	const hosts = [
		...new Set(
			others
				.filter(
					( site ) =>
						status( site ) !== NetworkSiteDnsStatus.PROXIED &&
						! UNDECIDED.includes( status( site ) )
				)
				.map( ( site ) => String( site.host ?? '' ) )
				.filter( Boolean )
		),
	];
	if ( hosts.length > 0 ) {
		return { state: 'off', hosts };
	}
	if (
		( total ?? 0 ) > sites.length ||
		others.some( ( site ) => UNDECIDED.includes( status( site ) ) )
	) {
		return { state: 'unknown', hosts: [] };
	}

	return { state: 'on', hosts: [] };
};

/**
 * The card's proxy state: the main site's and the network's together. `off`
 * wins over `unknown` — one host known to bypass the edge is enough to warn.
 *
 * @param {'on'|'off'|'unknown'} own     the main site's host
 * @param {'on'|'off'|'unknown'} network {@link networkProxyState}
 * @return {'on'|'off'|'unknown'} proxy state
 */
export const combineProxyState = ( own, network ) => {
	if ( own === 'off' || network === 'off' ) {
		return 'off';
	}
	if ( own === 'unknown' || network === 'unknown' ) {
		return 'unknown';
	}
	return 'on';
};

/**
 * Whether the card's own notice says this domain is not served through
 * Trafficmind — the `off` state with no other host to name, which is the
 * warning `ProxyNotice` prints. The lock's paused line leaves its reason out
 * then, rather than saying it twice (`pausedReason()`).
 *
 * @param {'on'|'off'|'unknown'} proxyState
 * @param {string[]}             [bypassingHosts] hosts of the network not served through Trafficmind
 * @return {boolean} true when that warning is on the card
 */
export const saysNotServed = ( proxyState, bypassingHosts = [] ) =>
	proxyState === 'off' && 0 === bypassingHosts.length;

// What the card says about the proxy, one notice per case (`proxyNotice()`).
export const ProxyNotices = {
	HOSTS_NOT_SERVED: 'hosts_not_served',
	SERVED: 'served',
	UNKNOWN: 'unknown',
	NOT_SERVED: 'not_served',
};

/**
 * Which notice the card shows about the proxy. Only the two `off` cases warn —
 * naming the network's hosts that bypass the edge when there are any, since the
 * rules would close those sites too; `unknown` must not claim the domain is
 * unproxied.
 *
 * @param {'on'|'off'|'unknown'} proxyState
 * @param {string[]}             [bypassingHosts] hosts of the network not served through Trafficmind
 * @return {string} one of `ProxyNotices`
 */
export const proxyNotice = ( proxyState, bypassingHosts = [] ) => {
	if ( proxyState === 'off' && bypassingHosts.length > 0 ) {
		return ProxyNotices.HOSTS_NOT_SERVED;
	}
	if ( proxyState === 'on' ) {
		return ProxyNotices.SERVED;
	}
	if ( proxyState === 'unknown' ) {
		return ProxyNotices.UNKNOWN;
	}
	return ProxyNotices.NOT_SERVED;
};

/**
 * The half the card opens on until the operator picks one. Install only when the
 * domain is known to be proxied: rollback is harmless to read, while an
 * allowlist left in place once the edge stops forwarding takes the site offline
 * — so an unproxied domain, or one whose state is unknown, opens on the way back.
 *
 * @param {'on'|'off'|'unknown'} proxyState
 * @return {string} {@link ACTION_INSTALL} or {@link ACTION_ROLLBACK}
 */
export const defaultAction = ( proxyState ) =>
	proxyState === 'on' ? ACTION_INSTALL : ACTION_ROLLBACK;
