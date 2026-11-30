<?php

namespace Durabl\Plugin\Tools\UserAgent;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Tools\StableSort;

defined( 'ABSPATH' ) || exit;

/**
 * Normalises a User-Agent string into coarse buckets: browser, OS, device type.
 *
 * **These buckets must stay identical to the edge's.** A site's analytics read
 * either this parser (local mode) or the panel's ClickHouse columns, which
 * go-web-server fills from `pkg/utils.ParseUserAgent` — the same dimension
 * rendered from two producers, so a rule that differs shows up as a chart that
 * changes when a domain is proxied. Every method below is a port of its
 * counterpart there (`normalizeOS`, `normalizeBrowserLower`,
 * `normalizeDeviceTypeLower`, `isAppClientLower`) and reads the same ua-parser
 * families via {@see UserAgentFamilies}. Port changes bit-for-bit — including
 * the parts that look wrong, such as a UA carrying "bot" anywhere counting as a
 * bot (the "Cubot" phone brand included) — or fix both sides in one change.
 *
 * `crawler_code` is the one dimension that is ours: the edge keeps its own
 * crawler list, generated from the same admin catalogue as {@see CrawlerSignatures}
 * (a few older plugin codes differ), and matching them is a separate concern
 * from the three buckets. Note the edge's device rule does **not** consult it,
 * so a named crawler that carries no bot-ish token (`anthropic-ai`) reports
 * `device_type` from its UA alone while `crawler_code` still identifies it.
 *
 * What no signature matches is not necessarily nothing: an automated client the
 * catalogue does not name resolves to {@see self::UNKNOWN_CRAWLER_CODE}, so the
 * Crawl Control surfaces can count and block it as one row. What keeps a human out
 * of that row is the absence of a rendering-engine token, not the browser bucket —
 * see {@see self::unknown_crawler_code()}.
 */
class UserAgentParser {

	/**
	 * Reserved `crawler_code` for an automated client no signature names.
	 *
	 * Shared verbatim with the edge (`pkg/crawlers`) and the panel's `ai_crawlers`
	 * catalogue, so a site reads the same row whether its traffic is counted
	 * locally or upstream. It has no pattern by definition — it is what a failed
	 * pattern match resolves to, see {@see self::unknown_crawler_code()}.
	 */
	public const UNKNOWN_CRAWLER_CODE = 'unknown_bot';

	/**
	 * Rendering-engine tokens. A UA carrying one is a browser, whatever else it
	 * says, and never resolves to {@see self::UNKNOWN_CRAWLER_CODE}.
	 *
	 * This is the half that actually keeps a human out of the reserved code — see
	 * {@see self::unknown_crawler_code()} for why the browser bucket alone does not.
	 * A script client (`curl`, `python-requests`, `Java`, a Go HTTP client) never
	 * announces an engine; a named crawler that does is matched by its signature
	 * long before this.
	 *
	 * @var string[]
	 */
	private const RENDERING_ENGINE_TOKENS = array( 'applewebkit', 'gecko', 'trident', 'presto', 'khtml' );

	/**
	 * Catalogue row for {@see self::UNKNOWN_CRAWLER_CODE}, the one entry no
	 * signature produces.
	 *
	 * The three labels are untranslated on purpose: they are wire values the table
	 * filters compare and the panel sends verbatim for a bound site, so localising
	 * them here would split the row in two on a translated install. Presenting the
	 * row is the frontend's job, keyed off the code.
	 *
	 * @var array{code: string, name: string, company: string, category: string}
	 */
	public const UNKNOWN_CRAWLER = array(
		'code'     => self::UNKNOWN_CRAWLER_CODE,
		'name'     => 'Unknown Bots',
		'company'  => 'Unknown',
		'category' => 'Unknown',
	);

	/**
	 * Known AI/LLM crawler User-Agent fingerprints. Each entry has:
	 *   - code:     stable identifier persisted to the request log
	 *   - pattern:  case-insensitive substring matched against the UA
	 *   - name:     human-readable crawler name
	 *   - company:  operator
	 *   - category: catalogue category (AI Crawler, SEO, Monitoring & Analytics, ...)
	 *
	 * Multiple patterns can share the same code when the operator publishes
	 * more than one documented identifier (e.g. Claudebot, ICC-Crawler).
	 *
	 * @var array<int, array{code: string, pattern: string, name: string, company: string, category: string, group?: string, exempt?: bool}>
	 */
	public const AI_CRAWLER_SIGNATURES = CrawlerSignatures::ALL;

