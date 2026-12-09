<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * The static images of the plugin's emails: the header, the country flags, the KPI trend arrows and the
 * status icons, the PNG files of `assets/email/`.
 *
 * The supported model:
 * - An email links each static image it shows from Durabl's image host, {@see self::BASE_URL}
 *   ({@see self::url()}), as the emails of the Trafficmind platform do. The recipient's mail program
 *   fetches the image when the email is opened (the readme's `== External services ==`). An image is
 *   not embedded: Gmail lists an embedded image as an attachment. Only the images drawn from an
 *   email's data (maps, sparklines) travel inside the message (`Graphics/CLAUDE.md`).
 * - An image is one file name of {@see self::FILES} or `flag-<code>.png` for a code of {@see self::FLAGS};
 *   any other name has no image, so an unknown flag shows no flag. `EmailAssetsTest` holds the two lists
 *   equal to the PNG files of the directory. A string from an email's data never reaches a URL: only a
 *   listed name is linked.
 * - The image host serves the files of this directory under the same names: a new or changed image is
 *   uploaded there before a release that shows it. The plugin links only {@see self::local_files()} from
 *   itself ({@see self::local_url()}): the `document` page's header, which a browser shows, and the images
 *   of {@see self::NOT_ON_HOST}. The release ZIP keeps only those files of the directory (`release.sh`), so
 *   no other name has a local URL.
 */
final class EmailAssets {

	/** The images' directory, relative to the plugin's root. */
	private const DIRECTORY = 'assets/email/';

	/** Durabl's image host, which serves the files of {@see self::DIRECTORY} under the same names. */
	public const BASE_URL = 'https://cdn.durabl.net/email/';

	/** The images other than the flags. */
	public const FILES = array(
		'arrow-down-right-green.png',
		'arrow-down-right.png',
		'arrow-right.png',
		'arrow-up-right-red.png',
		'arrow-up-right.png',
		'header-background.png',
		'header-wide.png',
		'logo.png',
		'status-check.png',
	);

	/** The header of the `document` page, which a browser shows: linked from the plugin ({@see self::local_url()}). */
	public const DOCUMENT_HEADER = 'header-wide.png';

	/**
	 * The images the image host does not serve yet, or serves in an old version: an email links them from
	 * the plugin ({@see self::url()}). Remove an entry once the file is uploaded to the image host.
	 */
	public const NOT_ON_HOST = array(
		'header-background.png',
		'logo.png',
		'status-check.png',
	);

	/** The codes of the round flags, `flag-<code>.png`: the countries and areas of the flag set, and `other` for a globe. */
	public const FLAGS = array(
		'ad',
		'ae',
		'af',
		'ag',
		'ai',
		'al',
		'am',
		'ao',
		'aq',
		'ar',
		'as',
		'at',
		'au',
		'aw',
		'ax',
		'az',
		'ba',
		'bb',
		'bd',
		'be',
		'bf',
		'bg',
		'bh',
		'bi',
		'bj',
		'bl',
		'bm',
		'bn',
		'bo',
		'bq',
		'br',
		'bs',
		'bt',
		'bv',
		'bw',
		'by',
		'bz',
		'ca',
		'cc',
		'cd',
		'cf',
		'cg',
		'ch',
		'ci',
		'ck',
		'cl',
		'cm',
		'cn',
		'co',
		'cp',
		'cr',
		'cu',
		'cv',
		'cw',
		'cx',
		'cy',
		'cz',
		'de',
		'dg',
		'dj',
		'dk',
		'dm',
		'do',
		'dz',
		'ec',
		'ee',
		'eg',
		'eh',
		'er',
		'es',
		'et',
		'eu',
		'fi',
		'fj',
		'fk',
		'fm',
		'fo',
		'fr',
		'ga',
		'gb',
		'gd',
		'ge',
		'gf',
		'gg',
		'gh',
		'gi',
		'gl',
		'gm',
		'gn',
		'gp',
		'gq',
		'gr',
		'gs',
		'gt',
		'gu',
		'gw',
		'gy',
		'hk',
		'hm',
		'hn',
		'hr',
		'ht',
		'hu',
		'ic',
		'id',
		'ie',
		'il',
		'im',
		'in',
		'io',
		'iq',
		'ir',
		'is',
		'it',
		'je',
		'jm',
		'jo',
		'jp',
		'ke',
		'kg',
		'kh',
		'ki',
		'km',
		'kn',
		'kp',
		'kr',
		'kw',
		'ky',
		'kz',
		'la',
		'lb',
		'lc',
		'li',
		'lk',
		'lr',
		'ls',
		'lt',
		'lu',
		'lv',
		'ly',
		'ma',
		'mc',
		'md',
		'me',
		'mf',
		'mg',
		'mh',
		'mk',
		'ml',
		'mm',
		'mn',
		'mo',
		'mp',
		'mq',
		'mr',
		'ms',
		'mt',
		'mu',
		'mv',
		'mw',
		'mx',
		'my',
		'mz',
		'na',
		'nc',
		'ne',
		'nf',
		'ng',
		'ni',
		'nl',
		'no',
		'np',
		'nr',
		'nu',
		'nz',
		'om',
		'other',
		'pa',
		'pc',
		'pe',
		'pf',
		'pg',
		'ph',
		'pk',
		'pl',
		'pm',
		'pn',
		'pr',
		'ps',
		'pt',
		'pw',
		'py',
		'qa',
		're',
		'ro',
		'rs',
		'ru',
		'rw',
		'sa',
		'sb',
		'sc',
		'sd',
		'se',
		'sg',
		'sh',
		'si',
		'sj',
		'sk',
		'sl',
		'sm',
		'sn',
		'so',
		'sr',
		'ss',
		'st',
		'sv',
		'sx',
		'sy',
		'sz',
		'tc',
		'td',
		'tf',
		'tg',
		'th',
		'tj',
		'tk',
		'tl',
		'tm',
		'tn',
		'to',
		'tr',
		'tt',
		'tv',
		'tw',
		'tz',
		'ua',
		'ug',
		'um',
		'un',
		'us',
		'uy',
		'uz',
		'va',
		'vc',
		've',
		'vg',
		'vi',
		'vn',
		'vu',
		'wf',
		'ws',
		'xk',
		'ye',
		'yt',
		'za',
		'zm',
		'zw',
	);

	/**
	 * The URL an email links an image by: the image host's ({@see self::BASE_URL}), or the plugin's own for
	 * an image of {@see self::NOT_ON_HOST}, kept only on a saved host ({@see OriginAuth::saved_host_url()});
	 * the image host's when that URL cannot be built. '' for a name that is not one of the images.
	 *
	 * @param string $file A file name such as `logo.png` or `flag-de.png`.
	 */
	public static function url( string $file ): string {
		if ( ! in_array( $file, self::names(), true ) ) {
			return '';
		}

		if ( in_array( $file, self::NOT_ON_HOST, true ) ) {
			$local = self::local_url( $file );
			if ( '' !== $local && '' !== OriginAuth::saved_host_url( $local ) ) {
				return $local;
			}
		}

		return self::BASE_URL . $file;
	}

	/**
	 * The plugin's own URL of an image of {@see self::local_files()}, or '' for any other name: the release
	 * ZIP ships no other file of the directory. An email links the image host's copy instead ({@see self::url()}).
	 *
	 * @param string $file A file name such as `header-wide.png`.
	 */
	public static function local_url( string $file ): string {
		if ( ! in_array( $file, self::local_files(), true ) || ! defined( 'DURABL_PLUGIN_URL' ) ) {
			return '';
		}

		return DURABL_PLUGIN_URL . self::DIRECTORY . $file;
	}

	/**
	 * The images the plugin links from itself, and so the only files of the directory the release ZIP keeps
	 * (`release.sh`): the `document` page's header and the images the image host does not serve yet.
	 *
	 * @return string[]
	 */
	public static function local_files(): array {
		return array_values( array_unique( array_merge( array( self::DOCUMENT_HEADER ), self::NOT_ON_HOST ) ) );
	}

	/**
	 * Every image name, flags included.
	 *
	 * @return string[]
	 */
	public static function names(): array {
		$names = self::FILES;
		foreach ( self::FLAGS as $code ) {
			$names[] = 'flag-' . $code . '.png';
		}

		return $names;
	}
}
