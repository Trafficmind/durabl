<?php

namespace Durabl\Plugin\Tools;

use Durabl\Plugin\Client\RobotsSnapshotFetcher;
use Durabl\Plugin\Http\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Dedicated signature of the plugin's own robots.txt snapshot request. It grants no
 * authentication and no bypass of any rule layer; the consumers outside the robots
 * observer are the AI crawler layer and Visitor Lockout, both for `/robots.txt` only,
 * so neither blocking unknown bots nor closing the site to visitors can stop the
 * snapshot every local violation is evaluated against.
 */
class RobotsSnapshotRequest {
	public const HEADER = 'X-Durabl-Robots-Snapshot';

	/** Sign only a validated configured-site URL; never reuse scanner loopback credentials. */
	public static function sign( string $url ): string {
		$origin = RobotsSnapshotFetcher::configured_origin();
		if ( ! function_exists( 'wp_salt' ) || '' === $origin || ! RobotsSnapshotFetcher::allowed_url( $url, $origin ) ) {
			return '';
		}
		$stamp = (string) time();
		$nonce = bin2hex( random_bytes( 12 ) );
		return $stamp . '.' . $nonce . '.' . hash_hmac( 'sha256', self::canonical_url( $url ) . '|' . $stamp . '|' . $nonce, wp_salt( 'nonce' ) );
	}

	/** The robots observer, the AI crawler layer and Visitor Lockout call this. */
	public static function matches( Request $request ): bool {
		if ( 'GET' !== $request->get_method() || '' !== $request->get_uri_query_string() || ! function_exists( 'wp_salt' ) ) {
			return false;
		}
		$token = $request->get_header( self::HEADER );
		if ( 1 !== preg_match( '/^(\d{10})\.([a-f0-9]{24})\.([a-f0-9]{64})$/D', $token, $parts ) || abs( time() - (int) $parts[1] ) > 60 ) {
			return false;
		}
		$origin = RobotsSnapshotFetcher::configured_origin();
		if ( '' === $origin ) {
			return false;
		}
		// The scheme comes from the configured origin, not from `is_ssl()`: behind a TLS
		// terminator that does not report HTTPS the request arrives as plain HTTP while the
		// snapshot was signed for https. A port the front end left in Host is dropped too.
		$host = preg_replace( '/:\d+$/', '', strtolower( $request->get_host() ) );
		$url  = (string) wp_parse_url( $origin, PHP_URL_SCHEME ) . '://' . $host . $request->get_uri_path();
		if ( ! RobotsSnapshotFetcher::allowed_url( $url, $origin ) ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', self::canonical_url( $url ) . '|' . $parts[1] . '|' . $parts[2], wp_salt( 'nonce' ) ), $parts[3] );
	}

	/** Host and path only: the scheme and port are the front end's, not a boundary of the proof. */
	private static function canonical_url( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( false === $parts ) {
			$parts = array();
		}
		return strtolower( $parts['host'] ?? '' ) . ( $parts['path'] ?? '/' );
	}
}
