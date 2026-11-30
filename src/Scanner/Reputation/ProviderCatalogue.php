<?php
namespace Durabl\Plugin\Scanner\Reputation;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\ScannerConnection;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The providers the Domain Reputation and Server IP Reputation cards name when
 * the shown run has no result of its own, so a site that has not run a scan
 * yet sees who its domain and server IP are checked against instead of an
 * empty card.
 *
 * The panel owns the list — its blocklist registry and blacklist-sync rows for
 * the domain, its enabled DNSBLs and active feeds for the IP — and names it
 * without running either check (`GET /plugin/v1/reputation-providers`). The
 * route is public and asked **without credentials**, so an installation that has
 * never connected sees the list too: the cards are what invites it to run its
 * first scan. The answer is the same for every caller — the domain providers a
 * free plan does not cover come back `locked`, as `/domain-reputation` reports
 * them to a free installation — and the `domain_reputation` capability lifts
 * every padlock here ({@see self::for_plan()}), since an installation holding it
 * is checked against all of them.
 *
 * The scan page polls the reputation read every two seconds while a scan runs,
 * so the answer is cached network-wide ({@see self::TRANSIENT}, one list per
 * installation). The plan is applied on read, never cached, so a capability
 * change moves the padlocks at once. A failed read is cached for the same
 * {@see self::TTL}, so an unreachable panel is asked once per window and not on
 * every poll, and a list the panel answered only in part is replaced as soon.
 */
class ProviderCatalogue {

	/** Site transient holding `{catalogue}`, as the panel named it. */
	const TRANSIENT = DURABL_PREFIX . 'reputation_providers';

	/** How long a listing, or a failed read, is reused before the panel is asked again. */
	const TTL = 5 * MINUTE_IN_SECONDS;

	/** @var ScannerConnection */
	private $connection;

