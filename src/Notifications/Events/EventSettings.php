<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Notifications\Events\Firewall\FirewallWatch;

defined( 'ABSPATH' ) || exit;

/**
 * What an administrator chose for each notification event: a master switch per group, a
 * switch per event and the event's parameters.
 *
 * One option, `durabl_notify_events`, network-scoped like the things the events report on
 * (one scan, one firewall, one set of accounts), autoload off — it is read when an event
 * fires or in the admin, never on an ordinary front-end request. The stored value is
 * always the full, normalized state; a missing or invalid part reads as its default from
 * {@see EventCatalogue}, so a catalogue that grows needs no migration.
 *
 * An event is *enabled* only while its group and its own switch are both on
 * ({@see self::is_enabled()}).
 *
 * Every write also rewrites {@see FirewallWatch}, the autoloaded request-path copy of the two
 * firewall events' switches: this option is not autoloaded, and a blocked request must not
 * pay a query to learn that nothing is switched on.
 */
final class EventSettings {

	public const OPTION = DURABL_PREFIX . 'notify_events';

	/**
	 * Every stored option of this family, for one-query cache priming.
	 *
	 * @return string[]
	 */
	public static function option_names(): array {
		return array( self::OPTION );
	}

	/**
	 * The state of a fresh install.
	 *
	 * @return array{groups:array<string,array{enabled:bool}>,events:array<string,array{enabled:bool,params:array<string,mixed>}>}
	 */
	public static function defaults(): array {
		return self::normalize( array() );
	}

	/**
	 * The stored state, complete and valid.
	 *
	 * @return array{groups:array<string,array{enabled:bool}>,events:array<string,array{enabled:bool,params:array<string,mixed>}>}
	 */
	public static function get(): array {
		NetworkOptions::prime_names( self::option_names() );

		return self::normalize( NetworkOptions::get( self::OPTION, array() ) );
	}

	/**
	 * Apply a partial change and store the result. Only what the input names changes:
	 * `groups[id]` is a bool or `{enabled}`, `events[id]` is `{enabled?, params?}` and its
	 * parameters merge over the stored ones. An id outside the catalogue is ignored.
	 *
	 * @param array<string,mixed> $changes
	 * @return array{groups:array<string,array{enabled:bool}>,events:array<string,array{enabled:bool,params:array<string,mixed>}>}
	 */
	public static function update( array $changes ): array {
		$state = self::get();

		foreach ( (array) ( $changes['groups'] ?? array() ) as $group => $change ) {
			if ( ! EventCatalogue::is_group( (string) $group ) ) {
				continue;
			}
			$enabled = is_array( $change ) ? ( $change['enabled'] ?? null ) : $change;
			if ( null !== $enabled ) {
				$state['groups'][ $group ]['enabled'] = (bool) $enabled;
			}
		}

		foreach ( (array) ( $changes['events'] ?? array() ) as $id => $change ) {
			if ( ! EventCatalogue::exists( (string) $id ) || ! is_array( $change ) ) {
				continue;
			}
			$entry = $state['events'][ $id ];
			if ( array_key_exists( 'enabled', $change ) ) {
				$entry['enabled'] = (bool) $change['enabled'];
			}
			if ( isset( $change['params'] ) && is_array( $change['params'] ) ) {
				$entry['params'] = EventCatalogue::normalize_params( (string) $id, $change['params'] + $entry['params'] );
			}
			$state['events'][ $id ] = $entry;
		}

		$state = self::normalize( $state );
		// autoload=false, like every option of this family.
		NetworkOptions::update( self::OPTION, $state, false );
		// The blocked-request events read their switches on the hot path from a small autoloaded copy.
		FirewallWatch::sync( $state );

		return $state;
	}

	public static function group_enabled( string $group ): bool {
		$state = self::get();

		return ! empty( $state['groups'][ $group ]['enabled'] );
	}

	/**
	 * Whether an event may be sent: its group and its own switch are both on. An id outside
	 * the catalogue never is.
	 */
	public static function is_enabled( string $id ): bool {
		if ( ! EventCatalogue::exists( $id ) ) {
			return false;
		}
		$state = self::get();

		return ! empty( $state['groups'][ EventCatalogue::group_of( $id ) ]['enabled'] )
			&& ! empty( $state['events'][ $id ]['enabled'] );
	}

	/**
	 * The event's parameters.
	 *
	 * @return array<string,mixed> Valid, with defaults for what is not stored.
	 */
	public static function params( string $id ): array {
		$state = self::get();

		return $state['events'][ $id ]['params'] ?? EventCatalogue::param_defaults( $id );
	}

	/**
	 * Reduce arbitrary stored input to the full valid state.
	 *
	 * @param mixed $stored
	 * @return array{groups:array<string,array{enabled:bool}>,events:array<string,array{enabled:bool,params:array<string,mixed>}>}
	 */
	private static function normalize( $stored ): array {
		$stored = is_array( $stored ) ? $stored : array();
		$groups = isset( $stored['groups'] ) && is_array( $stored['groups'] ) ? $stored['groups'] : array();
		$events = isset( $stored['events'] ) && is_array( $stored['events'] ) ? $stored['events'] : array();

		$state = array(
			'groups' => array(),
			'events' => array(),
		);

		foreach ( EventCatalogue::GROUPS as $group ) {
			$enabled = isset( $groups[ $group ]['enabled'] )
				? (bool) $groups[ $group ]['enabled']
				: EventCatalogue::group_default_enabled( $group );

			$state['groups'][ $group ] = array( 'enabled' => $enabled );
		}

		foreach ( EventCatalogue::ids() as $id ) {
			$entry = isset( $events[ $id ] ) && is_array( $events[ $id ] ) ? $events[ $id ] : array();

			$state['events'][ $id ] = array(
				'enabled' => isset( $entry['enabled'] ) ? (bool) $entry['enabled'] : EventCatalogue::default_enabled( $id ),
				'params'  => EventCatalogue::normalize_params( $id, $entry['params'] ?? array() ),
			);
		}

		return $state;
	}
}
