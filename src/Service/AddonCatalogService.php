<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\LicenseConnection;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The panel's add-on catalog, as the upgrade offers name it.
 *
 * Which add-on grants which capability is the panel's decision
 * (`admin.PluginAddonCapabilities`): the plugin gates on capabilities alone
 * ({@see FeaturesState}) and learns the add-on behind a locked screen from this
 * catalog, so moving a feature between add-ons needs no plugin release. The
 * plugin therefore holds no add-on names, prices or mapping of its own; without
 * the catalog an offer falls back to a generic upgrade.
 *
 * Cached network-wide in a site transient: the catalog is the account's, every
 * blog of the network shows the same offers, and a locked screen must not cost a
 * panel round trip per render. A failed read is cached briefly as an empty list
 * so an unreachable panel is not asked on every page.
 */
class AddonCatalogService {

	/** Network-wide cache of the catalog. */
	public const TRANSIENT = DURABL_PREFIX . 'addon_catalog';

	/** How long a catalog read is kept. */
	public const TTL = 12 * HOUR_IN_SECONDS;

	/** How long a failed read is kept, so an unreachable panel is not asked per page. */
	public const FAILURE_TTL = 10 * MINUTE_IN_SECONDS;

	/** Longest key or capability the catalog may carry. */
	private const MAX_KEY_LENGTH = 64;

	/** Longest name or description the catalog may carry, in characters. */
	private const MAX_TEXT_LENGTH = 500;

	/** @var LicenseConnection */
	private $connection;

	public function __construct( LicenseConnection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * The catalog, normalised. Empty when the installation is not connected or
	 * the panel could not be read.
	 *
	 * @return array<int, array{key: string, name: string, description: string, capabilities: string[], includes: string[], price: float, currency: string, billing_interval: string}>
	 */
	public function catalog(): array {
		if ( ! AccessGate::connected() ) {
			return array();
		}

		$cached = get_site_transient( self::TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		try {
			$catalog = self::normalize( $this->connection->addons() );
			set_site_transient( self::TRANSIENT, $catalog, self::TTL );
		} catch ( ApiException $e ) {
			Logger::log_warning(
				'AddonCatalog: could not read the add-on catalog.',
				array( 'status' => $e->status )
			);
			$catalog = array();
			set_site_transient( self::TRANSIENT, $catalog, self::FAILURE_TTL );
		}

		return $catalog;
	}

	/**
	 * Drop the cached catalog, so the next read asks the panel — after a purchase
	 * or a disconnect, when prices or the account changed.
	 */
	public static function forget(): void {
		delete_site_transient( self::TRANSIENT );
	}

	/**
	 * Keep only well-formed entries, and only the capabilities this build knows:
	 * a capability the plugin cannot gate on unlocks nothing here, so offering it
	 * would sell a screen that stays locked.
	 *
	 * @param array<int, mixed> $raw
	 * @return array<int, array{key: string, name: string, description: string, capabilities: string[], includes: string[], price: float, currency: string, billing_interval: string}>
	 */
	public static function normalize( array $raw ): array {
		$out = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$key = self::key( $entry['key'] ?? null );
			if ( '' === $key ) {
				continue;
			}

			$capabilities = array_values(
				array_intersect( self::keys( $entry['capabilities'] ?? array() ), FeaturesState::ALL )
			);
			if ( array() === $capabilities ) {
				continue;
			}

			$out[] = array(
				'key'              => $key,
				'name'             => self::text( $entry['name'] ?? '', $key ),
				'description'      => self::text( $entry['description'] ?? '', '' ),
				'capabilities'     => $capabilities,
				'includes'         => self::keys( $entry['includes'] ?? array() ),
				'price'            => is_numeric( $entry['price'] ?? null ) ? (float) $entry['price'] : 0.0,
				'currency'         => is_string( $entry['currency'] ?? null ) && 1 === preg_match( '/^[A-Z]{3}$/', $entry['currency'] ) ? $entry['currency'] : '',
				'billing_interval' => self::key( $entry['billing_interval'] ?? null ),
			);
		}

		return $out;
	}

	/**
	 * A key-shaped value (`edge_protection`, `cdn`, `month`), or '' when it is not one.
	 *
	 * @param mixed $value
	 */
	private static function key( $value ): string {
		return is_string( $value ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,' . ( self::MAX_KEY_LENGTH - 1 ) . '}$/', $value ) ? $value : '';
	}

	/**
	 * The key-shaped values of a list, deduplicated, in order.
	 *
	 * @param mixed $values
	 * @return string[]
	 */
	private static function keys( $values ): array {
		if ( ! is_array( $values ) ) {
			return array();
		}
		$out = array();
		foreach ( $values as $value ) {
			$key = self::key( $value );
			if ( '' !== $key && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Plain text, trimmed and bounded, or `$fallback` when nothing is left.
	 *
	 * @param mixed $value
	 */
	private static function text( $value, string $fallback ): string {
		if ( ! is_string( $value ) ) {
			return $fallback;
		}
		$text = trim( wp_strip_all_tags( $value ) );
		if ( '' === $text ) {
			return $fallback;
		}
		return mb_substr( $text, 0, self::MAX_TEXT_LENGTH, 'UTF-8' );
	}
}
