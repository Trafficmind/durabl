<?php

namespace Durabl\Plugin\Compat;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron functions newer than WordPress 4.7.
 *
 * Each method calls core's function where it exists and otherwise runs core's own
 * body, copied from the release named in its docblock as WordPress 6.8 has it and
 * changed only where it reaches for something older releases lack.
 */
final class Cron {

	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's bodies fire core's own hooks.
	// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- core's bodies read $_SERVER exactly as core does.
	// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- core keys a cron event by md5( serialize( $args ) ).

	/**
	 * WordPress 4.8's wp_doing_cron(), as in 6.8.
	 *
	 * @return bool Whether the current request is a WordPress cron request.
	 */
	public static function doing_cron() {
		if ( function_exists( 'wp_doing_cron' ) ) {
			return wp_doing_cron();
		}

		/** This filter is documented in wp-includes/load.php (WordPress 4.8+). */
		return apply_filters( 'wp_doing_cron', defined( 'DOING_CRON' ) && DOING_CRON ); // @phpstan-ignore phpstanWP.wpConstant.fetch (this is the fallback of wp_doing_cron() itself.)
	}

	/**
	 * WordPress 4.9's wp_unschedule_hook(), as in 6.8.
	 *
	 * Changed: before 5.1 `_set_cron_array()` takes no `$wp_error` and returns nothing,
	 * so the write is taken as done and the count of events unscheduled is returned —
	 * the success answer 5.1+ gives. Core's 4.9 and 5.0 return nothing at all.
	 *
	 * @param string $hook     Action hook whose events to unschedule.
	 * @param bool   $wp_error Whether to return a WP_Error on failure.
	 * @return int|false|WP_Error|null The number of events unscheduled (0 when there were none),
	 *                                 or false/WP_Error when a `pre_unschedule_hook` callback refused.
	 */
	// @phpstan-ignore return.unusedType (the null is core's own answer on WordPress 4.9 and 5.0; the stubs describe a current release.)
	public static function unschedule_hook( $hook, $wp_error = false ) {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			return wp_unschedule_hook( ...func_get_args() );
		}

		/** This filter is documented in wp-includes/cron.php (WordPress 5.1+). */
		$pre = apply_filters( 'pre_unschedule_hook', null, $hook, $wp_error );

		if ( null !== $pre ) {
			if ( $wp_error && false === $pre ) {
				return new WP_Error(
					'pre_unschedule_hook_false',
					__( 'A plugin prevented the hook from being cleared.', 'durabl' )
				);
			}

			if ( ! $wp_error && is_wp_error( $pre ) ) {
				return false;
			}

			return $pre;
		}

		$crons = _get_cron_array();
		if ( empty( $crons ) ) {
			return 0;
		}

		$results = array();

		foreach ( $crons as $timestamp => $args ) {
			if ( ! empty( $crons[ $timestamp ][ $hook ] ) ) {
				$results[] = count( $crons[ $timestamp ][ $hook ] );
			}

			unset( $crons[ $timestamp ][ $hook ] );

			if ( empty( $crons[ $timestamp ] ) ) {
				unset( $crons[ $timestamp ] );
			}
		}

		/*
		 * If the results are empty (zero events to unschedule), no attempt
		 * to update the cron array is required.
		 */
		if ( empty( $results ) ) {
			return 0;
		}

		_set_cron_array( $crons );

