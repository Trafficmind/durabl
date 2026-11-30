<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/** Network-wide crawler response policy, also used before the container exists. */
final class CrawlerBlockResponse {

	public const OPTION = DURABL_PREFIX . 'crawler_block_response';

	/**
	 * `{ zone, policy }` — the policy the bound zone last agreed on ({@see self::synced()}).
	 * Born network-scoped and read only by the mirror and the WAF move, so in neither
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()} nor its prime.
	 */
	public const OPTION_SYNCED  = DURABL_PREFIX . 'crawler_block_response_synced';
	public const MAX_BYTES      = 500;
	public const DEFAULT_POLICY = array(
		'response_code'    => 403,
		'response_message' => 'Contact the site owner if you believe access was blocked in error.',
	);

	/**
	 * The panel's limit on the message (`validate:"required,max=500"` over a
	 * `VARCHAR(500)`), counted in characters, not bytes ({@see self::validate_panel()}).
	 */
	public const PANEL_MAX_CHARS = 500;

	/**
	 * Validate a local write: the trimmed message must hold between 1 and
	 * {@see self::MAX_BYTES} UTF-8 bytes. Messages are plain text and escaped only at
	 * rendering. A policy the panel answered with is read by {@see self::validate_panel()}.
	 *
	 * @param mixed $policy Local input.
	 * @return array{response_code:int,response_message:string}|\WP_Error
	 */
	public static function validate( $policy ) {
		if ( ! self::well_formed( $policy ) ) {
			return self::malformed();
		}

		$message = (string) preg_replace( '/^\s+|\s+$/u', '', $policy['response_message'] );
		if ( '' === $message || strlen( $message ) > self::MAX_BYTES ) {
			return ApiError::unprocessable(
				'invalid_crawler_response',
				/* translators: %d: maximum length of the response message in bytes. */
				sprintf( __( 'The response message must contain between 1 and %d UTF-8 bytes', 'durabl' ), self::MAX_BYTES )
			);
		}

		return array(
			'response_code'    => $policy['response_code'],
			'response_message' => $message,
		);
	}

	/**
	 * Validate a policy the panel holds against the panel's own contract, which is
	 * wider than a local write's: a non-empty message of at most
	 * {@see self::PANEL_MAX_CHARS} characters, whitespace-only included, kept as it is.
	 * Refusing what the panel accepted would answer a valid zone setting as an
	 * unreachable panel and stop the mirror for good. Every policy a local write
	 * accepts passes this check too, so it also reads the stored policy.
	 *
	 * @param mixed $policy An unwrapped panel response, or a stored policy.
	 * @return array{response_code:int,response_message:string}|\WP_Error
	 */
	public static function validate_panel( $policy ) {
		if ( ! self::well_formed( $policy ) ) {
			return self::malformed();
		}

		$message = $policy['response_message'];
		// The callers only log a refusal here, so it carries the generic message.
		if ( '' === $message || (int) preg_match_all( '/./su', $message ) > self::PANEL_MAX_CHARS ) {
			return self::malformed();
		}

		return array(
			'response_code'    => $policy['response_code'],
			'response_message' => $message,
		);
	}

	/**
	 * Whether $policy has a 402/403 code and a valid UTF-8 message.
	 *
	 * @param mixed $policy
	 * @phpstan-assert-if-true array{response_code: 402|403, response_message: string} $policy
	 */
	private static function well_formed( $policy ): bool {
		return is_array( $policy ) && in_array( $policy['response_code'] ?? null, array( 402, 403 ), true )
			&& is_string( $policy['response_message'] ?? null ) && 1 === preg_match( '//u', $policy['response_message'] );
	}

	private static function malformed(): \WP_Error {
		return ApiError::unprocessable( 'invalid_crawler_response', __( 'Choose response code 402 or 403 and a valid response message', 'durabl' ) );
	}

	/**
	 * Last valid policy, or the safe default for missing or corrupt storage. Read
	 * against the panel's contract, since a mirrored policy may hold what a local
	 * write would refuse.
	 *
	 * @return array{response_code:int,response_message:string}
	 */
	public static function get(): array {
		$policy = self::validate_panel( NetworkOptions::get( self::OPTION, self::DEFAULT_POLICY ) );

		return $policy instanceof \WP_Error ? self::DEFAULT_POLICY : $policy;
	}

	/**
	 * Store a local write: the complete response policy, validated as a local write
	 * ({@see self::validate()}), in one option.
	 *
	 * @param array<string,mixed> $policy Policy to validate and persist atomically.
	 * @return array{response_code:int,response_message:string}|\WP_Error
	 */
	public static function save( array $policy ) {
		$policy = self::validate( $policy );
		if ( $policy instanceof \WP_Error ) {
			return $policy;
		}

		return self::store( $policy );
	}

	/**
	 * Persist an already validated policy.
	 *
	 * @param array{response_code:int,response_message:string} $policy
	 * @return array{response_code:int,response_message:string}|\WP_Error
	 */
	private static function store( array $policy ) {
		if ( ! NetworkOptions::put( self::OPTION, $policy, true ) ) {
			return ApiError::internal( 'crawler_response_store_failed', __( 'Could not save the crawler response settings', 'durabl' ) );
		}

		return $policy;
	}

	/**
	 * Store a policy the zone confirmed, and record it as what that zone agreed on
	 * ({@see self::synced()}). Validated against the panel's contract
	 * ({@see self::validate_panel()}): it is the zone's value, whichever side wrote it.
	 * A failed local mirror must never turn a successful upstream write into an error.
	 *
	 * @param array<string,mixed> $policy
	 * @param string              $zone   The zone it came from; '' records nothing.
	 */
	public static function mirror( array $policy, string $zone = '' ): void {
		try {
			$saved = self::validate_panel( $policy );
			if ( ! $saved instanceof \WP_Error ) {
				$saved = self::store( $saved );
			}
			if ( ! $saved instanceof \WP_Error ) {
				if ( '' !== $zone ) {
					self::record_synced( $zone, $saved );
				}
				return;
			}
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'AICrawlers: crawler response mirror raised an unexpected error.', array( 'exception' => get_class( $e ) ) );
			return;
		}
		Logger::log_warning( 'AICrawlers: could not mirror the panel crawler response settings.' );
	}

	/**
	 * The policy this zone and this server last agreed on, or null when none was
	 * agreed for this zone: the WAF move pushes the local policy only when it differs,
	 * so a zone value set on the panel is not reverted by a policy nobody changed here.
	 *
	 * @return array{response_code:int,response_message:string}|null
	 */
	public static function synced( string $zone ): ?array {
		$synced = NetworkOptions::get( self::OPTION_SYNCED, array() );
		if ( ! is_array( $synced ) || ( $synced['zone'] ?? null ) !== $zone ) {
			return null;
		}
		$policy = self::validate_panel( $synced['policy'] ?? null );

		return $policy instanceof \WP_Error ? null : $policy;
	}

	/**
	 * Record what this zone and this server agree on ({@see self::synced()}).
	 *
	 * @param array{response_code:int,response_message:string} $policy
	 */
	public static function record_synced( string $zone, array $policy ): void {
		$value = array(
			'zone'   => $zone,
			'policy' => $policy,
		);
		if ( NetworkOptions::get( self::OPTION_SYNCED, array() ) !== $value ) {
			NetworkOptions::update( self::OPTION_SYNCED, $value, false );
		}
	}

	/** Seed autoloaded request-path policy without overwriting a saved value. */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION, self::DEFAULT_POLICY, true );
	}
}
