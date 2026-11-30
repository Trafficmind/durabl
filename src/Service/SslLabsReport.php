<?php

namespace Durabl\Plugin\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Reduces a finished SSL Labs v3 `Host` object to what the SSL/TLS screen shows.
 *
 * The raw answer runs to hundreds of kilobytes (handshake simulations, raw PEMs,
 * HTTP transactions); what is kept is the score, the protocols, the weak suites, the
 * served certificate and its chain, and one verdict per security check. Each check
 * is `true` (passed), `false` (failed) or `null` (SSL Labs could not tell), so the
 * screen never reports an inconclusive test as a pass.
 *
 * **The 0–100 score is computed here**, by the SSL Labs Server Rating Guide:
 * protocol support, key exchange and cipher strength each average their best and
 * worst case, and the total weighs them 30/30/40.
 */
final class SslLabsReport {

	private const PROTOCOL_SCORES = array(
		'SSL 2.0' => 0,
		'SSL 3.0' => 80,
		'TLS 1.0' => 90,
		'TLS 1.1' => 95,
		'TLS 1.2' => 100,
		'TLS 1.3' => 100,
	);

	private const LEGACY_PROTOCOLS = array( 'SSL 2.0', 'SSL 3.0', 'TLS 1.0', 'TLS 1.1' );

	/** CA/Browser Forum certificate policy identifiers. */
	private const POLICY_EV = '2.23.140.1.1';
	private const POLICY_OV = '2.23.140.1.2.2';
	private const POLICY_IV = '2.23.140.1.2.3';
	private const POLICY_DV = '2.23.140.1.2.1';

	/** `certChains[].issues` bits SSL Labs reports as informational, not as a chain problem. */
	private const CHAIN_UNUSED      = 1;
	private const CHAIN_ANCHOR_SENT = 16;

	/**
	 * The screen's report, from a finished assessment.
	 *
	 * @param array<string, mixed> $host SSL Labs `Host` object with `all=done` details.
	 * @return array<string, mixed>|null Null when no endpoint finished.
	 */
	public static function from_host( array $host ): ?array {
		$endpoint = self::ready_endpoint( $host );
		if ( null === $endpoint ) {
			return null;
		}

		$details   = isset( $endpoint['details'] ) && is_array( $endpoint['details'] ) ? $endpoint['details'] : array();
		$certs     = self::certs_by_id( $host );
		$protocols = self::protocols( $details );
		$names     = array_column( $protocols, 'name', 'id' );
		$suites    = self::suites( $details, $names );
		$chain     = self::chain( $details, $certs );
		$leaf      = null !== $chain['leaf_id'] && isset( $certs[ $chain['leaf_id'] ] ) ? $certs[ $chain['leaf_id'] ] : array();
		$checks    = self::checks( $details, $leaf, $protocols, $suites, $chain['trusted'] );

		$scores = array(
			'certificate'  => true === $checks['trusted'] && false !== $checks['not_revoked'] ? 100 : 0,
			'protocol'     => self::average_extremes( array_map( array( self::class, 'protocol_score' ), array_column( $protocols, 'name' ) ) ),
			// A suite without a reported exchange strength (some TLS 1.3 answers) says nothing about it.
			'key_exchange' => self::average_extremes(
				array_map(
					array( self::class, 'key_exchange_score' ),
					array_filter(
						array_column( $suites, 'kx_strength' ),
						static function ( int $strength ): bool {
							return 0 !== $strength;
						}
					)
				)
			),
			'cipher'       => self::average_extremes( array_map( array( self::class, 'cipher_score' ), array_column( $suites, 'strength' ) ) ),
		);

		$total = null;
		if ( null !== $scores['protocol'] && null !== $scores['key_exchange'] && null !== $scores['cipher'] ) {
			$total = (int) round( 0.3 * $scores['protocol'] + 0.3 * $scores['key_exchange'] + 0.4 * $scores['cipher'] );
		}

		return array(
			'checked_at'  => self::iso_time( $host['testTime'] ?? null ),
			'score'       => $total,
			'scores'      => $scores,
			'protocols'   => array_values( array_column( $protocols, 'name' ) ),
			'weak_suites' => array_values(
				array_filter(
					array_map(
						function ( array $suite ) {
							return null === $suite['q'] ? null : array(
								'protocol' => $suite['protocol'],
								'name'     => $suite['name'],
								'insecure' => 0 === $suite['q'],
							);
						},
						$suites
					)
				)
			),
			'certificate' => array() !== $leaf ? self::certificate( $leaf ) : null,
			'chain'       => array_map( array( self::class, 'chain_entry' ), $chain['entries'] ),
			'chain_ok'    => 0 === ( $chain['issues'] & ~( self::CHAIN_UNUSED | self::CHAIN_ANCHOR_SENT ) ),
			'checks'      => $checks,
		);
	}

