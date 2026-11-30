<?php

namespace Durabl\Plugin\LoginSecurity\WebAuthn;

defined( 'ABSPATH' ) || exit;

/**
 * `clientDataJSON` — the browser's own account of what it just signed, and the only part
 * of a ceremony the authenticator never sees.
 *
 * Three of its fields are the ceremony's entire binding to this request: `type` says
 * which ceremony ran, `challenge` says it was ours, and `origin` says which page asked.
 * The authenticator signs a hash of this blob, so the browser cannot rewrite it after the
 * fact — but nothing stops a *caller* from posting one, which is why every field is
 * validated rather than read.
 *
 * `crossOrigin` and `topOrigin` are exposed, not judged: whether a framed ceremony is
 * acceptable is the relying party's policy.
 */
final class ClientData {

	public const TYPE_CREATE = 'webauthn.create';

	public const TYPE_GET = 'webauthn.get';

	/** Generous for a document whose three meaningful fields are short. */
	private const MAX_INPUT_BYTES = 8192;

	/** `type`, `challenge`, `origin`, `crossOrigin`, `topOrigin` are all scalars. */
	private const MAX_JSON_DEPTH = 4;

	/** @var string */
	private $challenge;

	/** @var string */
	private $origin;

	/** @var bool */
	private $cross_origin;

	/** @var string|null */
	private $top_origin;

	private function __construct( string $challenge, string $origin, bool $cross_origin, ?string $top_origin ) {
		$this->challenge    = $challenge;
		$this->origin       = $origin;
		$this->cross_origin = $cross_origin;
		$this->top_origin   = $top_origin;
	}

	/**
	 * Read one `clientDataJSON` document and require it to describe the expected ceremony.
	 *
	 * @param string $expected_type One of the TYPE_* constants.
	 * @throws WebAuthnException When the document is malformed or describes another ceremony.
	 */
	public static function parse( string $json, string $expected_type ): self {
		if ( '' === $json || strlen( $json ) > self::MAX_INPUT_BYTES ) {
			throw new WebAuthnException( 'client data: empty or oversized document' );
		}

		$decoded = json_decode( $json, true, self::MAX_JSON_DEPTH );

		if ( ! is_array( $decoded ) ) {
			throw new WebAuthnException( 'client data: not a JSON object' );
		}

		foreach ( array( 'type', 'challenge', 'origin' ) as $field ) {
			if ( ! isset( $decoded[ $field ] ) || ! is_string( $decoded[ $field ] ) || '' === $decoded[ $field ] ) {
				throw new WebAuthnException( esc_html( "client data: missing or non-string {$field}" ) );
			}
		}

		if ( ! hash_equals( $expected_type, $decoded['type'] ) ) {
			throw new WebAuthnException( 'client data: describes a different ceremony' );
		}

		$top_origin = null;

		if ( isset( $decoded['topOrigin'] ) ) {
			if ( ! is_string( $decoded['topOrigin'] ) || '' === $decoded['topOrigin'] ) {
				throw new WebAuthnException( 'client data: non-string topOrigin' );
			}

			$top_origin = $decoded['topOrigin'];
		}

		return new self(
			$decoded['challenge'],
			$decoded['origin'],
			! empty( $decoded['crossOrigin'] ),
			$top_origin
		);
	}

	/**
	 * Whether this ceremony answered the challenge we issued.
	 *
	 * Compared as the base64url text both sides already hold, in constant time. Decoding
	 * first would let two spellings of one challenge compare equal, which is the property
	 * a replay needs.
	 */
	public function matches_challenge( string $expected_base64url ): bool {
		return hash_equals( $expected_base64url, $this->challenge );
	}

	public function origin(): string {
		return $this->origin;
	}

	public function cross_origin(): bool {
		return $this->cross_origin;
	}

	/** The top-level document's origin when the ceremony ran in a frame, else null. */
	public function top_origin(): ?string {
		return $this->top_origin;
	}
}
