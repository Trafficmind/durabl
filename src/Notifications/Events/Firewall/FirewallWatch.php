<?php

namespace Durabl\Plugin\Notifications\Events\Firewall;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Notifications\Events\EventCatalogue;

defined( 'ABSPATH' ) || exit;

/**
 * The request path's copy of what the two blocked-request events need to know:
 * whether `firewall.attack_threshold` and `firewall.ip_blocked` are on, and the attack
 * threshold's two numbers.
 *
 * **Why a second copy.** {@see \Durabl\Plugin\Notifications\Events\EventSettings} is one
 * non-autoloaded option holding every event, read when an event fires or in the admin. A
 * blocked request runs on the hot path, where a query of its own per block is what an attack
 * would turn into a load. This option is small, **autoloaded and primed**
 * ({@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::prime_keys()}), so reading it costs
 * no query: a blocked request asks it before it counts anything, and a request that is not
 * blocked never asks.
 *
 * **One writer.** `EventSettings::update()` rewrites it from the state it just stored
 * ({@see self::sync()}); nothing else stores it. A missing value reads as the catalogue's
 * defaults ({@see self::defaults()}), so an installation that never saved the notification
 * settings behaves as the defaults say, and Reset Durabl settings purges it with the events.
 * The `on` flags are the *effective* switches — the group's master switch and the event's own.
 */
final class FirewallWatch {

	public const OPTION = DURABL_PREFIX . 'notify_firewall_watch';

	/**
	 * Read once per request: the hot path asks per blocked request, and a request that is
	 * blocked more than once (a layer chain) must not read it twice.
	 *
	 * @var array{attack:array{on:bool,attacks:int,minutes:int},ip:array{on:bool}}|null
	 */
	private static $memo;

	/**
	 * What the catalogue says before anything is saved. Computed from the catalogue's own
	 * constants, never from `EventSettings::defaults()`, which normalizes every event.
	 *
	 * @return array{attack:array{on:bool,attacks:int,minutes:int},ip:array{on:bool}}
	 */
	public static function defaults(): array {
		$group  = EventCatalogue::group_default_enabled( EventCatalogue::GROUP_FIREWALL );
		$params = EventCatalogue::param_defaults( EventCatalogue::FIREWALL_ATTACK_LIMIT );

		return array(
			'attack' => array(
				'on'      => $group && EventCatalogue::default_enabled( EventCatalogue::FIREWALL_ATTACK_LIMIT ),
				'attacks' => (int) ( $params['attacks'] ?? EventCatalogue::ATTACKS_MIN ),
				'minutes' => (int) ( $params['minutes'] ?? EventCatalogue::MINUTES_MIN ),
			),
			'ip'     => array(
				'on' => $group && EventCatalogue::default_enabled( EventCatalogue::FIREWALL_IP_BLOCKED ),
			),
		);
	}

	/**
	 * The mirror as stored, repaired against the defaults. No query on a primed option.
	 *
	 * @return array{attack:array{on:bool,attacks:int,minutes:int},ip:array{on:bool}}
	 */
	public static function read(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		$stored = NetworkOptions::get( self::OPTION, null );

		self::$memo = is_array( $stored ) ? self::normalize( $stored ) : self::defaults();

		return self::$memo;
	}

	/**
	 * Whether either event is on: the single question a blocked request asks first.
	 */
	public static function any_on(): bool {
		$watch = self::read();

		return $watch['attack']['on'] || $watch['ip']['on'];
	}

	/**
	 * Rewrite the mirror from the full state `EventSettings` just stored.
	 *
	 * @param array{groups:array<string,array{enabled:bool}>,events:array<string,array{enabled:bool,params:array<string,mixed>}>} $state
	 */
	public static function sync( array $state ): void {
		$group  = ! empty( $state['groups'][ EventCatalogue::GROUP_FIREWALL ]['enabled'] );
		$attack = $state['events'][ EventCatalogue::FIREWALL_ATTACK_LIMIT ] ?? array();
		$ip     = $state['events'][ EventCatalogue::FIREWALL_IP_BLOCKED ] ?? array();
		$params = isset( $attack['params'] ) && is_array( $attack['params'] ) ? $attack['params'] : array();

		$value = self::normalize(
			array(
				'attack' => array(
					'on'      => $group && ! empty( $attack['enabled'] ),
					'attacks' => $params['attacks'] ?? null,
					'minutes' => $params['minutes'] ?? null,
				),
				'ip'     => array(
					'on' => $group && ! empty( $ip['enabled'] ),
				),
			)
		);

		// Autoload on: read per blocked request, through the primed network option.
		NetworkOptions::update( self::OPTION, $value, true );
		self::$memo = null;
	}

	/**
	 * Forget the request's copy (tests, and a writer that changed the option in this request).
	 */
	public static function forget(): void {
		self::$memo = null;
	}

	/**
	 * A stored value repaired to the valid shape, with defaults for what is missing.
	 *
	 * @param array<string,mixed> $stored
	 * @return array{attack:array{on:bool,attacks:int,minutes:int},ip:array{on:bool}}
	 */
	private static function normalize( array $stored ): array {
		$defaults = self::defaults();
		$attack   = isset( $stored['attack'] ) && is_array( $stored['attack'] ) ? $stored['attack'] : array();
		$ip       = isset( $stored['ip'] ) && is_array( $stored['ip'] ) ? $stored['ip'] : array();

		$attacks = isset( $attack['attacks'] ) && is_numeric( $attack['attacks'] ) ? (int) $attack['attacks'] : $defaults['attack']['attacks'];
		$minutes = isset( $attack['minutes'] ) && is_numeric( $attack['minutes'] ) ? (int) $attack['minutes'] : $defaults['attack']['minutes'];

		return array(
			'attack' => array(
				'on'      => isset( $attack['on'] ) ? (bool) $attack['on'] : $defaults['attack']['on'],
				'attacks' => max( EventCatalogue::ATTACKS_MIN, min( EventCatalogue::ATTACKS_MAX, $attacks ) ),
				'minutes' => max( EventCatalogue::MINUTES_MIN, min( EventCatalogue::MINUTES_MAX, $minutes ) ),
			),
			'ip'     => array(
				'on' => isset( $ip['on'] ) ? (bool) $ip['on'] : $defaults['ip']['on'],
			),
		);
	}
}
