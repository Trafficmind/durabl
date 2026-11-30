<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\RestrictedKey;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\VpnPromoCodesConnection;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The installation's ApexGuard VPN promo codes, read from the panel and
 * revealed through it ({@see VpnPromoCodesConnection}). ApexGuard owns every
 * code and its state; a redemption happens on ApexGuard's own page and shows
 * up as `redeemed` on the next list.
 *
 * The upstream payload is whitelisted field by field before it reaches the
 * admin UI: a code object is
 * `{ id, slot, label, status, revealed, code, redeem_url, redeemed_at }`,
 * where `id` is ApexGuard's positive integer code id, `status` is one of
 * {@see self::STATUSES}, `code` and `redeem_url` are non-null only for a
 * revealed code that is still available (`redeem_url` an https URL), and
 * `redeemed_at` is a UTC RFC 3339 string or null. An entry the plugin cannot
 * represent is dropped from a list and fails a reveal.
 *
 * The codes belong to the installation's restricted key
 * ({@see RestrictedKey}), whatever account is connected; a list registers the
 * key first when it needs registering ({@see RestrictedKeyRegistration::ensure()}).
 * Abuse limiting for installations without an account is not implemented yet;
 * the panel would own it. A reinstall mints a new key and so gets a new code set.
 */
class VpnPromoCodesService {

	/** Path pattern of the reveal route's code id; {@see self::reveal()} narrows it to a positive integer. */
	public const ID_PATTERN = '\d+';

	public const STATUS_AVAILABLE = 'available';

	public const STATUS_REDEEMED = 'redeemed';

	private const STATUSES = array( self::STATUS_AVAILABLE, self::STATUS_REDEEMED );

	/** A positive integer id of at most 18 digits, within the range of a signed 64-bit integer. */
	private const ID_GRAMMAR = '/^[1-9]\d{0,17}$/';

	/** @var VpnPromoCodesConnection */
	private $connection;

	/** @var RestrictedKeyRegistration */
	private $key;

	public function __construct( VpnPromoCodesConnection $connection, RestrictedKeyRegistration $key ) {
		$this->connection = $connection;
		$this->key        = $key;
	}

