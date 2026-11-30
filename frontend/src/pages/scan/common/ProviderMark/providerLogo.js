import googleLogo from 'assets/brand/Google.svg';
import operaLogo from 'assets/brand/Opera.svg';
import spamhausLogo from 'assets/brand/Spamhaus.svg';
import virusTotalLogo from 'assets/brand/VirusTotal.svg';
import mcafeeLogo from 'assets/brand/reputation/McAfee.png';
import sucuriLogo from 'assets/brand/reputation/Sucuri.png';
import esetLogo from 'assets/brand/reputation/Eset.svg';
import yandexLogo from 'assets/brand/reputation/Yandex.svg';
import adguardLogo from 'assets/brand/reputation/AdGuard.svg';
import talosLogo from 'assets/brand/reputation/Talos.png';
import bitdefenderLogo from 'assets/brand/reputation/Bitdefender.png';
import malwarebytesLogo from 'assets/brand/reputation/Malwarebytes.png';
import scamAdviserLogo from 'assets/brand/reputation/ScamAdviser.png';
import trendMicroLogo from 'assets/brand/reputation/TrendMicro.png';

// Providers drawn with their own logo (Figma 9727:112806, plus the gateway's
// Spamhaus, VirusTotal and the other Domain Reputation providers), keyed by the
// first word of the lower-cased name ("Google Safe Browsing" → google).
const LOGOS = {
	google: googleLogo,
	mcafee: mcafeeLogo,
	sucuri: sucuriLogo,
	eset: esetLogo,
	yandex: yandexLogo,
	opera: operaLogo,
	spamhaus: spamhausLogo,
	virustotal: virusTotalLogo,
	adguard: adguardLogo,
	cisco: talosLogo,
	bitdefender: bitdefenderLogo,
	malwarebytes: malwarebytesLogo,
	scamadviser: scamAdviserLogo,
	trend: trendMicroLogo,
};

const FULL_SIZE = new Set( [ 'eset', 'yandex' ] );

// A Domain Reputation row's id → its `LOGOS` key. The ids are the panel's own
// (a snapshot row), plus the name-derived id the backend's catalogue gives a
// provider whose name differs from it (`sucuri_sitecheck`). A row with an id is
// matched on it alone, never on its name: the panel also sends rows an admin
// names after a list (`blacklist_sync_*`, `feed_*`).
const LOGO_BY_ID = {
	google_transparency: 'google',
	google_safe_browsing: 'google',
	yandex_safe_browsing: 'yandex',
	spamhaus_intel: 'spamhaus',
	sucuri_labs: 'sucuri',
	sucuri_sitecheck: 'sucuri',
	eset: 'eset',
	virustotal: 'virustotal',
	mcafee: 'mcafee',
	bitdefender: 'bitdefender',
	cisco_talos: 'cisco',
	malwarebytes: 'malwarebytes',
	adguard: 'adguard',
	scamadviser: 'scamadviser',
	trend_micro: 'trend',
};

// Domain Reputation logos a row reaches only by its id: matched on a name's
// first word, "Cisco Umbrella" would borrow the Talos logo.
const ID_ONLY = new Set( [
	'adguard',
	'cisco',
	'bitdefender',
	'malwarebytes',
	'scamadviser',
	'trend',
] );

// Own keys only: a name or id such as `constructor` must not reach the prototype.
const own = ( map, key ) =>
	Object.prototype.hasOwnProperty.call( map, key ) ? map[ key ] : null;

/**
 * The `LOGOS` key of a provider: by its id when the row has one, otherwise by
 * the first word of its name (the Server IP rows, which carry no id), never
 * one of `ID_ONLY`.
 *
 * @param {string} id   Provider id, or ''.
 * @param {string} name Provider name.
 * @return {?string} The key, or null when the provider has no logo.
 */
const logoKey = ( id, name ) => {
	if ( '' !== id ) {
		return own( LOGO_BY_ID, id );
	}
	const key = String( name ).trim().toLowerCase().split( /\s+/ )[ 0 ];
	return ID_ONLY.has( key ) ? null : key;
};

/**
 * A provider's logo, or null when it has none.
 *
 * @param {*}      id   The row's provider id; anything but a string is none.
 * @param {string} name Provider name.
 * @return {?{src: string, full: boolean}} The logo and whether it fills the
 *                                         mark (no padding).
 */
export const providerLogo = ( id, name ) => {
	const key = logoKey( typeof id === 'string' ? id.trim() : '', name );
	const src = key ? own( LOGOS, key ) : null;
	return src ? { src, full: FULL_SIZE.has( key ) } : null;
};
