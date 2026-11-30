<?php

namespace Durabl\Plugin\RequestLog;

defined( 'ABSPATH' ) || exit;

/**
 * The `request_logs.request_type` vocabulary — the subset of the platform's
 * `request_type` enum a PHP request can actually be.
 *
 * The static buckets (`css|js|font|img|media`) used to be deliberately unmapped,
 * on the grounds that the web server answers static requests so they never reach
 * WordPress. {@see StaticAssetProxy} removes that assumption: with the feature on,
 * asset URLs are routed through a virtual prefix and served from PHP, so these
 * really are values the recorder writes. They stay unreachable — and the column
 * stays `doc`/`fetch`/'' — while the proxy is off.
 *
 * The panel's `ws` bucket remains unmapped: PHP does not serve WebSocket traffic.
 *
 * Shared like {@see RequestLogType}: the recorder writes it, the metric conditions
 * ({@see \Durabl\Plugin\Repository\Query\RequestLogMetrics}) and the Crawl
 * Control representative value read it. Every value must fit `varchar(8)` — the
 * repository truncates to 8 chars on insert.
 */
final class RequestType {

	/** A page: what "page views" and "visits" count. */
	public const DOC = 'doc';

	/** A fetch/XHR call — the AJAX traffic that must stay out of page views. */
	public const FETCH = 'fetch';

	/** A stylesheet. Reachable only through {@see StaticAssetProxy}. */
	public const CSS = 'css';

	/** A script — classic, module or worker source. */
	public const JS = 'js';

	/** A webfont. */
	public const FONT = 'font';

	/** An image, including SVG and favicons. */
	public const IMG = 'img';

	/** Audio, video, or a track/subtitle file. */
	public const MEDIA = 'media';

	/** Unclassified: no usable `Sec-Fetch-Dest` and no fallback match. */
	public const UNKNOWN = '';

	/**
	 * `Sec-Fetch-Dest` value => request type. Destinations belonging to no bucket
	 * the panel offers (`object`, `manifest`, …) stay {@see self::UNKNOWN} instead
	 * of being guessed into a report.
	 *
	 * `worker`/`sharedworker` map to JS because that is what the response is — the
	 * panel has no separate worker bucket, and the alternative is dropping real
	 * script traffic on the floor.
	 *
	 * @var array<string,string>
	 */
	private const BY_FETCH_DEST = array(
		'document'     => self::DOC,
		'iframe'       => self::DOC,
		'frame'        => self::DOC,
		'empty'        => self::FETCH,
		'style'        => self::CSS,
		'script'       => self::JS,
		'worker'       => self::JS,
		'sharedworker' => self::JS,
		'font'         => self::FONT,
		'image'        => self::IMG,
		'audio'        => self::MEDIA,
		'video'        => self::MEDIA,
		'track'        => self::MEDIA,
	);

	/**
	 * Response Content-Type prefix => request type, for clients that send no
	 * `Sec-Fetch-Dest` (bots, CLI tools, pre-2020 browsers). Matched as a
	 * case-insensitive prefix against the full header value, parameters included,
	 * so `text/css; charset=utf-8` resolves.
	 *
	 * Order matters: the first matching prefix wins, so narrower types must precede
	 * broader ones (`text/javascript` before `text/`... — none such today, but keep
	 * the invariant if the list grows).
	 *
	 * `text/html` is not listed here: it is the one case that also requires a 200,
	 * so {@see self::resolve()} handles it separately rather than weakening the
	 * page-view definition.
	 *
	 * @var array<string,string>
	 */
	private const BY_SENT_MIME_TYPE = array(
		'text/css'                      => self::CSS,
		'text/javascript'               => self::JS,
		'application/javascript'        => self::JS,
		'application/ecmascript'        => self::JS,
		'font/'                         => self::FONT,
		'application/font'              => self::FONT,
		'application/vnd.ms-fontobject' => self::FONT,
		'image/'                        => self::IMG,
		'audio/'                        => self::MEDIA,
		'video/'                        => self::MEDIA,
	);

	/**
	 * Classify a request from its `Sec-Fetch-Dest` header, falling back to the
	 * response when the header is absent.
	 *
	 * The header is the authority — it is what the panel derives the column from.
	 * Bots, CLI clients and pre-2020 browsers never send it; for them the response
	 * Content-Type is the fallback.
	 *
	 * `doc` is the one bucket the fallback still gates on a 200: `page_views` is
	 * defined as an HTML document served OK
	 * ({@see \Durabl\Plugin\Repository\Query\RequestLogMetrics::PAGE_VIEWS}),
	 * so classifying an HTML error page as `doc` would inflate it. The static
	 * buckets carry no such metric, and a 404 image is still an image request —
	 * gating them on the status would just erase the traffic.
	 *
	 * @param string $sec_fetch_dest Raw request header value ('' when absent).
	 * @param string $sent_mime_type Response Content-Type, parameters included.
	 * @param int    $status         Response status code.
	 */
	public static function resolve( string $sec_fetch_dest, string $sent_mime_type, int $status ): string {
		$destination = strtolower( trim( $sec_fetch_dest ) );

		if ( '' !== $destination ) {
			return self::BY_FETCH_DEST[ $destination ] ?? self::UNKNOWN;
		}

		if ( 200 === $status && 0 === stripos( $sent_mime_type, 'text/html' ) ) {
			return self::DOC;
		}

		foreach ( self::BY_SENT_MIME_TYPE as $prefix => $type ) {
			if ( 0 === stripos( $sent_mime_type, $prefix ) ) {
				return $type;
			}
		}

		return self::UNKNOWN;
	}
}
