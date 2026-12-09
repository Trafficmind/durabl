<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Access\AccessGate;

defined( 'ABSPATH' ) || exit;

/**
 * The breached-password range lookup ("Block compromised passwords", "Check
 * passwords at sign-in"), `GET /plugin/v1/pwned-passwords/range/{prefix}`.
 *
 * Installation-level and platform-neutral: no zone and no `/wordpress`
 * sub-prefix. The lookup is free and needs no account, so **the credential is
 * chosen per call** ({@see self::transport()}), like the performance benchmark's:
 *
 * | Installation state | Credential sent                                                                      |
 * |--------------------|--------------------------------------------------------------------------------------|
 * | connected          | the installation token (the injected account client)                                 |
 * | not connected      | the restricted key ({@see RestrictedKeyApiClient}, consumer `pwned_passwords`)       |
 *
 * The panel meters the lookups under that credential's owner: per installation and
 * account, or per key and server address. A key's 401 goes to the key's own state,
 * never to the account's reconnect flag; whether the key is ready is the caller's
 * to check first ({@see \Durabl\Plugin\Service\CompromisedPasswordService}).
 */
class PwnedPasswordsConnection extends AbstractConnection {

	/**
	 * Whether the call can present this installation's credential: the account's
	 * token while connected, the restricted key's registration otherwise.
	 */
	public function has_credentials(): bool {
		return $this->transport()->has_credentials();
	}

	/**
	 * The breached-password hashes sharing one five-character SHA-1 prefix.
	 *
	 * **Only the prefix leaves the site** — one of 16^5 buckets, each holding
	 * hundreds of breached hashes — and the suffix is matched by the caller, so
	 * neither the panel nor the upstream learns which password was checked.
	 *
	 * The call sits inside a password save, so it gets a short timeout;
	 * ApiException propagates and the caller decides what an unknown answer means.
	 *
	 * @param string $prefix Five uppercase hex characters.
	 * @return array<string, int> Uppercase 35-character suffix → times seen in breaches.
	 */
	public function pwned_password_range( string $prefix, int $timeout ): array {
		$response = $this->transport()->request( 'GET', '/pwned-passwords/range/' . rawurlencode( $prefix ), null, array(), true, $timeout );
		$data     = $this->resource( $this->payload( $response ) );
		$raw      = $data['suffixes'] ?? null;

		if ( ! is_array( $raw ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ApiException( 'Trafficmind API returned an unexpected pwned-passwords range shape.' );
		}

		$suffixes = array();
		foreach ( $raw as $suffix => $count ) {
			$suffix = strtoupper( (string) $suffix );
			if ( 1 === preg_match( '/^[0-9A-F]{35}$/', $suffix ) && is_numeric( $count ) ) {
				$suffixes[ $suffix ] = (int) $count;
			}
		}

		return $suffixes;
	}

	/**
	 * The client one call goes through, chosen when the call is made: the injected
	 * account client while the installation is connected, otherwise a restricted
	 * key client built for this call, since such a client takes the registration it
	 * sends under when it is built ({@see RestrictedKeyApiClient}).
	 */
	protected function transport(): ApiClient {
		return AccessGate::connected() ? $this->client : new RestrictedKeyApiClient( RestrictedKeyApiClient::CONSUMER_PWNED_PASSWORDS );
	}
}