	/** Raw UA behind {@see self::$memo}, or null when nothing is memoised.
	 *
	 * @var string|null */
	private static $memo_ua;

	/** Result for {@see self::$memo_ua}.
	 *
	 * @var ParsedUserAgent|null */
	private static $memo;

	/**
	 * Parse a User-Agent string into normalised browser, OS, and device-type buckets.
	 *
	 * Single-entry memo: a request is parsed by both {@see \Durabl\Plugin\Waf\AiCrawler\AiCrawlerFirewall}
	 * and {@see \Durabl\Plugin\RequestLog\RequestRecorder}, always for the same
	 * UA, so one slot spares the second walk over the regex database. Deliberately
	 * not a growing map — a long-running CLI process would keep every UA it saw.
	 *
	 * @param string $ua Raw User-Agent header value.
	 */
	public static function parse( string $ua ): ParsedUserAgent {
		if ( $ua === self::$memo_ua && null !== self::$memo ) {
			return self::$memo;
		}

		$parsed = self::resolve( $ua );

		self::$memo_ua = $ua;
		self::$memo    = $parsed;

		return $parsed;
	}

	/**
	 * The crawler code {@see self::parse()} would report, without the walk over the
	 * regex database where the answer does not depend on it — for a caller that needs
	 * the code alone, such as the minimal Crawl Control collection on every request.
	 *
	 * The same order as {@see self::resolve()}: a named signature decides first, and an
	 * unnamed bot is reported only for a client without a rendering-engine token
	 * ({@see self::unknown_crawler_code()}), so a browser is answered here and only the
	 * remaining clients pay for the full parse that buckets their device.
	 *
	 * @param string $ua Raw User-Agent header value.
	 */
	public static function crawler_code( string $ua ): ?string {
		if ( $ua === self::$memo_ua && null !== self::$memo ) {
			return self::$memo->crawler_code;
		}

		$normalized = UserAgentFamilies::normalize_raw( $ua );
		if ( '' === $normalized ) {
			return self::UNKNOWN_CRAWLER_CODE;
		}

		$code = self::match_crawler( $normalized );
		if ( null !== $code ) {
			return $code;
		}

		$lower = strtolower( $normalized );
		foreach ( self::RENDERING_ENGINE_TOKENS as $token ) {
			if ( Str::contains( $lower, $token ) ) {
				return null;
			}
		}

		return self::parse( $ua )->crawler_code;
	}

	private static function resolve( string $raw_ua ): ParsedUserAgent {
		// The decoded UA is what every rule below reads, matching the edge: it
		// lowercases the normalised string once and feeds that to the parser, the
		// bucket rules and its crawler list alike.
		$ua = UserAgentFamilies::normalize_raw( $raw_ua );
		if ( '' === $ua ) {
			// No UA at all is never a browser. The three buckets are the edge's and
			// say 'unknown' here; the crawler code is ours and can say more.
			return new ParsedUserAgent( 'unknown', 'unknown', 'unknown', self::UNKNOWN_CRAWLER_CODE );
		}

		$families = UserAgentFamilies::of( $ua );

		$lower   = strtolower( $ua );
		$browser = strtolower( $families->browser );
		$device  = strtolower( $families->device );
		$os      = self::normalize_os( $families->os );

		$browser_bucket = self::normalize_browser( $browser, $lower, $os );
		$device_type    = self::normalize_device_type( $device, $os, $browser, $lower );

		return new ParsedUserAgent(
			$browser_bucket,
			$os,
			$device_type,
			self::match_crawler( $ua ) ?? self::unknown_crawler_code( $lower, $browser_bucket, $device_type )
		);
	}

