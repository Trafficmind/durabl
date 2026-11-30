<?php
namespace Durabl\Plugin\Tools\Expression;

use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Gatekeeper that decides whether a Wireshark-style expression
 * is safe to persist. Uses ExpressionCompiler as the source of truth — if
 * the compiler can't turn the expression into a callable matcher, the
 * expression is rejected.
 *
 * A regular expression must also be one the Trafficmind edge can run: the local
 * engine is PCRE, the edge compiles the same pattern with RE2, and a pattern only
 * PCRE accepts would be refused by the panel on every move into the zone. So a
 * `regex`/`matches` value using a construct RE2 lacks ({@see Re2Syntax}) is rejected
 * here too. The same check flags a rule already stored with one as unsupported
 * wherever the listings call {@see self::is_valid()}, and keeps it from being enabled
 * until it is edited.
 *
 * Intended for use anywhere a user-supplied expression enters the system:
 * REST controllers, form handlers, CLI commands. Validation is independent
 * of where the value came from, so a curl POST is checked the same way as
 * the admin UI.
 */
class ExpressionValidator {

	public const MAX_LENGTH = 4096;

	/** @var ExpressionCompiler */
	private $compiler;

	public function __construct( ?ExpressionCompiler $compiler = null ) {
		$this->compiler = $compiler ?? new ExpressionCompiler();
	}

	public function is_valid( string $expression ): bool {
		return null === $this->validation_error( $expression );
	}

	/**
	 * Returns null when the expression is valid, or a translatable human
	 * message describing why it was rejected.
	 */
	public function validation_error( string $expression ): ?string {
		$trimmed = trim( $expression );

		if ( '' === $trimmed ) {
			return __( 'Expression cannot be empty', 'durabl' );
		}
		if ( strlen( $expression ) > self::MAX_LENGTH ) {
			return sprintf(
				/* translators: %d: maximum expression length in bytes */
				__( 'The expression exceeds the %d-character limit', 'durabl' ),
				self::MAX_LENGTH
			);
		}
		if ( null === $this->compiler->compile( $trimmed ) ) {
			return __( 'Expression is invalid: could not parse or uses an unsupported field/operator/value', 'durabl' );
		}
		foreach ( $this->compiler->regex_patterns() as $pattern ) {
			$construct = Re2Syntax::unsupported( $pattern );
			if ( null !== $construct ) {
				return sprintf(
					/* translators: %s: the regular-expression feature, e.g. "lookahead or lookbehind assertions". */
					__( 'Expression is invalid: its regular expression uses %s, which the Trafficmind edge does not support', 'durabl' ),
					$construct
				);
			}
		}

		return null;
	}

	/**
	 * Convenience: returns a WP_Error (status 400) if the expression is
	 * invalid, or null when it passes. Lets services and controllers
	 * short-circuit with the same shape they use for other errors.
	 */
	public function as_wp_error( string $expression ): ?\WP_Error {
		$message = $this->validation_error( $expression );
		if ( null === $message ) {
			return null;
		}
		return ApiError::validation(
			'invalid_expression',
			$message
		);
	}
}