	/**
	 * The first endpoint whose assessment finished.
	 *
	 * @param array<string, mixed> $host
	 * @return array<string, mixed>|null
	 */
	private static function ready_endpoint( array $host ): ?array {
		foreach ( (array) ( $host['endpoints'] ?? array() ) as $endpoint ) {
			if ( is_array( $endpoint ) && 'Ready' === ( $endpoint['statusMessage'] ?? '' ) ) {
				return $endpoint;
			}
		}

		return null;
	}

	/**
	 * The assessment's certificates keyed by their id.
	 *
	 * @param array<string, mixed> $host
	 * @return array<string, array<string, mixed>>
	 */
	private static function certs_by_id( array $host ): array {
		$certs = array();
		foreach ( (array) ( $host['certs'] ?? array() ) as $cert ) {
			if ( is_array( $cert ) && isset( $cert['id'] ) ) {
				$certs[ (string) $cert['id'] ] = $cert;
			}
		}

		return $certs;
	}

	/**
	 * The supported protocols, newest first.
	 *
	 * @param array<string, mixed> $details
	 * @return array<int, array{id: int, name: string}>
	 */
	private static function protocols( array $details ): array {
		$protocols = array();
		foreach ( (array) ( $details['protocols'] ?? array() ) as $protocol ) {
			if ( ! is_array( $protocol ) ) {
				continue;
			}
			$protocols[] = array(
				'id'   => (int) ( $protocol['id'] ?? 0 ),
				'name' => trim( (string) ( $protocol['name'] ?? '' ) . ' ' . (string) ( $protocol['version'] ?? '' ) ),
			);
		}

		usort(
			$protocols,
			function ( array $a, array $b ) {
				return $b['id'] <=> $a['id'];
			}
		);

		return $protocols;
	}

	/**
	 * Every suite across every protocol, with the protocol it was offered under.
	 *
	 * @param array<string, mixed> $details
	 * @param array<int, string>   $names   Protocol id → name.
	 * @return array<int, array{protocol: string, name: string, strength: int, kx_strength: int, q: int|null}>
	 */
	private static function suites( array $details, array $names ): array {
		$suites = array();
		foreach ( (array) ( $details['suites'] ?? array() ) as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			$protocol = $names[ (int) ( $group['protocol'] ?? 0 ) ] ?? '';

			foreach ( (array) ( $group['list'] ?? array() ) as $suite ) {
				if ( ! is_array( $suite ) ) {
					continue;
				}
				$suites[] = array(
					'protocol'    => $protocol,
					'name'        => (string) ( $suite['name'] ?? '' ),
					'strength'    => (int) ( $suite['cipherStrength'] ?? 0 ),
					'kx_strength' => (int) ( $suite['kxStrength'] ?? 0 ),
					'q'           => isset( $suite['q'] ) ? (int) $suite['q'] : null,
				);
			}
		}

		return $suites;
	}

	/**
	 * The chain a browser builds: the first trust path when SSL Labs found one (it
	 * runs to the root in the trust store), the served chain otherwise.
	 *
	 * @param array<string, mixed>                $details
	 * @param array<string, array<string, mixed>> $certs
	 * @return array{leaf_id: string|null, entries: array<int, array<string, mixed>>, issues: int, trusted: bool|null}
	 */
	private static function chain( array $details, array $certs ): array {
		$chains = (array) ( $details['certChains'] ?? array() );
		$served = isset( $chains[0] ) && is_array( $chains[0] ) ? $chains[0] : array();
		$paths  = (array) ( $served['trustPaths'] ?? array() );

		$trusted = null;
		$ids     = array_map( 'strval', (array) ( $served['certIds'] ?? array() ) );

		foreach ( $paths as $index => $path ) {
			if ( ! is_array( $path ) ) {
				continue;
			}
			foreach ( (array) ( $path['trust'] ?? array() ) as $trust ) {
				if ( is_array( $trust ) && isset( $trust['isTrusted'] ) ) {
					$trusted = true === $trust['isTrusted'] || true === $trusted;
				}
			}
			if ( 0 === $index && array() !== (array) ( $path['certIds'] ?? array() ) ) {
				$ids = array_map( 'strval', (array) $path['certIds'] );
			}
		}

		$entries = array();
		foreach ( $ids as $id ) {
			if ( isset( $certs[ $id ] ) ) {
				$entries[] = $certs[ $id ];
			}
		}

		return array(
			'leaf_id' => $ids[0] ?? null,
			'entries' => $entries,
			'issues'  => (int) ( $served['issues'] ?? 0 ),
			'trusted' => $trusted,
		);
	}