	/**
	 * Port of the edge's `normalizeOS`. Reads the ua-parser OS *family*, not the
	 * raw UA: a distro the database names in its own right ("Ubuntu", "Fedora",
	 * "Chrome OS", "Tizen") therefore reports 'unknown', because the family holds
	 * no "linux" to match. Do not add those names here to make the bucket look
	 * right — it would silently disagree with the edge for every such visitor.
	 *
	 * @param string $family ua-parser OS family, any case.
	 */
	private static function normalize_os( string $family ): string {
		$o = strtolower( $family );

		if ( Str::contains( $o, 'android' ) ) {
			return 'android';
		}
		if ( Str::contains( $o, 'ios' ) || Str::contains( $o, 'iphone os' ) ) {
			return 'ios';
		}
		// Must precede the Windows test only in the edge's ordering sense — the
		// families are disjoint, so the order is kept for auditability, not logic.
		if ( Str::contains( $o, 'mac os' ) || Str::contains( $o, 'os x' ) ||
			Str::contains( $o, 'macos' ) || Str::contains( $o, 'macosx' ) ) {
			return 'macos';
		}
		if ( Str::contains( $o, 'windows' ) ) {
			return 'windows';
		}
		if ( Str::contains( $o, 'linux' ) ) {
			return 'linux';
		}

		return 'unknown';
	}

	/**
	 * Port of the edge's `normalizeBrowserLower`. The family switch runs **before**
	 * the in-app check on purpose: an in-app browser the database recognises as a
	 * concrete engine (a Telegram webview named "Chrome Webview") reports that
	 * engine, and only a client the database does not resolve falls through to
	 * 'in-app'. Everything after the switch is a raw-UA fallback for clients the
	 * database leaves unresolved (CFNetwork, NetworkingExtension …).
	 *
	 * Never returns 'bot': a script client has no browser, so it lands on
	 * 'unknown' and bot-ness stays in the device dimension.
	 *
	 * @param string $family Lower-cased ua-parser browser family.
	 * @param string $lower  Lower-cased, decoded UA.
	 * @param string $os     Already-normalised OS bucket.
	 */
	private static function normalize_browser( string $family, string $lower, string $os ): string {
		if ( Str::contains( $family, 'edge' ) ) {
			return 'edge';
		}
		if ( Str::contains( $family, 'chrome' ) ) {
			return 'chrome';
		}
		if ( Str::contains( $family, 'firefox' ) ) {
			return 'firefox';
		}
		if ( Str::contains( $family, 'opera' ) || Str::contains( $family, 'opr' ) ) {
			return 'opera';
		}
		if ( Str::contains( $family, 'safari' ) ) {
			return 'safari';
		}

		if ( self::is_app_client( $family, $lower ) ) {
			return 'in-app';
		}

		if ( 'ios' === $os ) {
			if ( Str::contains( $lower, 'crios' ) || Str::contains( $lower, 'chrome/' ) ) {
				return 'chrome';
			}
			if ( Str::contains( $lower, 'fxios' ) || Str::contains( $lower, 'firefox/' ) ) {
				return 'firefox';
			}
			if ( Str::contains( $lower, 'mobilesafari' ) || Str::contains( $lower, ' safari/' ) ) {
				return 'safari';
			}
			// Quark is a standalone browser, not an in-app one. Its iOS UA carries no
			// Safari token, and older databases reported it as a Safari WebView, so it
			// stays in the WebKit bucket now that uap-core names it.
			if ( 'quark' === $family ) {
				return 'safari';
			}
		}

		if ( Str::contains( $lower, 'edge/' ) || Str::contains( $lower, ' edg/' ) ) {
			return 'edge';
		}
		if ( Str::contains( $lower, 'opr/' ) || Str::contains( $lower, ' opera/' ) ) {
			return 'opera';
		}
		if ( Str::contains( $lower, 'firefox/' ) ) {
			return 'firefox';
		}
		if ( Str::contains( $lower, 'chrome/' ) &&
			! Str::contains( $lower, ' edg/' ) &&
			! Str::contains( $lower, 'opr/' ) ) {
			return 'chrome';
		}
		// Products that embed the Safari token but are a different browser.
		if ( Str::contains( $lower, 'safari/' ) &&
			Str::contains( $lower, 'applewebkit' ) &&
			! Str::contains( $lower, 'alohabrowser' ) &&
			! Str::contains( $lower, 'nokiabrowser' ) ) {
			return 'safari';
		}

		return 'unknown';
	}

