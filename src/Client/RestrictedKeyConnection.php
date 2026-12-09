<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The registration of the installation's restricted key (namespace /plugin/v1).
 * The client must be a {@see RestrictedKeyApiClient}: the key is the bearer
 * credential of its own registration.
 */
class RestrictedKeyConnection extends AbstractConnection {

	/**
	 * Fires `POST /plugin/v1/restricted-keys` with the public instance ID as the
	 * whole body. A registration the panel already holds answers with it again, so
	 * a retry after a lost answer creates nothing. ApiException propagates.
	 *
	 * @param int $timeout Seconds; shorter than the default for a caller a person waits on.
	 * @return array{registration_id: string, status: string}
	 */
	public function register( string $plugin_instance_id, int $timeout = ApiClient::TIMEOUT_SECONDS ): array {
		$resource = $this->resource( $this->client->request( 'POST', '/restricted-keys', array( 'plugin_instance_id' => $plugin_instance_id ), array(), true, $timeout ) );

		return array(
			'registration_id' => isset( $resource['registration_id'] ) && is_string( $resource['registration_id'] ) ? $resource['registration_id'] : '',
			'status'          => isset( $resource['status'] ) && is_string( $resource['status'] ) ? $resource['status'] : '',
		);
	}
}
