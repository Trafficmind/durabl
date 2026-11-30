import { __ } from 'lib/i18n';
import { WafSource } from 'lib/wafSource';

// Every sentence in its own `__()` call and chosen by key: a ternary between two
// `__()` calls is folded by the minifier into one call the extractor cannot read.
const COPY = {
	siteCli: __(
		'The firewall is switched off on this server, so none of your rules are checked. It was switched off with the WP-CLI command wp durabl firewall disable. Run wp durabl firewall enable to switch it on again.'
	),
	siteConfig: __(
		'The firewall is switched off on this server, so none of your rules are checked. DURABL_FIREWALL_DISABLED is set in wp-config.php. Remove that line to switch it on again.'
	),
	siteBoth: __(
		'The firewall is switched off on this server, so none of your rules are checked. It is switched off by DURABL_FIREWALL_DISABLED in wp-config.php and with the WP-CLI command wp durabl firewall disable. Remove that line and run wp durabl firewall enable to switch it on again.'
	),
	networkCli: __(
		'The firewall is switched off on this server, so your rules are not checked on sites that do not go through Trafficmind. It was switched off with the WP-CLI command wp durabl firewall disable. Run wp durabl firewall enable to switch it on again.'
	),
	networkConfig: __(
		'The firewall is switched off on this server, so your rules are not checked on sites that do not go through Trafficmind. DURABL_FIREWALL_DISABLED is set in wp-config.php. Remove that line to switch it on again.'
	),
	networkBoth: __(
		'The firewall is switched off on this server, so your rules are not checked on sites that do not go through Trafficmind. It is switched off by DURABL_FIREWALL_DISABLED in wp-config.php and with the WP-CLI command wp durabl firewall disable. Remove that line and run wp durabl firewall enable to switch it on again.'
	),
};

// `firewall_disabled_by` as the backend reports it (`Waf\FirewallOverride`).
const SOURCE_CONFIG = 'config';

/**
 * The caution line saying the emergency firewall switch is on, or null.
 *
 * Shown only while rules are meant to run on this server (`enforced: local`): the
 * switch changes nothing at the edge. It offers no action, since the switch is
 * turned off on the server only.
 *
 * @param {Object|undefined} enforcement `GET /waf/enforcement`.
 * @return {{tone: string, text: string}|null} The line, or null.
 */
export const wafDisabledNotice = ( enforcement ) => {
	const source = enforcement?.firewall_disabled_by;
	if ( ! source || enforcement.enforced !== WafSource.LOCAL ) {
		return null;
	}

	let key = source === SOURCE_CONFIG ? 'Config' : 'Cli';
	if ( source === SOURCE_CONFIG && enforcement.firewall_disabled_with_cli ) {
		key = 'Both';
	}
	const scope = enforcement.network ? 'network' : 'site';

	return { tone: 'caution', text: COPY[ scope + key ] };
};