	/**
	 * Port of the edge's `normalizeDeviceTypeLower`.
	 *
	 * The bot test is deliberately the edge's: any of the three families or the UA
	 * itself carrying "bot"/"crawler"/"spider", plus the HTTP-client families. It
	 * is coarse by design — "Cubot" phones and any product with those letters in
	 * its name land in 'bot' — and that is the price of one number meaning the same
	 * thing in both modes. Do not add brand exclusions on one side only.
	 *
	 * @param string $device_family Lower-cased ua-parser device family.
	 * @param string $os            Already-normalised OS bucket.
	 * @param string $browser       Lower-cased ua-parser browser family.
	 * @param string $lower         Lower-cased, decoded UA.
	 */
	private static function normalize_device_type( string $device_family, string $os, string $browser, string $lower ): string {
		if ( Str::contains( $browser, 'bot' ) ||
			Str::contains( $browser, 'crawler' ) ||
			Str::contains( $browser, 'spider' ) ||
			Str::contains( $browser, 'go-http-client' ) ||
			Str::contains( $browser, 'python' ) ||
			Str::contains( $browser, 'aiohttp' ) ||
			Str::contains( $browser, 'guzzle' ) ||
			Str::contains( $browser, 'axios' ) ||
			Str::contains( $browser, 'curl' ) ||
			Str::contains( $device_family, 'bot' ) ||
			Str::contains( $device_family, 'crawler' ) ||
			Str::contains( $device_family, 'spider' ) ||
			Str::contains( $lower, 'bot' ) ||
			Str::contains( $lower, 'crawler' ) ||
			Str::contains( $lower, 'spider' ) ) {
			return 'bot';
		}

		if ( Str::contains( $device_family, 'tv' ) ||
			Str::contains( $lower, 'smarttv' ) ||
			Str::contains( $lower, 'smart-tv' ) ||
			Str::contains( $lower, 'appletv' ) ||
			Str::contains( $lower, 'android tv' ) ||
			Str::contains( $lower, 'hbbtv' ) ||
			Str::contains( $lower, 'fire tv' ) ||
			Str::contains( $lower, 'fire-tv' ) ||
			Str::contains( $lower, 'roku' ) ) {
			return 'tv';
		}

		if ( 'ios' === $os || 'android' === $os ) {
			return 'mobile';
		}

		if ( 'windows' === $os || 'macos' === $os || 'linux' === $os ) {
			return 'desktop';
		}

		return 'unknown';
	}