		return array_sum( $results );
	}

	/**
	 * WordPress 5.1's wp_get_scheduled_event(), as in 6.8.
	 *
	 * @param string       $hook      Action hook of the event.
	 * @param array<mixed> $args      The event's arguments.
	 * @param int|null     $timestamp The event's time; null for the next one.
	 * @return object|false The event, or false if there is none.
	 */
	public static function get_scheduled_event( $hook, $args = array(), $timestamp = null ) {
		if ( function_exists( 'wp_get_scheduled_event' ) ) {
			return wp_get_scheduled_event( ...func_get_args() );
		}

		/** This filter is documented in wp-includes/cron.php (WordPress 5.1+). */
		$pre = apply_filters( 'pre_get_scheduled_event', null, $hook, $args, $timestamp );

		if ( null !== $pre ) {
			return $pre;
		}

		if ( null !== $timestamp && ! is_numeric( $timestamp ) ) {
			return false;
		}

		$crons = _get_cron_array();
		if ( empty( $crons ) ) {
			return false;
		}

		$key = md5( serialize( $args ) );

		if ( ! (bool) $timestamp ) {
			// Get next event.
			$next = false;
			foreach ( $crons as $timestamp => $cron ) {
				if ( isset( $cron[ $hook ][ $key ] ) ) {
					$next = $timestamp;
					break;
				}
			}

			if ( false === $next || 0 === $next ) {
				return false;
			}

			$timestamp = $next;
		} elseif ( ! isset( $crons[ $timestamp ][ $hook ][ $key ] ) ) {
			return false;
		}

		$event = (object) array(
			'hook'      => $hook,
			'timestamp' => $timestamp,
			'schedule'  => $crons[ $timestamp ][ $hook ][ $key ]['schedule'],
			'args'      => $args,
		);

		if ( isset( $crons[ $timestamp ][ $hook ][ $key ]['interval'] ) ) {
			$event->interval = $crons[ $timestamp ][ $hook ][ $key ]['interval'];
		}

		return $event;
	}

	/**
	 * WordPress 5.1's wp_get_ready_cron_jobs(), as in 6.8.
	 *
	 * One change: `_get_cron_array()` answers false on WordPress before 5.7 when
	 * nothing is booked, which this reads as no event due.
	 *
	 * @return array<int, array<string, mixed>> Due events, keyed by timestamp.
	 */
	public static function get_ready_cron_jobs() {
		if ( function_exists( 'wp_get_ready_cron_jobs' ) ) {
			return wp_get_ready_cron_jobs();
		}

		/** This filter is documented in wp-includes/cron.php (WordPress 5.1+). */
		$pre = apply_filters( 'pre_get_ready_cron_jobs', null );

		if ( null !== $pre ) {
			return $pre;
		}

		$crons = _get_cron_array();
		if ( ! is_array( $crons ) ) {
			return array();
		}

		$gmt_time = microtime( true );
		$results  = array();

		foreach ( $crons as $timestamp => $cronhooks ) {
			if ( $timestamp > $gmt_time ) {
				break;
			}

			$results[ $timestamp ] = $cronhooks;
		}

		return $results;
	}

	/**
	 * WordPress 5.7's _wp_cron(), as in 6.8: spawns WP-Cron if an event is due.
	 *
	 * Before 5.7 that body was wp_cron() itself, hooked to `init`; the plugin
	 * calls it directly from a request it is about to end (Waf\OriginLock).
	 *
	 * @return int|false Number of spawned events, or false if a spawn failed.
	 */
	public static function spawn_due_events() {
		if ( function_exists( '_wp_cron' ) ) {
			return _wp_cron();
		}

		// Prevent infinite loops caused by lack of wp-cron.php.
		if ( Str::contains( $_SERVER['REQUEST_URI'], '/wp-cron.php' )
			|| ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON )
		) {
			return 0;
		}

		$crons = self::get_ready_cron_jobs();
		if ( empty( $crons ) ) {
			return 0;
		}

		$gmt_time = microtime( true );
		$keys     = array_keys( $crons );
		if ( isset( $keys[0] ) && $keys[0] > $gmt_time ) {
			return 0;
		}

		$schedules = wp_get_schedules();
		$results   = array();

		foreach ( $crons as $timestamp => $cronhooks ) {
			if ( $timestamp > $gmt_time ) {
				break;
			}

			foreach ( (array) $cronhooks as $hook => $args ) {
				if ( isset( $schedules[ $hook ]['callback'] )
					&& ! (bool) call_user_func( $schedules[ $hook ]['callback'] )
				) {
					continue;
				}

				$results[] = spawn_cron( $gmt_time );
				break 2;
			}
		}

		if ( in_array( false, $results, true ) ) {
			return false;
		}

		return count( $results );
	}

	// phpcs:enable
}
