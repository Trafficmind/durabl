<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Hardening\ContentSecurityPolicy;
use Durabl\Plugin\Hardening\CorsPolicy;
use Durabl\Plugin\Hardening\CrossOriginPolicy;
use Durabl\Plugin\Hardening\CspLearning;
use Durabl\Plugin\Hardening\EssentialHeadersPolicy;
use Durabl\Plugin\Hardening\HstsPolicy;
use Durabl\Plugin\Hardening\PermissionsPolicy;
use Durabl\Plugin\Hardening\SecurityHeaderSettings;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Security headers: the stored policies, their defaults, and the checks a
 * policy passes before it replaces the stored one.
 */
class SecurityHeadersService {

	/** Serialises saves: every save rewrites the whole option, every policy included. */
	private const LOCK_NAME = 'security_headers';

	/** Covers a save in flight. */
	private const LOCK_TIMEOUT_SECONDS = 30;

	/** Each policy and the class holding its rows and rules. */
	private const MODELS = SecurityHeaderSettings::MODELS;

	/**
	 * The name a refusal gives a row, by model: the header it sends, or the directive it
	 * adds. A row missing here (a CSP directive, a Permissions Policy feature) is named
	 * by its key, which is what it sends.
	 */
	private const LABELS = array(
		EssentialHeadersPolicy::class => EssentialHeadersPolicy::HEADERS,
		HstsPolicy::class             => HstsPolicy::DIRECTIVES,
		PermissionsPolicy::class      => array( PermissionsPolicy::OTHER => PermissionsPolicy::HEADER ),
		CrossOriginPolicy::class      => CrossOriginPolicy::HEADERS,
		CorsPolicy::class             => CorsPolicy::HEADERS,
	);

	/**
	 * Every policy as stored.
	 *
	 * @return array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}>
	 */
	public function get(): array {
		return SecurityHeaderSettings::all();
	}

	/**
	 * Every policy as "Reset to defaults" puts it back.
	 *
	 * @return array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}>
	 */
	public function defaults(): array {
		return SecurityHeaderSettings::defaults();
	}

	/**
	 * Replace one policy. A body without the policy's shape
	 * ({@see \Durabl\Plugin\Hardening\HeaderPolicy::malformed()}) is refused as
	 * malformed, naming the row in `data.field` when a row is at fault (for API
	 * clients: the admin UI only ever sends the normalised read). A ticked row the
	 * policy's rules refuse fails the whole write, naming every refused row in
	 * `data.fields` (`{ key: error }`). Saves are serialised on a network lock and re-read
	 * the option inside it, so a concurrent save of the other policy is never reverted. A
	 * save refused the lock while another save holds it changes nothing; on a server
	 * without advisory locks it runs unserialised.
	 *
	 * @param array<string, mixed> $policy `{ enabled, fields }` as submitted.
	 * @return array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}>|\WP_Error
	 *         Every policy after the write.
	 */
	public function update( string $name, array $policy ) {
		if ( ! isset( self::MODELS[ $name ] ) ) {
			return $this->unknown_policy();
		}

		$normalized = $this->checked( self::MODELS[ $name ], $policy );
		if ( $normalized instanceof \WP_Error ) {
			return $normalized;
		}

		return $this->locked(
			function () use ( $name, $normalized ) {
				// This request may have read the option before it waited; keep the other
				// policies as the previous save stored them.
				NetworkOptions::flush_cache( SecurityHeaderSettings::OPTION );

				return $this->store( $name, $normalized );
			}
		);
	}

