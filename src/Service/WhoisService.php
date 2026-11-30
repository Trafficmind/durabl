<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Client\RdapClient;
use Durabl\Plugin\Tools\Ip\AsnResolver;
use Durabl\Plugin\Tools\Whois\RdapMapper;
use Durabl\Plugin\Tools\Whois\WhoisQuery;
use Durabl\Plugin\Tools\Whois\WhoisRecord;

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Whois Lookup: the public registry record of an IP address or a domain.
 *
 * A connected installation asks the panel, which reads the registries over port
 * 43 and RDAP and caches the record. When the panel cannot answer — or there is
 * no panel to ask — the query is looked up here over RDAP and the answer kept
 * for a day. Which panel answers are final and which fall back is the wire
 * contract in `contract/whois/record.json`; the query rules are its `query.json`.
 */
class WhoisService {

	public const SOURCE_PANEL = 'panel';
	public const SOURCE_LOCAL = 'local';

	/** Site transient holding a local lookup's outcome, per query. */
	public const CACHE_TRANSIENT = 'durabl_whois_';

	/** A record changes rarely; a domain can be registered at any time. */
	private const RECORD_TTL    = DAY_IN_SECONDS;
	private const NOT_FOUND_TTL = HOUR_IN_SECONDS;

	/** The panel statuses that are an answer rather than a reason to look the query up here. */
	private const FINAL_STATUSES = array( 400, 404, 422 );

	/**
	 * The error type of the 404 that is an answer. A 404 of any other type is a route
	 * the panel does not serve — an older panel, a routing fault — and falls back.
	 */
	public const NOT_FOUND_TYPE = 'whois_not_found';

	/** @var PlatformConnection */
	private $platform;

	/** @var RdapClient */
	private $rdap;

	/** @var PublicSuffixListService */
	private $suffixes;

	public function __construct( PlatformConnection $platform, RdapClient $rdap, PublicSuffixListService $suffixes ) {
		$this->platform = $platform;
		$this->rdap     = $rdap;
		$this->suffixes = $suffixes;
	}

	/**
	 * Whether a panel answer with this status sends the lookup to RDAP here: any but
	 * an invalid or reserved query and a missing record, the last told apart by its
	 * error type. 0 is a transport failure.
	 */
	public static function falls_back( int $status, ?string $type = null ): bool {
		if ( 404 === $status ) {
			return self::NOT_FOUND_TYPE !== $type;
		}
		return ! in_array( $status, self::FINAL_STATUSES, true );
	}

	/**
	 * The record, with `source` saying who looked it up.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function lookup( string $input ) {
		// The ICANN section only: a registry holds `github.io`, never a name under it.
		$query = WhoisQuery::normalize( $input, $this->suffixes->icann() );
		if ( WhoisQuery::REFUSED_INVALID === $query ) {
			return self::invalid();
		}
		if ( WhoisQuery::REFUSED_RESERVED === $query ) {
			return self::reserved();
		}

		if ( $this->platform->has_credentials() ) {
			try {
				$record           = $this->platform->whois( $query->value );
				$record['source'] = self::SOURCE_PANEL;
				return $record;
			} catch ( ApiException $e ) {
				if ( self::falls_back( $e->status, $e->type ) ) {
					return $this->lookup_locally( $query );
				}
				if ( 400 === $e->status ) {
					return self::invalid();
				}
				if ( 422 === $e->status ) {
					return self::reserved();
				}
				return self::not_found();
			}
		}

		return $this->lookup_locally( $query );
	}

	/**
	 * Look the query up over RDAP from this server, through a day's cache.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	private function lookup_locally( WhoisQuery $query ) {
		$key    = self::CACHE_TRANSIENT . md5( $query->value );
		$cached = get_site_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( RdapClient::OUTCOME_NOT_FOUND === $cached ) {
			return self::not_found();
		}

		$answer = $this->rdap->lookup( $query );
		if ( RdapClient::OUTCOME_NOT_FOUND === $answer['outcome'] ) {
			set_site_transient( $key, RdapClient::OUTCOME_NOT_FOUND, self::NOT_FOUND_TTL );
			return self::not_found();
		}
		if ( RdapClient::OUTCOME_NO_SERVER === $answer['outcome'] ) {
			// Many country-code registries run no RDAP; a retry cannot change that.
			return ApiError::unprocessable(
				'whois_no_rdap',
				__( 'The registry for this domain offers no lookup this server can make on its own. A site connected to Trafficmind looks it up through the platform.', 'durabl' )
			);
		}
		if ( RdapClient::OUTCOME_FOUND !== $answer['outcome'] ) {
			return ApiError::external_unavailable(
				'whois_unavailable',
				__( 'The registries did not answer. Try again in a minute.', 'durabl' )
			);
		}

		$values = RdapMapper::map( $query->kind, $answer['doc'] );
		if ( WhoisQuery::KIND_IP === $query->kind ) {
			// The local ASN database stands in for the announcing AS, which RDAP does not carry.
			$asn = AsnResolver::asn_for( $query->value );
			if ( $asn['asn'] > 0 ) {
				$values->set( 'asn', 'AS' . $asn['asn'] );
			}
		}

		$record = array(
			'query'      => $query->value,
			'kind'       => $query->kind,
			'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'protocol'   => WhoisRecord::PROTOCOL_RDAP,
			'sections'   => $values->sections( $query->kind ),
			'raw'        => WhoisRecord::raw( RdapMapper::raw( $answer['doc'] ) ),
			'source'     => self::SOURCE_LOCAL,
		);
		set_site_transient( $key, $record, self::RECORD_TTL );
		return $record;
	}

	private static function invalid(): \WP_Error {
		return ApiError::validation( 'whois_invalid_query', __( 'Enter an IP address or a domain name', 'durabl' ) );
	}

	private static function reserved(): \WP_Error {
		return ApiError::unprocessable(
			'whois_reserved_query',
			__( 'No public registry holds a record for this address or domain', 'durabl' )
		);
	}

	private static function not_found(): \WP_Error {
		return ApiError::not_found( 'whois_not_found', __( 'No registry holds a record for this address or domain', 'durabl' ) );
	}
}
