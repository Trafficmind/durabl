<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

class LoginFailuresConnection extends AbstractConnection {

	/**
	 * Sends failed sign-ins grouped by IP: `POST /plugin/v1/login-failures`. `ip` is
	 * base64 of the packed address bytes.
	 *
	 * @param array<int, array{ip: string, country: string, attempts: int, first_seen: string, last_seen: string, credential_last_seen?: string}> $failures
	 */
	public function report( array $failures ): void {
		$this->client->post( '/login-failures', array( 'failures' => $failures ) );
	}
}
