<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\ChallengeSettingsConnection;
use Durabl\Plugin\Waf\Challenge\ChallengeService;

defined( 'ABSPATH' ) || exit;

/**
 * CAPTCHA protection (Under Attack Mode) settings. Local options by default;
 * when the site is connected they are read from and written to the platform
 * (the panel owns them per domain), and a successful write is applied to the
 * local switch too ({@see WafLocalMirror}). An upstream failure is a `WP_Error`
 * on reads and writes alike.
 */
class ChallengeSettingsService {

	use ResolvesRemoteOrLocal;

	/** @var ChallengeSettingsConnection */
	private $platform;
	/** @var RemoteZoneService */
	private $remote;
	/** @var WafLocalMirror */
	private $mirror;

	public function __construct( ChallengeSettingsConnection $platform, RemoteZoneService $remote, WafLocalMirror $mirror ) {
		$this->platform = $platform;
		$this->remote   = $remote;
		$this->mirror   = $mirror;
	}

	/**
	 * Get the current challenge settings.
	 *
	 * Always returns `{ enabled: bool }` regardless of source — the panel speaks
	 * a captcha `type` (`'challenge'` = on), which is normalized here so the REST
	 * contract and the frontend toggle see one uniform shape whether the site is
	 * connected or not.
	 *
	 * @return array{enabled: bool}|\WP_Error
	 */
	public function get() {
		return $this->remote_or_local(
			'challenge:get-settings',
			function ( string $zone ) {
				return array(
					'enabled' => 'challenge' === ( $this->platform->get_settings( $zone )['type'] ?? '' ),
				);
			},
			function () {
				return $this->get_local();
			}
		);
	}

	/**
	 * Update the challenge settings.
	 *
	 * Remote: sends `{ type: 'challenge' | '' }` to the panel.
	 * Local: sets the option via ChallengeService.
	 *
	 * @param string $type The captcha type ('challenge' to enable, '' to disable).
	 */
	public function update( string $type ): ?\WP_Error {
		return $this->remote_write_or_local(
			'challenge:update-settings',
			function ( string $zone ) use ( $type ) {
				$this->platform->update_settings( $zone, $type );
				$this->mirror->captcha( 'challenge' === $type );
				return null;
			},
			function () use ( $type ) {
				ChallengeService::set_enabled( 'challenge' === $type );
				return null;
			}
		);
	}

	/**
	 * The challenge settings stored locally.
	 *
	 * @return array{enabled: bool}
	 */
	private function get_local(): array {
		return array(
			'enabled' => ChallengeService::is_enabled(),
		);
	}
}
