<?php
namespace Durabl\Plugin\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Brings the request headers a web server and PHP's SAPI hand over to what the client sent.
 *
 * The CRS rules are written for the edge, which sees the request itself. PHP sees it after the
 * web server, and a server can add to it what no client sent. Two such additions are undone
 * here, whichever server makes them (none is looked for by name):
 *
 * - An empty `Content-Type` or `Content-Length`. nginx's `fastcgi_params`, and any SAPI that
 *   builds the CGI variables unconditionally, pass `CONTENT_TYPE` and `CONTENT_LENGTH` for a
 *   request without a body, empty. For a rule an empty header is one that is present and not
 *   valid (920160, 920470) and not one that is missing (920340, 920640), so a plain GET was
 *   refused. An empty value is no header. A client that really sends one is not lost: the
 *   server refuses an empty or non-numeric `Content-Length` with 400 before PHP runs, and a
 *   body with an empty type is still caught as a body with no type (920340, 920640).
 * - A `Content-Length` beside `Transfer-Encoding`. A server that decodes a chunked body adds the
 *   length of the decoded one and keeps the header (920181 on every chunked request). The edge's
 *   Go server drops `Content-Length` from a chunked request; handing `Transfer-Encoding` on to the
 *   WAF is the edge's own rework of its body handling, which is the view the plugin takes here
 *   (`Transfer-Encoding` alone). Until that rework is on the edge's main branch, 920180 on a chunked
 *   POST is a live divergence between the two, not an adaptation: the edge may still score it where
 *   the plugin does not.
 *
 * Nothing else is changed: a value a client sent, empty or not numeric included, reaches the rules.
 */
final class SapiHeaders {

	/** The headers whose empty value is a CGI variable's default, not the client's header. */
	private const EMPTY_IS_ABSENT = array( 'content-type', 'content-length' );

	/**
	 * The headers as the client sent them, as far as PHP can tell.
	 *
	 * @param array<string, string> $headers Header name => value, as `getallheaders()` or the `$_SERVER` rebuild gives them.
	 * @return array<string, string>
	 */
	public static function normalize( array $headers ): array {
		$chunked = false;

		foreach ( $headers as $name => $value ) {
			if ( 0 === strcasecmp( (string) $name, 'Transfer-Encoding' ) && '' !== trim( (string) $value ) ) {
				$chunked = true;
				break;
			}
		}

		$normalized = array();

		foreach ( $headers as $name => $value ) {
			$lower = strtolower( (string) $name );

			if ( in_array( $lower, self::EMPTY_IS_ABSENT, true ) && is_string( $value ) && '' === trim( $value ) ) {
				continue;
			}
			if ( $chunked && 'content-length' === $lower ) {
				continue;
			}

			$normalized[ $name ] = $value;
		}

		return $normalized;
	}
}