	/**
	 * Rewrite one policy from the stored one: `$change` receives the policy as stored
	 * now, read inside the save lock, and returns the policy to store. The result passes
	 * the same shape check and rules as {@see self::update()}, so a ticked row the
	 * change leaves refused fails the whole write. Unlike `update()`, whose body is
	 * built before the wait, a save of the same policy that finished while this one
	 * waited is built upon rather than reverted.
	 *
	 * `$change` may also return null to write nothing, or a \WP_Error to refuse with
	 * nothing written. `$then`, when given, runs inside the same lock once the policy is
	 * written (or nothing was to be written), for state kept beside the policy; a
	 * \WP_Error it returns is the answer.
	 *
	 * @param callable(array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}): (array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}|null|\WP_Error) $change
	 *        Receives and returns `{ enabled, fields }`.
	 * @param (callable(): (true|\WP_Error))|null $then
	 * @return array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}>|\WP_Error
	 *         Every policy after the write.
	 */
	public function change( string $name, callable $change, ?callable $then = null ) {
		if ( ! isset( self::MODELS[ $name ] ) ) {
			return $this->unknown_policy();
		}

		return $this->locked(
			function () use ( $name, $change, $then ) {
				NetworkOptions::flush_cache( SecurityHeaderSettings::OPTION );

				$changed = $change( SecurityHeaderSettings::all()[ $name ] );
				if ( $changed instanceof \WP_Error ) {
					return $changed;
				}

				if ( null === $changed ) {
					$policies = $this->get();
				} else {
					$normalized = $this->checked( self::MODELS[ $name ], $changed );
					if ( $normalized instanceof \WP_Error ) {
						return $normalized;
					}

					$policies = $this->store( $name, $normalized );
					if ( $policies instanceof \WP_Error ) {
						return $policies;
					}
				}

				if ( null !== $then ) {
					$done = $then();
					if ( $done instanceof \WP_Error ) {
						return $done;
					}
				}

				return $policies;
			}
		);
	}

	/**
	 * Rewrite CSP learning mode's state from the stored one, on the same lock and re-read
	 * as a policy save, so neither reverts the other. `$change` receives the state as
	 * stored now (null for none) and returns the state to store, null to remove it, or a
	 * \WP_Error to refuse with nothing written. The policies are kept as they read.
	 *
	 * @param callable(array{started_at: int, ends_at: int, collector: string}|null): (array{started_at: int, ends_at: int, collector: string}|null|\WP_Error) $change
	 * @param bool $wait Whether to wait for a save holding the lock; without waiting, a
	 *                   held lock is `409 security_headers_busy` at once (the nightly purge).
	 * @return array{state: string, started_at: int|null, ends_at: int|null, collector: string|null}|\WP_Error
	 *         The state after the write ({@see CspLearning::status()}).
	 */
	public function change_learning( callable $change, bool $wait = true ) {
		return $this->locked(
			static function () use ( $change ) {
				NetworkOptions::flush_cache( SecurityHeaderSettings::OPTION );

				$learning = $change( SecurityHeaderSettings::learning() );
				if ( $learning instanceof \WP_Error ) {
					return $learning;
				}

				if ( ! SecurityHeaderSettings::put_learning( $learning ) ) {
					return ApiError::internal( 'csp_learning_not_saved' );
				}

				return CspLearning::status( SecurityHeaderSettings::learning(), time() );
			},
			$wait ? self::LOCK_TIMEOUT_SECONDS : 0
		);
	}

	/**
	 * Put the option back to a fresh installation's — removed, then seeded again, so no
	 * learning session is left — and run `$then` for state kept beside it (the learning
	 * rows), all on the save lock. A policy save or a learning change that waited on the
	 * lock then re-reads the restored option instead of writing back what it read before.
	 * Busy and unsupported locks are answered as for a save.
	 *
	 * @param callable(): (true|\WP_Error) $then Runs once the option is restored; a
	 *                                           \WP_Error it returns is the answer.
	 * @return array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}>|\WP_Error
	 *         Every policy after the reset.
	 */
	public function restore_defaults( callable $then ) {
		return $this->locked(
			function () use ( $then ) {
				NetworkOptions::purge( SecurityHeaderSettings::OPTION );
				SecurityHeaderSettings::create_defaults();

				$done = $then();
				if ( $done instanceof \WP_Error ) {
					return $done;
				}

				return $this->get();
			}
		);
	}

