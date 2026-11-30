<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * One WebAuthn credential registered by one account.
 *
 * Three properties hold **raw bytes**, not text: `credential_id` (what the browser
 * echoes back as `rawId`), `public_key` (the COSE key the assertion is verified with)
 * and `user_handle` (what a discoverable credential identifies the account by). They
 * travel between the repository and the database hex-encoded — see
 * {@see \Durabl\Plugin\Repository\PasskeyRepository::SELECT_COLS} — because a
 * binary value through a `%s` placeholder is at the mercy of the connection charset;
 * {@see self::from_row()} is the one place that decoding happens.
 *
 * The physical `credential_id_hash` column is deliberately **not** a property: it is the
 * index key the repository derives from `credential_id`, not a fact about the credential.
 *
 * `rp_id` is the relying-party ID the registration ran under, `''` for a row written
 * before Migration0018 recorded it. A record, not a gate: "passkeys only" counts every
 * credential whatever its relying party ({@see \Durabl\Plugin\LoginSecurity\PasswordAuthGate}).
 */
class Passkey extends Model {

	/** @var int */
	public $id;
	/** @var int */
	public $user_id;
	/** @var string */
	public $credential_id;
	/** @var string */
	public $public_key;
	/** @var string */
	public $user_handle;
	/** @var int */
	public $sign_count;
	/**
	 * Authenticator transport hints ('usb', 'internal', …).
	 *
	 * @var string[]
	 */
	public $transports;
	/** @var string */
	public $label;
	/** @var string */
	public $created_at;
	/** @var string */
	public $updated_at;
	/** @var string|null */
	public $last_used_at;
	/** @var string */
	public $rp_id = '';

	/**
	 * Hydrated credential, as the repository hands it over.
	 *
	 * @param string   $credential_id Raw credential ID bytes.
	 * @param string   $public_key    Raw COSE public key bytes.
	 * @param string   $user_handle   Raw user-handle bytes.
	 * @param string[] $transports     Authenticator transport hints ('usb', 'internal', …).
	 * @param string   $rp_id         Relying-party ID of the registration, '' when unrecorded.
	 */
	public function __construct(
		int $id,
		int $user_id,
		string $credential_id,
		string $public_key,
		string $user_handle,
		int $sign_count,
		array $transports,
		string $label,
		string $created_at,
		string $updated_at,
		?string $last_used_at,
		string $rp_id = ''
	) {
		$this->id            = $id;
		$this->user_id       = $user_id;
		$this->credential_id = $credential_id;
		$this->public_key    = $public_key;
		$this->user_handle   = $user_handle;
		$this->sign_count    = $sign_count;
		$this->transports    = $transports;
		$this->label         = $label;
		$this->created_at    = $created_at;
		$this->updated_at    = $updated_at;
		$this->last_used_at  = $last_used_at;
		$this->rp_id         = $rp_id;
	}

	public static function table_suffix(): string {
		return 'passkeys';
	}

	/**
	 * Hydrate a row as {@see \Durabl\Plugin\Repository\PasskeyRepository} selects it:
	 * the three binary columns arrive hex-encoded, `transports` as the comma-separated
	 * list that repository writes.
	 *
	 * A hex value the server could not have produced decodes to an empty string rather
	 * than raising — the caller that needs the bytes (signature verification) refuses an
	 * empty key anyway, and a hydration that throws would take a whole list with it.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) ( $row['id'] ?? 0 ),
			(int) ( $row['user_id'] ?? 0 ),
			self::from_hex( $row['credential_id'] ?? '' ),
			self::from_hex( $row['public_key'] ?? '' ),
			self::from_hex( $row['user_handle'] ?? '' ),
			(int) ( $row['sign_count'] ?? 0 ),
			self::split_transports( (string) ( $row['transports'] ?? '' ) ),
			(string) ( $row['label'] ?? '' ),
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			isset( $row['last_used_at'] ) ? (string) $row['last_used_at'] : null,
			(string) ( $row['rp_id'] ?? '' )
		);
	}

	/**
	 * Columns a partial UPDATE may name.
	 *
	 * The credential material is absent on purpose: those columns are written through
	 * `UNHEX()` and a format-map update would send raw bytes through a `%s` placeholder.
	 * They are also immutable — a passkey whose key changed is a different passkey.
	 *
	 * @return array<string, '%s'|'%d'|'%f'>
	 */
	public static function column_formats(): array {
		return array(
			'sign_count'   => '%d',
			'transports'   => '%s',
			'label'        => '%s',
			'updated_at'   => '%s',
			'last_used_at' => '%s',
		);
	}

	/**
	 * What the REST surface may show. No credential material: `credential_id` identifies
	 * the credential to an attacker who has one (it is what `excludeCredentials` and an
	 * `allowCredentials` list are built from), and the public key is the value the whole
	 * verification rests on. The row's own `id` is what a delete addresses.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'           => $this->id,
			'label'        => $this->label,
			'transports'   => $this->transports,
			'created_at'   => $this->created_at,
			'updated_at'   => $this->updated_at,
			'last_used_at' => $this->last_used_at,
		);
	}

	/**
	 * Decode one hex-encoded binary column.
	 *
	 * @param mixed $value
	 */
	private static function from_hex( $value ): string {
		$hex = is_string( $value ) ? $value : '';

		if ( '' === $hex || 0 !== strlen( $hex ) % 2 || ! ctype_xdigit( $hex ) ) {
			return '';
		}

		$bytes = hex2bin( $hex );

		return is_string( $bytes ) ? $bytes : '';
	}

	/**
	 * Split the stored comma-separated transport list.
	 *
	 * @return string[]
	 */
	private static function split_transports( string $stored ): array {
		if ( '' === $stored ) {
			return array();
		}

		return array_values(
			array_filter(
				explode( ',', $stored ),
				static function ( $t ) {
					return '' !== $t;
				}
			)
		);
	}
}
