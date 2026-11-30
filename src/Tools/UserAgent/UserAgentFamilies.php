<?php

namespace Durabl\Plugin\Tools\UserAgent;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Vendor\UAParser\Parser;

defined( 'ABSPATH' ) || exit;

/**
 * The ua-parser (uap-core) family layer — browser, OS and device family for a
 * User-Agent, straight from the shared regex database.
 *
 * It exists so the plugin and the edge answer the UA question from the *same*
 * source: go-web-server resolves these three families through uap-go
 * (`pkg/utils.ParseUserAgent`) and only then buckets them, so local and remote
 * analytics can agree on `browser`/`os`/`device_type` only if the family layer
 * agrees first. Bucketing lives in {@see UserAgentParser} — nothing here
 * interprets a family.
 *
 * Both sides read the uap-core database pinned in `contract/uap-core/`, never the
 * copy their parser bundles: uap-php and uap-go each ship their own snapshot and
 * refresh it on their own schedule. {@see self::DATABASE} is that database
 * converted for uap-php (`make uap-core-php`).
 *
 * Never throws: an unreadable regex file degrades to {@see self::FAMILY_OTHER},
 * which is the same value the parser itself reports for a UA it cannot match, so
 * the bucketing falls back to its raw-UA heuristics instead of breaking a request.
 */
class UserAgentFamilies {

	/** The parser's own "no match" family. Also the degraded-path value. */
	public const FAMILY_OTHER = 'Other';

	/** The uap-core database, relative to the plugin directory. */
	public const DATABASE = 'resources/uap-core/regexes.php';

	/**
	 * How much of a User-Agent is classified, in bytes: the edge's
	 * `maxParsedUserAgentLen`. The header is client-controlled and parsed on every
	 * request, and each rule of the database scans the whole input. Real
	 * User-Agents, including the long in-app ones that append their app token
	 * last, stay well under this length.
	 */
	public const MAX_PARSED_LENGTH = 1024;

	/** @var string */
	public $browser;
	/** @var string */
	public $os;
	/** @var string */
	public $device;

	/**
	 * Memoised parser. Building it includes the ~245 KB compiled regex table;
	 * uap-php caches that include internally, so the cost is once per request.
	 *
	 * @var Parser|null
	 */
	private static $parser;

	/** Set once the parser could not be built, so we stop retrying per call.
	 *
	 * @var bool */
	private static $unavailable = false;

	public function __construct(
		string $browser,
		string $os,
		string $device
	) {
		$this->browser = $browser;
		$this->os      = $os;
		$this->device  = $device;
	}

	/**
	 * Families for a UA that has already been through {@see self::normalize_raw()}.
	 */
	public static function of( string $ua ): self {
		$parser = self::parser();
		if ( null === $parser ) {
			return new self( self::FAMILY_OTHER, self::FAMILY_OTHER, self::FAMILY_OTHER );
		}

		try {
			$client = $parser->parse( $ua );

			return new self(
				(string) $client->ua->family,
				(string) $client->os->family,
				(string) $client->device->family
			);
		} catch ( \Throwable $e ) {
			return new self( self::FAMILY_OTHER, self::FAMILY_OTHER, self::FAMILY_OTHER );
		}
	}

	/**
	 * Bound a User-Agent and decode it if URL-encoded, the shape they take in proxy
	 * logs.
	 *
	 * Mirrors the edge's `normalizeRawUA( truncateUserAgent( ua ) )`. The input is
	 * first cut to {@see self::MAX_PARSED_LENGTH} bytes without splitting a UTF-8
	 * sequence, so padding cannot change the result or multiply the parse cost.
	 * Decoding is then attempted only when the string clearly looks encoded, so a
	 * real UA that merely contains '+' is left alone. A malformed escape aborts the
	 * whole decode rather than decoding the valid parts around it — Go's
	 * `url.QueryUnescape` errors out there and the edge then keeps the original
	 * string.
	 */
	public static function normalize_raw( string $ua ): string {
		$ua = trim( self::truncate( $ua ) );

		if ( ! Str::contains( $ua, '%2' ) && ! Str::contains( $ua, '%3' ) ) {
			return $ua;
		}

		if ( 1 === preg_match( '/%(?![0-9A-Fa-f]{2})/', $ua ) ) {
			return $ua;
		}

		return urldecode( $ua );
	}

	/**
	 * The edge's `truncateUserAgent`: at most {@see self::MAX_PARSED_LENGTH} bytes,
	 * cut back to the start of a UTF-8 sequence. A continuation byte is
	 * `10xxxxxx`, which is what Go's `utf8.RuneStart` rejects.
	 */
	private static function truncate( string $ua ): string {
		if ( strlen( $ua ) <= self::MAX_PARSED_LENGTH ) {
			return $ua;
		}

		$end = self::MAX_PARSED_LENGTH;
		while ( $end > 0 && 0x80 === ( ord( $ua[ $end ] ) & 0xC0 ) ) {
			--$end;
		}

		return (string) substr( $ua, 0, $end );
	}

	private static function parser(): ?Parser {
		if ( null !== self::$parser || self::$unavailable ) {
			return self::$parser;
		}

		try {
			self::$parser = Parser::create( DURABL_PLUGIN_DIR . self::DATABASE );
		} catch ( \Throwable $e ) {
			self::$unavailable = true;
		}

		return self::$parser;
	}
}