	/**
	 * The installation's promo codes with their totals, registering the key first
	 * when it needs registering. No usable key (409, {@see self::access_error()},
	 * also after a 401 that left the key unusable), a panel refusal (429 for too many requests,
	 * otherwise its 4xx), an unavailable VPN provider (the panel's 502/503), an
	 * unreachable panel (502) and a payload without a code list (502) each come
	 * back as a `WP_Error`.
	 *
	 * @return array{total: int, available: int, codes: array<int, array{id: int, slot: int, label: string, status: string, revealed: bool, code: string|null, redeem_url: string|null, redeemed_at: string|null}>}|\WP_Error
	 */
	public function list() {
		$access_error = self::access_error( $this->key->ensure() );
		if ( null !== $access_error ) {
			return $access_error;
		}

		try {
			$payload = $this->connection->list();
		} catch ( ApiException $e ) {
			Logger::log_error(
				'Failed to list VPN promo codes.',
				array(
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);
			return $this->refused_key_error( $e ) ?? self::upstream_error( $e, 'vpn_promo_codes_failed' );
		}

		if ( ! isset( $payload['codes'] ) || ! is_array( $payload['codes'] ) ) {
			Logger::log_error( 'VPN promo codes response carries no code list.' );
			return ApiError::upstream(
				'vpn_promo_codes_failed',
				__( 'Could not load your promo codes. Please try again.', 'durabl' )
			);
		}

		$codes   = array();
		$dropped = 0;
		foreach ( array_values( $payload['codes'] ) as $row ) {
			$code = is_array( $row ) ? self::normalize_code( $row ) : null;
			if ( null === $code ) {
				++$dropped;
				continue;
			}
			$codes[] = $code;
		}

		if ( $dropped > 0 ) {
			Logger::log_warning( 'VPN promo codes response carried entries outside the contract.', array( 'count' => $dropped ) );
		}

		$available = count(
			array_filter(
				$codes,
				static function ( array $code ): bool {
					return self::STATUS_AVAILABLE === $code['status'];
				}
			)
		);

		return array(
			'total'     => self::non_negative_int( $payload['total'] ?? null ) ?? count( $codes ),
			'available' => self::non_negative_int( $payload['available'] ?? null ) ?? $available,
			'codes'     => $codes,
		);
	}

	/**
	 * Reveal one promo code and return it: revealed with `code` filled, or
	 * `redeemed` when it was redeemed in the meantime. A malformed id (400), a
	 * code the panel does not know for this installation (404 — the list is
	 * stale), too many requests (429), another panel refusal (its 4xx), an
	 * unavailable VPN provider (the panel's 502/503), an unreachable panel (502)
	 * and an answer that is not the requested code in one of those two states
	 * (502) each come back as a `WP_Error`; a code requested without a usable key
	 * (the key is never registered here), or answered with a 401 that left the
	 * key unusable, is the 409 of {@see self::access_error()}.
	 *
	 * @return array{id: int, slot: int, label: string, status: string, revealed: bool, code: string|null, redeem_url: string|null, redeemed_at: string|null}|\WP_Error
	 */
	public function reveal( string $id ) {
		if ( 1 !== preg_match( self::ID_GRAMMAR, $id ) ) {
			return ApiError::validation(
				'vpn_promo_code_invalid_id',
				__( 'The entered promotion code could not be found', 'durabl' )
			);
		}

		$access_error = self::access_error( $this->key->state() );
		if ( null !== $access_error ) {
			return $access_error;
		}

		try {
			$payload = $this->connection->reveal( $id );
		} catch ( ApiException $e ) {
			Logger::log_error(
				'Failed to reveal a VPN promo code.',
				array(
					'id'      => $id,
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);
			if ( 404 === $e->status ) {
				return ApiError::not_found(
					'vpn_promo_code_not_found',
					__( 'This promo code is no longer available', 'durabl' )
				);
			}
			return $this->refused_key_error( $e ) ?? self::upstream_error( $e, 'vpn_promo_code_reveal_failed' );
		}

		$code = self::normalize_code( $payload );
		if ( null === $code || (int) $id !== $code['id'] || ( self::STATUS_REDEEMED !== $code['status'] && null === $code['code'] ) ) {
			Logger::log_error( 'VPN promo code reveal response is outside the contract.', array( 'id' => $id ) );
			return ApiError::upstream(
				'vpn_promo_code_reveal_failed',
				__( 'Could not get the promo code. Please try again.', 'durabl' )
			);
		}

		return $code;
	}

	/**
	 * Null for a usable key, and a 409 naming the state otherwise: the key was
	 * refused (`vpn_key_rejected`) or its registration has not been answered yet
	 * (`vpn_activation_pending`).
	 */
	private static function access_error( string $state ): ?\WP_Error {
		if ( RestrictedKeyRegistration::READY === $state ) {
			return null;
		}
		if ( RestrictedKeyRegistration::REJECTED === $state ) {
			return ApiError::precondition(
				'vpn_key_rejected',
				__( 'Trafficmind refused this site\'s key, so the promo codes cannot be shown', 'durabl' )
			);
		}

		return ApiError::precondition(
			'vpn_activation_pending',
			__( 'Your promo codes are being requested from Trafficmind. Please check again in a few minutes.', 'durabl' )
		);
	}

	/**
	 * The 409 of {@see self::access_error()} when a 401 left the key unusable, and
	 * null otherwise. The client hands a refused key back before the exception
	 * arrives ({@see \Durabl\Plugin\Client\RestrictedKeyApiClient}), so the state
	 * is re-read past the cache: pending, and the next list registers it again. A
	 * 401 here is never final, however often it repeats. A key that is still
	 * registered keeps the upstream error.
	 */
	private function refused_key_error( ApiException $e ): ?\WP_Error {
		if ( 401 !== $e->status ) {
			return null;
		}

		NetworkOptions::flush_cache( RestrictedKey::OPTION_REGISTRATION );
		return self::access_error( $this->key->state() );
	}

	/**
	 * Map a failed panel call. A 502/503 carrying the panel's error envelope
	 * (an `error.type`, {@see ApiException::$type}) is ApexGuard not configured,
	 * busy or failing: the VPN provider's outage, reported without the "could
	 * not reach Trafficmind" flag. Any other 502/503, a JSON one from a proxy
	 * in front of the panel included, is the panel being unreachable.
	 */
	private static function upstream_error( ApiException $e, string $code ): \WP_Error {
		if ( 429 === $e->status ) {
			return ApiError::rate_limited(
				'vpn_promo_codes_rate_limited',
				__( 'Too many promo code requests. Please wait a minute and try again.', 'durabl' )
			);
		}

		if ( null !== $e->type && in_array( $e->status, array( 502, 503 ), true ) ) {
			return ApiError::external_unavailable(
				$code,
				__( 'The VPN provider is unavailable. Please try again later.', 'durabl' ),
				$e->status
			);
		}

		return ApiError::from_upstream( $e, $code );
	}

	/**
	 * Whitelist one upstream code object, or null when its id or status is
	 * outside the contract.
	 *
	 * @param array<mixed> $row
	 * @return array{id: int, slot: int, label: string, status: string, revealed: bool, code: string|null, redeem_url: string|null, redeemed_at: string|null}|null
	 */
	private static function normalize_code( array $row ): ?array {
		$id = $row['id'] ?? null;
		if ( is_int( $id ) ) {
			$id = (string) $id;
		}
		if ( ! is_string( $id ) || 1 !== preg_match( self::ID_GRAMMAR, $id ) ) {
			return null;
		}

		$status = $row['status'] ?? null;
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return null;
		}

		$revealed = true === ( $row['revealed'] ?? null );
		$usable   = $revealed && self::STATUS_AVAILABLE === $status;

		$code = $row['code'] ?? null;
		$code = $usable && is_string( $code ) ? sanitize_text_field( $code ) : '';

		$redeem_url = $row['redeem_url'] ?? null;
		$redeem_url = $usable && is_string( $redeem_url ) ? self::https_url( $redeem_url ) : '';

		$label = $row['label'] ?? null;

		$redeemed_at = $row['redeemed_at'] ?? null;

		return array(
			'id'          => (int) $id,
			'slot'        => self::non_negative_int( $row['slot'] ?? null ) ?? 0,
			'label'       => is_string( $label ) ? sanitize_text_field( $label ) : '',
			'status'      => $status,
			'revealed'    => $revealed,
			'code'        => '' === $code ? null : $code,
			'redeem_url'  => '' === $redeem_url ? null : $redeem_url,
			'redeemed_at' => is_string( $redeemed_at ) ? self::normalize_timestamp( $redeemed_at ) : null,
		);
	}

	/** The URL sanitized for storage when it is an absolute https URL, `''` otherwise. */
	private static function https_url( string $url ): string {
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || '' === (string) wp_parse_url( $url, PHP_URL_HOST ) ) {
			return '';
		}

		return esc_url_raw( $url, array( 'https' ) );
	}

	/**
	 * A non-negative integer from an int or a digit string, or null for anything else.
	 *
	 * @param mixed $value
	 */
	private static function non_negative_int( $value ): ?int {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}
		if ( is_string( $value ) && 1 === preg_match( '/^\d{1,9}$/', $value ) ) {
			return (int) $value;
		}

		return null;
	}

	/**
	 * An RFC 3339 instant re-emitted in UTC (`Y-m-d\TH:i:s\Z`), or null for
	 * anything else — relative or partial date strings included.
	 */
	private static function normalize_timestamp( string $value ): ?string {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/i', $value ) ) {
			return null;
		}

		// The pattern admits up to nine fractional digits, while PHP before 8.0 cannot
		// parse more than six; the canonical form drops the fraction anyway.
		$value = (string) preg_replace( '/(\.\d{6})\d+/', '$1', $value );

		try {
			$date = new \DateTimeImmutable( $value );
		} catch ( \Exception $e ) {
			return null;
		}

		// DateTimeImmutable rolls an impossible date over (Feb 30 into March).
		if ( $date->format( 'Y-m-d\TH:i:s' ) !== strtoupper( (string) substr( $value, 0, 19 ) ) ) {
			return null;
		}

		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}
}