	/**
	 * A submitted policy in the model's shape, or the refusal: malformed when it lacks
	 * the shape, invalid when a ticked row breaks the rules.
	 *
	 * @param mixed $policy
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}|\WP_Error
	 */
	private function checked( string $model, $policy ) {
		$malformed = $model::malformed( $policy );

		if ( 'enabled' === $malformed || 'fields' === $malformed ) {
			return ApiError::validation(
				'security_headers_malformed',
				__( 'Send the policy as an object with enabled (true or false) and fields (an object of rows)', 'durabl' )
			);
		}

		if ( null !== $malformed ) {
			return ApiError::validation(
				'security_headers_malformed',
				sprintf( $this->shape( $model, $malformed ), $this->label( $model, $malformed ) ),
				array( 'field' => $malformed )
			);
		}

		$normalized = $model::normalize( $policy );
		$errors     = $model::errors( $normalized );

		if ( array() !== $errors ) {
			reset( $errors );
			$key = (string) key( $errors );

			return ApiError::validation(
				'security_headers_invalid',
				sprintf(
					/* translators: 1: an HTTP header name, a CSP directive or the name of a row, 2: why its value was refused. */
					__( '%1$s: %2$s', 'durabl' ),
					$this->label( $model, $key ),
					$this->reason( $errors[ $key ] )
				),
				array( 'fields' => $errors )
			);
		}

		return $normalized;
	}

	/**
	 * Run a save on the network lock. A save refused the lock while another save holds it
	 * runs nothing and is `409 security_headers_busy`; on a database that cannot take
	 * advisory locks it runs unserialised rather than never.
	 *
	 * @template T of array<string, mixed>
	 * @param callable(): (T|\WP_Error) $save    Answers what was written, or a \WP_Error.
	 * @param int                       $timeout Seconds to wait for a save holding the lock.
	 * @return T|\WP_Error
	 */
	private function locked( callable $save, int $timeout = self::LOCK_TIMEOUT_SECONDS ) {
		$attempt = NamedLock::attempt_network( self::LOCK_NAME, $timeout, $save );
		$result  = $attempt->result();
		if ( $attempt->acquired() && null !== $result ) {
			return $result;
		}
		if ( $attempt->busy() ) {
			return ApiError::precondition(
				'security_headers_busy',
				__( 'Another change to the security headers is still being saved. Try again in a moment.', 'durabl' )
			);
		}

		return $save();
	}

	/**
	 * Write one policy over the option as stored now. The caller flushes this request's
	 * cached copy of the option first.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $normalized
	 * @return array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}>|\WP_Error
	 */
	private function store( string $name, array $normalized ) {
		if ( ! SecurityHeaderSettings::put( $name, $normalized ) ) {
			return ApiError::internal( 'security_headers_not_saved' );
		}

		return $this->get();
	}

	private function unknown_policy(): \WP_Error {
		return ApiError::not_found( 'security_headers_unknown_policy', __( 'This security header policy does not exist.', 'durabl' ) );
	}

	/**
	 * The name a refusal gives a row ({@see self::LABELS}): the header or directive it
	 * sends, the CSP directive or Permissions Policy feature it is named after, or, for
	 * a row that is not a directive of its own, the name the card gives it.
	 */
	private function label( string $model, string $key ): string {
		$names = array(
			ContentSecurityPolicy::class => array(
				ContentSecurityPolicy::EMBEDDING_DOMAINS => __( 'Embedding domains', 'durabl' ),
			),
		);

		return $names[ $model ][ $key ] ?? self::LABELS[ $model ][ $key ] ?? $key;
	}

	/**
	 * The shape a row must be sent in, by the type of its value, as a format taking the
	 * row's name.
	 */
	private function shape( string $model, string $key ): string {
		$shapes = array(
			/* translators: %s: an HTTP header name or a CSP directive. */
			'text'    => __( '%s: Send this row as an object with send (true or false) and value (text)', 'durabl' ),
			/* translators: %s: an HTTP header name or a CSP directive. */
			'list'    => __( '%s: Send this row as an object with send (true or false) and value (a list of text)', 'durabl' ),
			/* translators: %s: an HTTP header name or a CSP directive. */
			'flag'    => __( '%s: Send this row as an object with send (true or false) and value (true or false)', 'durabl' ),
			/* translators: %s: an HTTP header name or an HSTS directive. */
			'number'  => __( '%s: Send this row as an object with send (true or false) and value (a number or text)', 'durabl' ),
			/* translators: %s: a CSP directive or the name of a CSP row. */
			'sources' => __( '%s: Send this row as an object with send (true or false) and value (a list of up to 100 sources, each up to 255 characters)', 'durabl' ),
			/* translators: %s: the CSP directive frame-ancestors. self and none are values; keep them verbatim. */
			'choice'  => __( '%s: Send this row as an object with send (true or false) and value (self or none)', 'durabl' ),
		);

		if ( ContentSecurityPolicy::class === $model && ContentSecurityPolicy::FRAME_ANCESTORS === $key ) {
			return $shapes['choice'];
		}

		if ( ContentSecurityPolicy::class === $model
			&& ( ContentSecurityPolicy::EMBEDDING_DOMAINS === $key || in_array( $key, ContentSecurityPolicy::SOURCE_DIRECTIVES, true ) )
		) {
			return $shapes['sources'];
		}

		if ( ( CorsPolicy::class === $model && CorsPolicy::MAX_AGE === $key )
			|| ( HstsPolicy::class === $model && HstsPolicy::MAX_AGE === $key )
		) {
			return $shapes['number'];
		}

		$default = $model::defaults()['fields'][ $key ]['value'];

		if ( is_bool( $default ) ) {
			return $shapes['flag'];
		}

		return is_array( $default ) ? $shapes['list'] : $shapes['text'];
	}

