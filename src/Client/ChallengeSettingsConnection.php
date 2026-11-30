<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * CAPTCHA protection (Under Attack Mode) endpoints proxied per zone, under
 * `/plugin/v1/zones/{zone_id}/security/settings/captcha`. Backs the WAF "OWASP
 * Configuration" tab's CAPTCHA toggle for connected sites; the panel owns the
 * per-domain captcha type (`challenge` or empty).
 *
 * ApiException propagates so the service can surface an error — on reads and
 * writes alike, never local data.
 */
class ChallengeSettingsConnection extends AbstractConnection {

	/**
	 * Get the current CAPTCHA protection status for a zone.
	 * Fires `GET .../security/settings/captcha`.
	 *
	 * An answer without a `type` (an empty body, `{}`, an envelope without the
	 * field) is returned without one rather than as `''`: off and unknown are
	 * different answers, and a caller copying the value locally
	 * ({@see \Durabl\Plugin\Service\WafLocalMirror}) must be able to refuse
	 * the second.
	 *
	 * @return array{type?: string}
	 */
	public function get_settings( string $zone_id ): array {
		$response = $this->resource(
			$this->client->get( $this->zone_path( $zone_id, 'security', 'settings', 'captcha' ) )
		);

		return isset( $response['type'] ) && is_scalar( $response['type'] )
			? array( 'type' => (string) $response['type'] )
			: array();
	}

	/**
	 * Toggle CAPTCHA protection (Under Attack Mode) for a zone.
	 * Fires `PUT .../security/settings/captcha`.
	 *
	 * @param string $type The captcha type ('challenge' to enable, '' to disable).
	 * @return array{type: string}
	 */
	public function update_settings( string $zone_id, string $type ): array {
		$response = $this->resource(
			$this->client->put(
				$this->zone_path( $zone_id, 'security', 'settings', 'captcha' ),
				array(
					'type' => $type,
				)
			)
		);

		return array(
			'type' => (string) ( $response['type'] ?? '' ),
		);
	}
}