	/**
	 * One verdict per security check: true passed, false failed, null unknown.
	 *
	 * @param array<string, mixed>                $details
	 * @param array<string, mixed>                $leaf
	 * @param array<int, array{id: int, name: string}> $protocols
	 * @param array<int, array<string, mixed>>    $suites
	 * @return array<string, bool|null>
	 */
	private static function checks( array $details, array $leaf, array $protocols, array $suites, ?bool $trusted ): array {
		$names = array_column( $protocols, 'name' );

		$fs = isset( $details['forwardSecrecy'] ) ? (int) $details['forwardSecrecy'] : null;

		$preloads  = (array) ( $details['hstsPreloads'] ?? array() );
		$preloaded = array() === $preloads ? null : false;
		foreach ( $preloads as $preload ) {
			if ( is_array( $preload ) && 'present' === ( $preload['status'] ?? '' ) ) {
				$preloaded = true;
			}
		}

		$groups       = isset( $details['namedGroups']['list'] ) && is_array( $details['namedGroups']['list'] ) ? $details['namedGroups']['list'] : null;
		$post_quantum = null;
		if ( null !== $groups ) {
			$post_quantum = false;
			foreach ( $groups as $group ) {
				$name = is_array( $group ) ? (string) ( $group['name'] ?? $group['Name'] ?? '' ) : '';
				if ( 1 === preg_match( '/mlkem|kyber/i', $name ) ) {
					$post_quantum = true;
				}
			}
		}

		$revocation = isset( $leaf['revocationStatus'] ) ? (int) $leaf['revocationStatus'] : 0;

		$cert_transparency = null;
		if ( isset( $leaf['sct'] ) || isset( $details['hasSct'] ) ) {
			$cert_transparency = true === ( $leaf['sct'] ?? false ) || (int) ( $details['hasSct'] ?? 0 ) > 0;
		}

		return array(
			'trusted'              => null === $trusted ? null : ( $trusted && 0 === (int) ( $leaf['issues'] ?? 0 ) ),
			'not_revoked'          => 2 === $revocation ? true : ( 1 === $revocation ? false : null ),
			'cert_transparency'    => $cert_transparency,
			'tls13'                => in_array( 'TLS 1.3', $names, true ),
			'old_tls_disabled'     => array() === array_intersect( self::LEGACY_PROTOCOLS, $names ),
			'strong_ciphers'       => array() === array_filter( array_column( $suites, 'q' ), 'is_int' ),
			'post_quantum'         => $post_quantum,
			'forward_secrecy'      => null === $fs ? null : 0 !== ( $fs & 6 ),
			'hsts'                 => isset( $details['hstsPolicy']['status'] ) ? 'present' === $details['hstsPolicy']['status'] : null,
			'hsts_preloaded'       => $preloaded,
			'ocsp_stapling'        => isset( $details['ocspStapling'] ) ? (bool) $details['ocspStapling'] : null,
			'caa'                  => isset( $leaf['dnsCaa'] ) ? (bool) $leaf['dnsCaa'] : null,
			'downgrade_prevention' => isset( $details['fallbackScsv'] ) ? (bool) $details['fallbackScsv'] : ( count( $names ) <= 1 ? true : null ),
			'heartbleed'           => isset( $details['heartbleed'] ) ? ! (bool) $details['heartbleed'] : null,
			'poodle'               => isset( $details['poodle'] ) ? ! (bool) $details['poodle'] && 2 !== (int) ( $details['poodleTls'] ?? 0 ) : null,
			'robot'                => self::tri_state( $details['bleichenbacher'] ?? null, array( 1 ), array( 2, 3, 4 ) ),
			'ticketbleed'          => self::tri_state( $details['ticketbleed'] ?? null, array( 1, 3 ), array( 2 ) ),
			'openssl_ccs'          => self::tri_state( $details['openSslCcs'] ?? null, array( 1, 2 ), array( 3 ) ),
			'padding_oracle'       => self::tri_state( $details['openSSLLuckyMinus20'] ?? null, array( 1 ), array( 2 ) ),
			'beast'                => isset( $details['vulnBeast'] ) ? ! (bool) $details['vulnBeast'] : null,
		);
	}

	/**
	 * Read an SSL Labs test code: listed passing, listed failing, or unknown.
	 *
	 * @param mixed      $value
	 * @param array<int> $pass
	 * @param array<int> $fail
	 */
	private static function tri_state( $value, array $pass, array $fail ): ?bool {
		if ( null === $value ) {
			return null;
		}
		if ( in_array( (int) $value, $pass, true ) ) {
			return true;
		}

		return in_array( (int) $value, $fail, true ) ? false : null;
	}