	private function reason( string $error ): string {
		$reasons = array(
			CorsPolicy::ERROR_REQUIRED                    => __( 'Enter a value or clear the checkbox', 'durabl' ),
			CorsPolicy::ERROR_ORIGIN                      => sprintf(
				/* translators: 1: an example origin, 2: an example origin with a wildcard. */
				__( 'Use * or full origins such as %1$s, separated by spaces. A wildcard inside an origin, such as %2$s, is not supported.', 'durabl' ),
				'https://example.com',
				'https://*.example.com'
			),
			CorsPolicy::ERROR_SECONDS                     => __( 'Enter a whole number of seconds', 'durabl' ),
			CorsPolicy::ERROR_HEADER_NAME                 => __( 'Use header names only, such as Content-Type, separated by spaces or commas', 'durabl' ),
			CorsPolicy::ERROR_CREDENTIALS_WILDCARD        => __( 'Browsers refuse * while credentials are allowed. List the origins instead.', 'durabl' ),
			ContentSecurityPolicy::ERROR_SEPARATOR        => __( 'Separate values with spaces, not commas or semicolons', 'durabl' ),
			ContentSecurityPolicy::ERROR_CHARACTER        => __( 'Use plain ASCII characters only. Enter an internationalized domain name in its punycode form.', 'durabl' ),
			ContentSecurityPolicy::ERROR_NONE_COMBINED    => __( "'none' cannot be combined with other sources", 'durabl' ),
			ContentSecurityPolicy::ERROR_TOO_MANY         => sprintf(
				/* translators: %d: the most sources a CSP directive holds. */
				_n( 'A directive holds at most %d source', 'A directive holds at most %d sources', ContentSecurityPolicy::MAX_SOURCES, 'durabl' ),
				ContentSecurityPolicy::MAX_SOURCES
			),
			ContentSecurityPolicy::ERROR_UNQUOTED_KEYWORD => sprintf(
				/* translators: %s: a CSP keyword in single quotes, kept verbatim. */
				__( 'Put this keyword in single quotes, for example %s', 'durabl' ),
				"'self'"
			),
			ContentSecurityPolicy::ERROR_ANCESTOR_SOURCE  => sprintf(
				/* translators: 1: an example origin, 2: an example origin with a wildcard. */
				__( 'Enter an origin such as %1$s or %2$s', 'durabl' ),
				'https://example.com',
				'https://*.example.com'
			),
			EssentialHeadersPolicy::ERROR_CHOICE          => __( 'Choose one of the offered values', 'durabl' ),
			EssentialHeadersPolicy::ERROR_UNSAFE_REFERRER => __( 'This value sends the full address of the page to other sites. Choose a stricter policy.', 'durabl' ),
			PermissionsPolicy::ERROR_SYNTAX               => sprintf(
				/* translators: 1: and 2: example Permissions-Policy entries, kept verbatim. */
				__( 'Use comma-separated entries such as %1$s or %2$s', 'durabl' ),
				'camera=()',
				'geolocation=(self "https://example.com")'
			),
			PermissionsPolicy::ERROR_DUPLICATE_FEATURE    => __( 'This feature has its own row or is listed twice', 'durabl' ),
			HstsPolicy::ERROR_PRELOAD_REQUIREMENTS        => __( 'Preloading needs includeSubDomains and a max-age of at least 1 year', 'durabl' ),
		);

		return $reasons[ $error ] ?? $reasons[ CorsPolicy::ERROR_REQUIRED ];
	}
}
