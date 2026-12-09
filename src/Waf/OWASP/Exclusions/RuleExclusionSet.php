<?php
namespace Durabl\Plugin\Waf\OWASP\Exclusions;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Http\RequestArgs;

defined( 'ABSPATH' ) || exit;

/**
 * What each rule leaves out of one request, by rule id: argument values and argument names by
 * the exact name as sent, the raw body, cookies by their exact name and value, and cookie names
 * by the exact name. The shape {@see self::for_rule()} answers is the one
 * `RuleEvaluator::evaluate()` reads.
 *
 * An exclusion class fills one set once per request, from the rows whose route and gate the
 * request meets, and answers every rule from it. A rule no row names leaves nothing out.
 *
 * @phpstan-type Excluded array{fields: list<string>, names: list<string>, members: array<string, list<array{0: string, 1: string|null}>>}
 */
final class RuleExclusionSet {

	/** The collection of the raw body, and the name of its one member. */
	private const BODY = 'REQUEST_BODY';

	private const COOKIES = 'REQUEST_COOKIES';

	private const COOKIE_NAMES = 'REQUEST_COOKIES_NAMES';

	/** @var array<int, Excluded> */
	private $by_rule = array();

	/**
	 * Leave the value of the argument `$name` out of the rules `$rule_ids`.
	 *
	 * @param list<int> $rule_ids
	 */
	public function field( string $name, array $rule_ids ): self {
		foreach ( $rule_ids as $id ) {
			$this->slot( $id );
			$this->by_rule[ $id ]['fields'][] = $name;
		}

		return $this;
	}

	/**
	 * Leave the argument name `$name` itself out of the rules `$rule_ids`.
	 *
	 * @param list<int> $rule_ids
	 */
	public function name( string $name, array $rule_ids ): self {
		foreach ( $rule_ids as $id ) {
			$this->slot( $id );
			$this->by_rule[ $id ]['names'][] = $name;
		}

		return $this;
	}

	/**
	 * Leave each field of `$table` out of its rules wherever the copy the rules would skip is the
	 * one WordPress reads ({@see RequestRoute::reads_one_copy()}).
	 *
	 * @param array<string, array{0: string, 1: list<int>}> $table Field => [ source, rule ids ].
	 */
	public function fields_read( Request $request, array $table ): self {
		foreach ( $table as $name => list( $source, $rule_ids ) ) {
			if ( RequestRoute::reads_one_copy( $request, $name, $source ) ) {
				$this->field( $name, $rule_ids );
			}
		}

		return $this;
	}

	/**
	 * Leave each argument name of `$table` itself out of its rules, on the same terms as
	 * {@see self::fields_read()}.
	 *
	 * @param array<string, array{0: string, 1: list<int>}> $table Name => [ source, rule ids ].
	 */
	public function names_read( Request $request, array $table ): self {
		foreach ( $table as $name => list( $source, $rule_ids ) ) {
			if ( RequestRoute::reads_one_copy( $request, $name, $source ) ) {
				$this->name( $name, $rule_ids );
			}
		}

		return $this;
	}

	/**
	 * Leave the raw body out of the rules `$rule_ids`.
	 *
	 * @param list<int> $rule_ids
	 */
	public function body( array $rule_ids ): self {
		foreach ( $rule_ids as $id ) {
			$this->slot( $id );
			$this->by_rule[ $id ]['members'][ self::BODY ][] = array( '', null );
		}

		return $this;
	}

	/**
	 * Leave the raw body out of the rules `$rule_ids` when the request posts an urlencoded form:
	 * the body a form's own fields make up, never JSON, XML or a file.
	 *
	 * @param list<int> $rule_ids
	 */
	public function form_body( Request $request, array $rule_ids ): self {
		if ( self::posts_form( $request ) ) {
			$this->body( $rule_ids );
		}

		return $this;
	}

	/**
	 * Leave the value of every argument of an urlencoded form body out of the rules `$rule_ids`,
	 * each by its name as sent and only where the body copy is the one WordPress reads
	 * ({@see RequestRoute::body_names_read()}, one pass over the arguments). The argument names, the query and every other rule
	 * are still read.
	 *
	 * @param list<int> $rule_ids
	 */
	public function form_fields( Request $request, array $rule_ids ): self {
		if ( array() === $rule_ids || ! self::posts_form( $request ) ) {
			return $this;
		}

		foreach ( RequestRoute::body_names_read( $request ) as $name ) {
			$this->field( $name, $rule_ids );
		}

		return $this;
	}

	/** Whether the request posts an urlencoded form. */
	private static function posts_form( Request $request ): bool {
		return 'POST' === $request->get_method() && RequestArgs::BODY_FORM === $request->args()->body_kind();
	}

	/**
	 * Leave the cookie `$name` out of the rules `$rule_ids`, only while it carries exactly `$value`.
	 *
	 * @param list<int> $rule_ids
	 */
	public function cookie( string $name, string $value, array $rule_ids ): self {
		foreach ( $rule_ids as $id ) {
			$this->slot( $id );
			$this->by_rule[ $id ]['members'][ self::COOKIES ][] = array( $name, $value );
		}

		return $this;
	}

	/**
	 * Leave the cookie name `$name` itself out of the rules `$rule_ids`. Every cookie sent under
	 * that exact name is still read as a value.
	 *
	 * @param list<int> $rule_ids
	 */
	public function cookie_name( string $name, array $rule_ids ): self {
		foreach ( $rule_ids as $id ) {
			$this->slot( $id );
			$this->by_rule[ $id ]['members'][ self::COOKIE_NAMES ][] = array( $name, null );
		}

		return $this;
	}

	/**
	 * What rule `$rule_id` leaves out.
	 *
	 * @return Excluded
	 */
	public function for_rule( int $rule_id ): array {
		return $this->by_rule[ $rule_id ] ?? self::none();
	}

	/**
	 * The ids of the rules that leave anything out.
	 *
	 * @return list<int>
	 */
	public function rule_ids(): array {
		return array_keys( $this->by_rule );
	}

	/**
	 * Nothing left out.
	 *
	 * @return Excluded
	 */
	public static function none(): array {
		return array(
			'fields'  => array(),
			'names'   => array(),
			'members' => array(),
		);
	}

	/**
	 * Everything any of `$sets` leaves out, as one.
	 *
	 * @param Excluded ...$sets
	 * @return Excluded
	 */
	public static function merge( array ...$sets ): array {
		$merged = self::none();
		foreach ( $sets as $set ) {
			$merged['fields'] = array_merge( $merged['fields'], $set['fields'] );
			$merged['names']  = array_merge( $merged['names'], $set['names'] );
			foreach ( $set['members'] as $collection => $members ) {
				$merged['members'][ $collection ] = array_merge( $merged['members'][ $collection ] ?? array(), $members );
			}
		}

		return $merged;
	}

	private function slot( int $id ): void {
		if ( ! isset( $this->by_rule[ $id ] ) ) {
			$this->by_rule[ $id ] = self::none();
		}
	}
}