	public function __construct( ScannerConnection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * The catalogue for this installation's plan, or null when the panel could
	 * not name it.
	 *
	 * @return array{spamvertising:array<int,array{id:string,name:string,locked:bool}>,spam_check:array<int,array{id:string,name:string}>}|null
	 */
	public function get(): ?array {
		$cached    = get_site_transient( self::TRANSIENT );
		$catalogue = null;
		$hit       = false;
		if ( is_array( $cached ) && array_key_exists( 'catalogue', $cached ) ) {
			if ( null === $cached['catalogue'] ) {
				// A failed read, cached as such.
				$hit = true;
			} elseif ( is_array( $cached['catalogue'] ) ) {
				$catalogue = self::stored( $cached['catalogue'] );
				$hit       = null !== $catalogue;
			}
		}

		// Anything else is not what this method stores, and is read as a miss.
		if ( ! $hit ) {
			$catalogue = $this->fetch();
			set_site_transient(
				self::TRANSIENT,
				array( 'catalogue' => $catalogue ),
				self::TTL
			);
		}

		return null === $catalogue ? null : self::for_plan( $catalogue, AccessGate::feature( FeaturesState::DOMAIN_REPUTATION ) );
	}

	/**
	 * A cached catalogue in the shape fetch() builds, or null when it is not one.
	 *
	 * @param array<mixed> $catalogue
	 * @return array{spamvertising:array<int,array{id:string,name:string,locked:bool}>,spam_check:array<int,array{id:string,name:string}>}|null
	 */
	private static function stored( array $catalogue ): ?array {
		if ( ! isset( $catalogue['spamvertising'], $catalogue['spam_check'] )
			|| ! is_array( $catalogue['spamvertising'] ) || ! is_array( $catalogue['spam_check'] ) ) {
			return null;
		}

		$domain = array();
		foreach ( $catalogue['spamvertising'] as $provider ) {
			if ( ! is_array( $provider ) || ! isset( $provider['id'], $provider['name'], $provider['locked'] )
				|| ! is_string( $provider['id'] ) || ! is_string( $provider['name'] ) || ! is_bool( $provider['locked'] ) ) {
				return null;
			}
			$domain[] = array(
				'id'     => $provider['id'],
				'name'   => $provider['name'],
				'locked' => $provider['locked'],
			);
		}

		$ip = array();
		foreach ( $catalogue['spam_check'] as $provider ) {
			if ( ! is_array( $provider ) || ! isset( $provider['id'], $provider['name'] )
				|| ! is_string( $provider['id'] ) || ! is_string( $provider['name'] ) ) {
				return null;
			}
			$ip[] = array(
				'id'   => $provider['id'],
				'name' => $provider['name'],
			);
		}

		return array(
			'spamvertising' => $domain,
			'spam_check'    => $ip,
		);
	}

	/**
	 * The catalogue as this plan sees it: the `domain_reputation` capability
	 * covers every domain provider, so none of them stays locked.
	 *
	 * @param array{spamvertising:array<int,array{id:string,name:string,locked:bool}>,spam_check:array<int,array{id:string,name:string}>} $catalogue
	 * @return array{spamvertising:array<int,array{id:string,name:string,locked:bool}>,spam_check:array<int,array{id:string,name:string}>}
	 */
	private static function for_plan( array $catalogue, bool $covered ): array {
		if ( ! $covered ) {
			return $catalogue;
		}
		foreach ( $catalogue['spamvertising'] as $index => $provider ) {
			$catalogue['spamvertising'][ $index ]['locked'] = false;
		}
		return $catalogue;
	}

	/**
	 * Read and shape-check the panel's answer.
	 *
	 * @return array{spamvertising:array<int,array{id:string,name:string,locked:bool}>,spam_check:array<int,array{id:string,name:string}>}|null
	 */
	private function fetch(): ?array {
		try {
			$resource = $this->connection->reputation_providers();
		} catch ( ApiException $e ) {
			Logger::log_warning(
				'Reputation providers could not be listed',
				array(
					'status' => $e->status,
					'error'  => $e->getMessage(),
				)
			);
			return null;
		}

		$domain = array();
		foreach ( self::rows( $resource['domain'] ?? null ) as $row ) {
			$domain[] = array(
				'id'     => $row['id'],
				'name'   => $row['name'],
				'locked' => $row['locked'],
			);
		}

		$ip = array();
		foreach ( self::rows( $resource['ip'] ?? null ) as $row ) {
			$ip[] = array(
				'id'   => $row['id'],
				'name' => $row['name'],
			);
		}

		return array(
			'spamvertising' => $domain,
			'spam_check'    => $ip,
		);
	}

	/**
	 * Keep the well-formed `{name, locked?}` entries of one list, once per id.
	 *
	 * The panel's own `id` is not read: nothing here or in the cards keys on it,
	 * and its forms (`feed_<row id>`, `blacklist_sync_g_<slug>`) are the panel's
	 * internals. The id is the name in snake_case ({@see self::snake_case()}),
	 * which is also what collapses two entries that would show the same name.
	 *
	 * @param mixed $raw
	 * @return array<int,array{id:string,name:string,locked:bool}>
	 */
	private static function rows( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out  = array();
		$seen = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$name = isset( $entry['name'] ) && is_string( $entry['name'] ) ? trim( $entry['name'] ) : '';
			$id   = self::snake_case( $name );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = array(
				'id'     => $id,
				'name'   => $name,
				'locked' => true === ( $entry['locked'] ?? false ),
			);
		}
		return $out;
	}

	/**
	 * A provider name as a snake_case id: its ASCII words, lowercased and joined
	 * with `_` (`Spamhaus ZEN` → `spamhaus_zen`). Empty when the name holds no
	 * ASCII letter or digit, which drops the entry.
	 */
	private static function snake_case( string $name ): string {
		$words = preg_split( '/[^A-Za-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $words ) ? strtolower( implode( '_', $words ) ) : '';
	}
}