	/**
	 * Port of the edge's `isAppClientLower`: social/messaging webviews (Telegram,
	 * Nicegram, Instagram, Facebook, WhatsApp, Baidu, Weibo, TikTok, WeChat,
	 * KakaoTalk, Microsoft Teams, Roblox), the Google mobile app, and the generic
	 * iOS clients that reach the network through CFNetwork. Coarse on purpose — one
	 * 'in-app' bucket, no per-app breakdown.
	 *
	 * @param string $family Lower-cased ua-parser browser family.
	 * @param string $lower  Lower-cased, decoded UA.
	 */
	private static function is_app_client( string $family, string $lower ): bool {
		if ( Str::contains( $family, 'telegram' ) || Str::contains( $lower, 'telegram/' ) ) {
			return true;
		}
		if ( Str::contains( $family, 'nicegram' ) || Str::contains( $lower, 'nicegram' ) ) {
			return true;
		}
		if ( Str::contains( $family, 'instagram' ) || Str::contains( $lower, 'instagram' ) ) {
			return true;
		}
		if ( Str::contains( $family, 'facebook' ) || Str::contains( $lower, 'fban/' ) || Str::contains( $lower, 'fbav/' ) ) {
			return true;
		}
		if ( Str::contains( $family, 'whatsapp' ) || Str::contains( $lower, 'whatsapp/' ) ) {
			return true;
		}
		// Baidu app. Matched by its own token rather than by family: uap-core reports
		// it and Baidu's standalone FlyFlow browser as one family, "Baidu Explorer",
		// and "baidu" alone would also match Baiduspider.
		if ( Str::contains( $lower, 'baiduboxapp/' ) ) {
			return true;
		}
		// Weibo and TikTok. Compared as whole families, which uap-core derives only
		// from the apps' own tokens; a substring would also match crawlers such as
		// TikTokSpider.
		if ( 'weibo' === $family || 'tiktok' === $family ) {
			return true;
		}
		// WeChat, KakaoTalk and Roblox by their own tokens, Microsoft Teams by family:
		// its "Teams/" token is too generic to match on its own. uap-core names their
		// iOS WebViews instead of reporting them as Safari WebViews, and their iOS UAs
		// carry no Safari token to fall back on.
		if ( Str::contains( $lower, 'micromessenger/' ) || Str::contains( $lower, 'kakaotalk/' ) ||
			Str::contains( $lower, 'robloxapp/' ) || 'microsoft teams' === $family ) {
			return true;
		}
		// CFNetwork is required so this cannot claim Googlebot.
		if ( Str::contains( $family, 'google' ) && Str::contains( $lower, 'cfnetwork/' ) ) {
			return true;
		}
		if ( Str::contains( $lower, 'search_app_int_ios/' ) ) {
			return true;
		}
		if ( Str::contains( $family, 'client' ) && Str::contains( $lower, 'cfnetwork/' ) ) {
			return true;
		}
		if ( Str::starts_with( $lower, 'app/' ) ) {
			return true;
		}
		if ( Str::contains( $family, 'passwords' ) || Str::contains( $lower, 'passwords/' ) ) {
			return true;
		}
		if ( Str::contains( $family, 'networkingextension' ) || Str::contains( $lower, 'networkingextension/' ) ) {
			return true;
		}
		if ( Str::contains( $family, 'authenticationservices' ) || Str::contains( $lower, 'authenticationservices' ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Memoised copy of {@see self::AI_CRAWLER_SIGNATURES} sorted by descending
	 * pattern length, so that longer patterns always match before any pattern
	 * they happen to contain as a substring (e.g. "Applebot-Extended" must be
	 * tested before "Applebot"). Encodes the longest-match-wins invariant in
	 * one place instead of relying on hand-ordered const entries.
	 *
	 * @var array<int, array{code: string, pattern: string, name: string, company: string, category: string, group?: string, exempt?: bool}>|null
	 */
	private static $sorted_signatures;

	/**
	 * {@see self::AI_CRAWLER_SIGNATURES} under its documented shape, which the sort
	 * below keeps; read straight from the constant, it is inferred from the value.
	 *
	 * @return array<int, array{code: string, pattern: string, name: string, company: string, category: string, group?: string, exempt?: bool}>
	 */
	private static function signature_list(): array {
		return self::AI_CRAWLER_SIGNATURES;
	}

	/**
	 * Lazily build and cache {@see self::$sorted_signatures}.
	 *
	 * @return array<int, array{code: string, pattern: string, name: string, company: string, category: string, group?: string, exempt?: bool}>
	 */
	private static function sorted_signatures(): array {
		if ( null === self::$sorted_signatures ) {
			$sorted = self::signature_list();
			StableSort::usort(
				$sorted,
				static function ( array $a, array $b ): int {
					return strlen( $b['pattern'] ) - strlen( $a['pattern'] );
				}
			);
			self::$sorted_signatures = $sorted;
		}

		return self::$sorted_signatures;
	}

	private static function match_crawler( string $ua ): ?string {
		foreach ( self::sorted_signatures() as $signature ) {
			if ( false !== stripos( $ua, $signature['pattern'] ) ) {
				return $signature['code'];
			}
		}

		return null;
	}

	/**
	 * {@see self::UNKNOWN_CRAWLER_CODE} for an automated client no signature named,
	 * null for a visitor.
	 *
	 * Three conditions, and the third is the one that matters. The bot bucket is
	 * the edge's coarse test — any UA carrying "bot" lands there, the "Cubot" phone
	 * brand included. The browser bucket reads `'unknown'` for anything outside the
	 * five families {@see self::normalize_browser()} names, which is **not** the
	 * same as "no browser": the Android stock browser and Yandex Browser both land
	 * there, so those two conditions alone put a Cubot owner browsing from either
	 * one into the reserved code, and behind a 403 once an operator blocks it.
	 *
	 * The engine token is what separates a browser from a program: every renderer
	 * announces itself ({@see self::RENDERING_ENGINE_TOKENS}) and no script client
	 * does. It costs the unnamed bot that dresses as a browser *and* says "bot",
	 * which is the cheaper error of the two.
	 *
	 * Ported bit-for-bit in go-web-server's `crawlers.DetectUnknownBot()`: a request
	 * must resolve to the same code locally and at the edge, or the row appears and
	 * disappears as a domain is proxied.
	 *
	 * @param string $lower       Lower-cased, decoded UA.
	 * @param string $browser     Already-normalised browser bucket.
	 * @param string $device_type Already-normalised device-type bucket.
	 */
	private static function unknown_crawler_code( string $lower, string $browser, string $device_type ): ?string {
		if ( 'bot' !== $device_type || 'unknown' !== $browser ) {
			return null;
		}

		foreach ( self::RENDERING_ENGINE_TOKENS as $token ) {
			if ( Str::contains( $lower, $token ) ) {
				return null;
			}
		}

		return self::UNKNOWN_CRAWLER_CODE;
	}

	/**
	 * Master list of known crawlers — one row per unique `code`. Multiple
	 * pattern entries that share a code (e.g. claudebot, archive_org_bot)
	 * are collapsed to a single descriptor.
	 *
	 * {@see self::UNKNOWN_CRAWLER} rides along last. Grouped crawlers are listed
	 * individually here; Crawl Control reads {@see self::listed_crawlers()} instead.
	 *
	 * @return array<int, array{code: string, name: string, company: string, category: string}>
	 */
	public static function known_crawlers(): array {
		$by_code = array();

		foreach ( self::AI_CRAWLER_SIGNATURES as $signature ) {
			$code = $signature['code'];
			if ( isset( $by_code[ $code ] ) ) {
				continue;
			}
			$by_code[ $code ] = array(
				'code'     => $code,
				'name'     => $signature['name'],
				'company'  => $signature['company'],
				'category' => $signature['category'],
			);
		}

		$by_code[ self::UNKNOWN_CRAWLER_CODE ] = self::UNKNOWN_CRAWLER;

		return array_values( $by_code );
	}

	/**
	 * Memoised {@see self::listed_crawlers()}.
	 *
	 * @var array<int, array{code: string, name: string, company: string, category: string}>|null
	 */
	private static $listed;

	/**
	 * The catalogue as Crawl Control lists, filters and blocks it: ungrouped crawlers,
	 * then one row per group ({@see CrawlerSignatures::OTHER_CRAWLERS}), then Unknown Bots.
	 * Exempt crawlers are left out.
	 *
	 * @return array<int, array{code: string, name: string, company: string, category: string}>
	 */
	public static function listed_crawlers(): array {
		if ( null === self::$listed ) {
			$rows = array_values(
				array_filter(
					self::known_crawlers(),
					static function ( array $row ): bool {
						return CrawlerSignatures::listed_code_of( $row['code'] ) === $row['code'];
					}
				)
			);

			$rows[]       = CrawlerSignatures::OTHER_CRAWLERS;
			$rows[]       = self::UNKNOWN_CRAWLER;
			self::$listed = $rows;
		}

		return self::$listed;
	}

	/**
	 * Listed row code a stored crawler code is reported and blocked under: itself, its
	 * group, or the code that replaced a legacy one. Null for an exempt or unknown code.
	 */
	public static function listed_code( string $code ): ?string {
		if ( self::UNKNOWN_CRAWLER_CODE === $code || CrawlerSignatures::OTHER_CRAWLERS_CODE === $code ) {
			return $code;
		}

		return CrawlerSignatures::listed_code_of( CrawlerSignatures::LEGACY_CODES[ $code ] ?? $code );
	}

	/**
	 * Stored crawler codes behind the given listed codes: a group expands to its members,
	 * and a code to any legacy code older rows still carry.
	 *
	 * @param string[] $listed_codes
	 * @return string[]
	 */
	public static function stored_codes( array $listed_codes ): array {
		$codes = array();
		foreach ( $listed_codes as $code ) {
			$members = CrawlerSignatures::members_of( $code );
			// array_merge(): array_push() with nothing to push fails before PHP 7.3.
			$codes = array_merge(
				$codes,
				empty( $members ) ? array( $code ) : $members,
				array_keys( CrawlerSignatures::LEGACY_CODES, $code, true )
			);
		}

		return array_values( array_unique( $codes ) );
	}
}
