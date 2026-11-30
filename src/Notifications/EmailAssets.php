<?php

namespace Durabl\Plugin\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * The static images of the plugin's emails: the header, the country flags, the KPI trend arrows and the
 * status icons, the PNG files of `assets/email/`, which ship with the plugin.
 *
 * The supported model:
 * - An email `wp_mail()` sends carries each image it shows inside the message, as an inline attachment
 *   its HTML names by `cid:` ({@see self::image()}), like the maps and sparklines (`Graphics/CLAUDE.md`).
 *   The recipient's mail program never fetches an image from a host, the image host included; an email
 *   that cannot carry them is sent without them, its images' alt texts in their place.
 * - An image is one file name of {@see self::FILES} or `flag-<code>.png` for a code of {@see self::FLAGS};
 *   any other name has no image, so an unknown flag shows no flag. `EmailAssetsTest` holds the two lists
 *   equal to the PNG files of the directory.
 * - The content id is `<name without .png>.<8 hex digits>@durabl.net`, at most {@see self::MAX_CID_LENGTH}
 *   characters (`EmailAssetsTest` holds every image to it), random per render, so neither it
 *   nor the file name says anything the email's text does not. A string from an email's data never
 *   reaches a file name, a path or a content id: only a listed name is read.
 * - The emails the Trafficmind platform renders and sends load the same images from Durabl's image host,
 *   `https://cdn.durabl.net/email/`, which is uploaded from this directory; that is the platform's
 *   concern, not the plugin's.
 */
final class EmailAssets {

	/** The images' directory, relative to the plugin's root. */
	private const DIRECTORY = 'assets/email/';

	/** A content id of an email image: its name, a random suffix and the brand's domain. */
	public const CID_PATTERN = '/^[a-z0-9-]+\.[0-9a-f]{8}@durabl\.net$/D';

	/**
	 * The longest content id an email may carry: PHPMailer's `mail` transport RFC 2047-encodes a longer
	 * `Content-ID`, which then no longer matches the `cid:` in the HTML (`Graphics/CLAUDE.md`). It holds
	 * an image name of up to 27 characters without `.png`.
	 */
	public const MAX_CID_LENGTH = 47;

	/** The type of every email image. */
	public const TYPE = 'image/png';

	/** The images other than the flags. */
	public const FILES = array(
		'arrow-down-right-green.png',
		'arrow-down-right.png',
		'arrow-right.png',
		'arrow-up-right-red.png',
		'arrow-up-right.png',
		'header-wide.png',
		'header.png',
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
	 * One email image as an inline attachment, `{cid, content, filename, type}`, with a fresh content id; null
	 * for a name that is not one of the images, or a file that cannot be read.
	 *
	 * @param string $file A file name such as `header.png` or `flag-de.png`.
	 * @return array{cid: string, content: string, filename: string, type: string}|null
	 */
	public static function image( string $file ): ?array {
		if ( ! in_array( $file, self::names(), true ) ) {
			return null;
		}

		$path = self::path( $file );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin resource, not a remote URL.
		$content = is_readable( $path ) ? file_get_contents( $path ) : false;
		if ( ! is_string( $content ) || '' === $content ) {
			return null;
		}

		try {
			$suffix = bin2hex( random_bytes( 4 ) );
		} catch ( \Throwable $throwable ) {
			return null;
		}

		return array(
			'cid'      => substr( $file, 0, -4 ) . '.' . $suffix . '@durabl.net',
			'content'  => $content,
			'filename' => $file,
			'type'     => self::TYPE,
		);
	}

	/**
	 * Whether an attachment is one email image as {@see self::image()} builds it: a content id that passes
	 * {@see self::CID_PATTERN} and names one of the images, that image's file name, the PNG type and some
	 * content. The transport checks it again before it embeds the image.
	 *
	 * @param array<string, mixed> $attachment
	 */
	public static function is_attachment( array $attachment ): bool {
		$cid      = $attachment['cid'] ?? null;
		$filename = $attachment['filename'] ?? null;
		$content  = $attachment['content'] ?? null;
		if ( ! is_string( $cid ) || ! is_string( $filename ) || ! is_string( $content ) || '' === $content ) {
			return false;
		}
		if ( strlen( $cid ) > self::MAX_CID_LENGTH || 1 !== preg_match( self::CID_PATTERN, $cid ) || self::TYPE !== ( $attachment['type'] ?? null ) ) {
			return false;
		}

		$name = substr( $cid, 0, (int) strpos( $cid, '.' ) ) . '.png';

		return $name === $filename && in_array( $name, self::names(), true );
	}

	/**
	 * The plugin's own URL of an email image, for a page a browser shows (the `document` template), or ''
	 * for a name that is not one of the images. An email never links an image: it carries it.
	 *
	 * @param string $file A file name such as `header-wide.png`.
	 */
	public static function local_url( string $file ): string {
		if ( ! in_array( $file, self::names(), true ) || ! defined( 'DURABL_PLUGIN_URL' ) ) {
			return '';
		}

		return DURABL_PLUGIN_URL . self::DIRECTORY . $file;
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

	/**
	 * The path of an image file in the plugin.
	 */
	private static function path( string $file ): string {
		return dirname( __DIR__, 2 ) . '/' . self::DIRECTORY . $file;
	}
}
