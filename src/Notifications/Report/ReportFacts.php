<?php

namespace Durabl\Plugin\Notifications\Report;

defined( 'ABSPATH' ) || exit;

/**
 * The value conventions of a report's facts, the `data` the platform receives
 * (`email-report-contract.md`): times as RFC 3339 UTC strings, comparisons as
 * `{current, previous}`, and the way back to a timestamp for the local document.
 */
final class ReportFacts {

	/** RFC 3339 in UTC, as the contract writes a time. */
	private const TIME_FORMAT = 'Y-m-d\TH:i:s\Z';

	/** The role slug and version patterns of the event contract (contract/plugin-notification/). */
	private const ROLE_PATTERN    = '/^[a-z0-9_-]+$/';
	private const VERSION_PATTERN = '/^[0-9]+(?:\.[0-9]+){0,3}(?:[-+][0-9A-Za-z.-]+)?$/';

	/** The role slug of a role whose own slug has no character the contract accepts. */
	public const FALLBACK_ROLE = 'user';

	/** Durabl's own version as the contract accepts it (`site.plugin_updated`): X.Y.Z with an optional alpha, beta or rc number. */
	public const DURABL_VERSION_PATTERN = '/^[0-9]+\.[0-9]+\.[0-9]+(?:-(?:alpha|beta|rc)\.?[0-9]+)?$/';

	/**
	 * A time: "2026-11-17T06:09:00Z". A timestamp under 0 is written as 0.
	 */
	public static function time( int $timestamp ): string {
		return gmdate( self::TIME_FORMAT, max( 0, $timestamp ) );
	}

	/**
	 * An event's UTC mysql timestamp ("2026-11-17 06:09:00") as a time of the facts.
	 *
	 * @param mixed $mysql
	 */
	public static function from_mysql( $mysql ): string {
		$timestamp = is_string( $mysql ) && '' !== $mysql ? strtotime( $mysql . ' UTC' ) : false;

		return self::time( false === $timestamp ? 0 : $timestamp );
	}

	/**
	 * A time that may be unknown: null for a timestamp of 0 or less.
	 */
	public static function optional_time( int $timestamp ): ?string {
		return $timestamp > 0 ? self::time( $timestamp ) : null;
	}

	/**
	 * A time of the facts or of the event contract as a timestamp, 0 for null, an
	 * unparsable value or the epoch. A mysql timestamp is read as UTC, whatever PHP's
	 * default time zone.
	 *
	 * @param mixed $time
	 */
	public static function timestamp( $time ): int {
		if ( ! is_string( $time ) || '' === $time ) {
			return 0;
		}

		$timestamp = strtotime( 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $time ) ? $time . ' UTC' : $time );

		return false === $timestamp ? 0 : max( 0, $timestamp );
	}

	/**
	 * A time as the event contract carries it: a UTC mysql timestamp ("2026-11-17 06:09:00").
	 * {@see self::timestamp()} reads it back (as UTC).
	 */
	public static function mysql( int $timestamp ): string {
		return gmdate( 'Y-m-d H:i:s', max( 0, $timestamp ) );
	}

	/**
	 * A role slug in the form the event contract accepts: one or more lower-case letters, digits,
	 * "_" and "-", at most 64 characters. A slug in any other form is reduced to those characters,
	 * so the platform does not refuse the whole event over it, and a slug left without a letter or digit (a
	 * slug written entirely in another script) becomes {@see self::FALLBACK_ROLE}: the contract
	 * requires a role, and an empty one would leave a gap in the subject.
	 */
	public static function role_slug( string $role ): string {
		if ( 1 !== preg_match( self::ROLE_PATTERN, $role ) ) {
			$role = (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $role ) );
		}
		$role = (string) substr( $role, 0, 64 );

		return '' === trim( $role, '_-' ) ? self::FALLBACK_ROLE : $role;
	}

	/**
	 * A version in the form the event contract accepts ("6.7.1", "6.8-RC1"), '' for any
	 * other: a third-party plugin may write "v1.2" or "2.0 beta", and the platform refuses
	 * the whole event over a malformed version. The caller leaves an empty one out.
	 */
	public static function version( string $version ): string {
		$version = trim( $version );

		return strlen( $version ) <= 50 && 1 === preg_match( self::VERSION_PATTERN, $version ) ? $version : '';
	}

	/**
	 * Durabl's own version in the form the contract accepts for it ({@see self::DURABL_VERSION_PATTERN}),
	 * '' when it has none.
	 *
	 * The supported model: a `+build` suffix is dropped; what is left is kept when it matches the
	 * pattern ("1.4.0", "1.4.0-beta2", "1.4.0-rc.1"); otherwise the leading X.Y.Z alone is sent
	 * ("1.4.0-dev" and "1.4.0-RC1" become "1.4.0"); a version without a leading X.Y.Z has no
	 * accepted form. A third-party component's version keeps the looser {@see self::version()}.
	 */
	public static function durabl_version( string $version ): string {
		$version = explode( '+', trim( $version ), 2 )[0];
		if ( 1 === preg_match( self::DURABL_VERSION_PATTERN, $version ) ) {
			return $version;
		}

		return 1 === preg_match( '/^[0-9]+\.[0-9]+\.[0-9]+(?![0-9])/', $version, $release ) ? $release[0] : '';
	}

	/**
	 * A figure and its previous-period value as the event contract carries them:
	 * `{ current, previous }`, `previous` left out when there is nothing to compare with
	 * (the contract has no null), including a period past its source's retention
	 * ({@see ReportRetention}).
	 *
	 * @return array{current:int,previous?:int}
	 */
	public static function wire_comparison( int $current, ?int $previous ): array {
		return null === $previous ? array( 'current' => $current ) : array(
			'current'  => $current,
			'previous' => $previous,
		);
	}

	/**
	 * A figure and the same figure for the previous period; a null previous figure
	 * means there is nothing to compare with.
	 *
	 * @return array{current:int|null, previous:int|null}
	 */
	public static function comparison( ?int $current, ?int $previous ): array {
		return array(
			'current'  => $current,
			'previous' => $previous,
		);
	}

	/**
	 * The rows of one list of the facts; anything that is not a row is left out.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows( array $facts, string $key ): array {
		return is_array( $facts[ $key ] ?? null ) ? array_values( array_filter( $facts[ $key ], 'is_array' ) ) : array();
	}

	/**
	 * A KPI figure of the template: the current value, and its change against the previous period when both are known.
	 *
	 * @param mixed $comparison
	 * @return array<string,int|string>
	 */
	public static function template_figure( $comparison ): array {
		if ( ! is_array( $comparison ) || ! isset( $comparison['current'] ) ) {
			return array();
		}
		$figure = array( 'value' => (int) $comparison['current'] );
		if ( isset( $comparison['previous'] ) ) {
			list( $change, $trend ) = ReportFormat::change( (int) $comparison['current'], (int) $comparison['previous'] );
			if ( '' !== $change ) {
				$figure['change'] = (int) preg_replace( '/\D/', '', $change );
				$figure['trend']  = $trend;
			}
		}

		return $figure;
	}
}