	/**
	 * The served leaf certificate.
	 *
	 * @param array<string, mixed> $leaf
	 * @return array<string, mixed>
	 */
	private static function certificate( array $leaf ): array {
		return array(
			'subject'    => self::dn_part( (string) ( $leaf['subject'] ?? '' ), 'CN' ),
			'alt_names'  => array_values( array_map( 'strval', (array) ( $leaf['altNames'] ?? array() ) ) ),
			'issuer'     => self::issuer_name( (string) ( $leaf['issuerSubject'] ?? '' ) ),
			'not_before' => self::iso_time( $leaf['notBefore'] ?? null ),
			'not_after'  => self::iso_time( $leaf['notAfter'] ?? null ),
			'key_alg'    => (string) ( $leaf['keyAlg'] ?? '' ),
			'key_size'   => (int) ( $leaf['keySize'] ?? 0 ),
			'sig_alg'    => (string) ( $leaf['sigAlg'] ?? '' ),
			'validation' => self::validation_type( $leaf ),
		);
	}

	/**
	 * One certificate of the chain.
	 *
	 * @param array<string, mixed> $cert
	 * @return array<string, mixed>
	 */
	private static function chain_entry( array $cert ): array {
		$subject = (string) ( $cert['subject'] ?? '' );
		$issuer  = (string) ( $cert['issuerSubject'] ?? '' );
		$name    = self::dn_part( $subject, 'CN' );

		return array(
			'subject'     => '' !== $name ? $name : self::dn_part( $subject, 'O' ),
			'issuer'      => self::issuer_name( $issuer ),
			'self_signed' => '' !== $subject && $subject === $issuer,
			'key_alg'     => (string) ( $cert['keyAlg'] ?? '' ),
			'key_size'    => (int) ( $cert['keySize'] ?? 0 ),
			'sig_alg'     => (string) ( $cert['sigAlg'] ?? '' ),
			'not_after'   => self::iso_time( $cert['notAfter'] ?? null ),
		);
	}

	/**
	 * EV from SSL Labs itself; OV/DV from the certificate's CA/B Forum policy.
	 *
	 * @param array<string, mixed> $leaf
	 */
	private static function validation_type( array $leaf ): string {
		if ( 'E' === ( $leaf['validationType'] ?? '' ) ) {
			return 'EV';
		}

		$raw = (string) ( $leaf['raw'] ?? '' );
		if ( '' === $raw || ! function_exists( 'openssl_x509_parse' ) ) {
			return '';
		}

		$parsed   = openssl_x509_parse( $raw );
		$policies = is_array( $parsed ) ? (string) ( $parsed['extensions']['certificatePolicies'] ?? '' ) : '';

		foreach ( array(
			self::POLICY_EV => 'EV',
			self::POLICY_OV => 'OV',
			self::POLICY_IV => 'OV',
			self::POLICY_DV => 'DV',
		) as $oid => $type ) {
			if ( 1 === preg_match( '/\b' . preg_quote( $oid, '/' ) . '\b(?!\.)/', $policies ) ) {
				return $type;
			}
		}

		return '';
	}

	private static function issuer_name( string $dn ): string {
		$organization = self::dn_part( $dn, 'O' );

		return '' !== $organization ? $organization : self::dn_part( $dn, 'CN' );
	}

	/** One attribute of an RFC 4514 distinguished name, escaped commas kept. */
	private static function dn_part( string $dn, string $attribute ): string {
		if ( 1 !== preg_match( '/(?:^|,)\s*' . $attribute . '=((?:\\\\.|[^,])*)/', $dn, $match ) ) {
			return '';
		}

		return trim( stripslashes( $match[1] ), ' "' );
	}

	/**
	 * ISO 8601 UTC from a Unix time in seconds or milliseconds.
	 *
	 * @param mixed $value
	 */
	private static function iso_time( $value ): ?string {
		if ( ! is_numeric( $value ) || (float) $value <= 0 ) {
			return null;
		}
		$seconds = (float) $value > 1e11 ? (int) ( (float) $value / 1000 ) : (int) $value;

		return gmdate( 'c', $seconds );
	}

	/**
	 * Best and worst case averaged, as the rating guide scores each category.
	 *
	 * @param array<int, int> $scores
	 */
	private static function average_extremes( array $scores ): ?int {
		if ( array() === $scores ) {
			return null;
		}

		return (int) round( ( max( $scores ) + min( $scores ) ) / 2 );
	}

	private static function protocol_score( string $name ): int {
		return self::PROTOCOL_SCORES[ $name ] ?? 0;
	}

	/** Key exchange strength in RSA-equivalent bits. */
	private static function key_exchange_score( int $bits ): int {
		if ( $bits <= 0 ) {
			return 0;
		}
		if ( $bits < 512 ) {
			return 20;
		}
		if ( $bits < 1024 ) {
			return 40;
		}
		if ( $bits < 2048 ) {
			return 80;
		}

		return $bits < 4096 ? 90 : 100;
	}

	private static function cipher_score( int $bits ): int {
		if ( $bits <= 0 ) {
			return 0;
		}
		if ( $bits < 128 ) {
			return 20;
		}

		return $bits < 256 ? 80 : 100;
	}
}
