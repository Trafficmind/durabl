<?php

namespace Durabl\Plugin\LoginSecurity\WebAuthn;

defined( 'ABSPATH' ) || exit;

/**
 * A web origin as the browser serialises it, and its relationship to a relying-party ID.
 *
 * **Parsed by a closed pattern rather than by `wp_parse_url()`.** A serialised origin is
 * scheme, host and an optional port — nothing else. A URL parser accepts credentials, a
 * path, a query and a fragment, and every one of those would have to be rejected
 * afterwards; stating the whole shape once means there is no "afterwards" to forget.
 *
 * The relying-party rule is the specification's: a ceremony may run on the RP ID itself
 * or on any host below it. An IP literal and `localhost` have no hosts below them, so
 * they match only themselves.
 */
final class WebOrigin {

	/** Scheme, "://", a bracketed IPv6 literal or a reg-name, an optional port — and nothing after it. */
	private const PATTERN = '/\A([a-z][a-z0-9+.\-]*):\/\/(\[[0-9a-f:.]{2,45}\]|[a-z0-9.\-_]{1,253})(?::([0-9]{1,5}))?\z/i';

	/** @var string */
	private $scheme;

	/** @var string */
	private $host;

	/** @var int */
	private $port;

	private function __construct( string $scheme, string $host, int $port ) {
		$this->scheme = $scheme;
		$this->host   = $host;
		$this->port   = $port;
	}

	/**
	 * Read a serialised origin.
	 *
	 * @throws WebAuthnException When the value is not a serialised origin.
	 */
	public static function parse( string $origin ): self {
		if ( '' === $origin || strlen( $origin ) > 2048 ) {
			throw new WebAuthnException( 'origin: empty or oversized value' );
		}

		if ( 1 !== preg_match( self::PATTERN, $origin, $matches ) ) {
			throw new WebAuthnException( 'origin: not a serialised web origin' );
		}

		$scheme = strtolower( $matches[1] );
		$host   = self::normalize_host( $matches[2] );

		if ( '' === $host ) {
			throw new WebAuthnException( 'origin: empty host' );
		}

		if ( isset( $matches[3] ) ) {
			$port = (int) $matches[3];

			if ( $port < 1 || $port > 65535 ) {
				throw new WebAuthnException( 'origin: port outside its range' );
			}
		} else {
			$port = 'http' === $scheme ? 80 : 443;
		}

		return new self( $scheme, $host, $port );
	}

	public function scheme(): string {
		return $this->scheme;
	}

	public function host(): string {
		return $this->host;
	}

	/** The effective port, defaulted from the scheme when the origin omitted it. */
	public function port(): int {
		return $this->port;
	}

	/**
	 * Whether the browser would treat this origin as a secure context.
	 *
	 * WebAuthn is unavailable outside one, so a plain-HTTP origin that is not trustworthy
	 * describes a ceremony that cannot have happened — saying so is how a developer gets
	 * an answer instead of a silent refusal from the browser.
	 *
	 * The set is the Secure Contexts specification's, not a shorter guess: `localhost`,
	 * **anything under `.localhost`**, and the loopback addresses. The `.localhost` half
	 * is what the subdomain-multisite stand runs on (`blog1.localhost`), so narrowing this
	 * to the bare name would make passkeys untestable there while browsers allowed them.
	 */
	public function is_secure_context(): bool {
		if ( 'https' === $this->scheme || 'wss' === $this->scheme ) {
			return true;
		}

		if ( 'http' !== $this->scheme && 'ws' !== $this->scheme ) {
			return false;
		}

		return self::is_loopback_name( $this->host ) || self::is_loopback_address( $this->host );
	}

	/** `localhost`, or a name below it. */
	private static function is_loopback_name( string $host ): bool {
		return 'localhost' === $host || '.localhost' === substr( $host, -10 );
	}

	/** 127.0.0.0/8 or ::1, the addresses browsers treat as potentially trustworthy. */
	private static function is_loopback_address( string $host ): bool {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return 0 === strpos( $host, '127.' );
		}

		return '::1' === $host;
	}

	/**
	 * Whether a ceremony on this origin may claim the given relying-party ID.
	 *
	 * Equal hosts, or a host strictly below the RP ID. `example.com` covers
	 * `blog.example.com`; it does not cover `notexample.com`, which is what the leading
	 * dot in the comparison is for.
	 */
	public function covers_rp_id( string $rp_id ): bool {
		$rp_id = self::normalize_host( $rp_id );

		if ( '' === $rp_id || '' === $this->host ) {
			return false;
		}

		if ( hash_equals( $rp_id, $this->host ) ) {
			return true;
		}

		if ( self::is_literal( $this->host ) || self::is_literal( $rp_id ) ) {
			return false;
		}

		$suffix = '.' . $rp_id;

		return strlen( $this->host ) > strlen( $suffix )
			&& (string) substr( $this->host, -strlen( $suffix ) ) === $suffix;
	}

	/**
	 * Lower-cased, with the root label's trailing dot and an IPv6 literal's brackets
	 * removed, so `Example.COM.` and `example.com` are one host.
	 */
	public static function normalize_host( string $host ): string {
		$host = strtolower( rtrim( trim( $host ), '.' ) );
		$bare = trim( $host, '[]' );

		return false !== filter_var( $bare, FILTER_VALIDATE_IP ) ? $bare : $host;
	}

	/** An address or `localhost`: a name with nothing below it. */
	private static function is_literal( string $host ): bool {
		return 'localhost' === $host || false !== filter_var( $host, FILTER_VALIDATE_IP );
	}
}
