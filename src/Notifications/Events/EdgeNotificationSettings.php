<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\Events\Firewall\FirewallWatch;
use Durabl\Plugin\Service\LiveTrafficSettingsService;

defined( 'ABSPATH' ) || exit;

/**
 * The notification settings the panel needs for traffic the plugin never sees (a proxied
 * domain's blocks): the effective attack threshold and blocked-address switches and Anonymize
 * IP. The alert limit is not among them: the plugin applies it to the panel's alerts itself.
 *
 * Sent on every heartbeat (`notification_settings`) and pushed on save, so the panel holds
 * them within an hour even when a push fails. Every key is required by the panel.
 */
class EdgeNotificationSettings {

	/** @var PlatformConnection */
	private $connection;

	public function __construct( PlatformConnection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * The settings object, read on the main site like the dispatcher reads them.
	 *
	 * @return array{attack_threshold:array{enabled:bool,attacks:int,minutes:int},ip_blocked:array{enabled:bool},anonymize_ip:bool}
	 */
	public function payload(): array {
		FirewallWatch::forget();
		$watch = FirewallWatch::read();

		return array(
			'attack_threshold' => array(
				'enabled' => $watch['attack']['on'],
				'attacks' => $watch['attack']['attacks'],
				'minutes' => $watch['attack']['minutes'],
			),
			'ip_blocked'       => array(
				'enabled' => $watch['ip']['on'],
			),
			'anonymize_ip'     => LiveTrafficSettingsService::anonymize_ip(),
		);
	}

	/**
	 * Push the settings after a save. Best effort: a failure is logged and the next heartbeat
	 * carries them; a site with no account sends nothing.
	 */
	public function push(): void {
		if ( ! AccessGate::connected() ) {
			return;
		}

		try {
			$this->connection->push_notification_settings( $this->payload() );
		} catch ( \Throwable $throwable ) {
			Logger::log_warning(
				'[messages] The notification settings could not be sent to Trafficmind; the next heartbeat sends them.',
				array( 'error' => get_class( $throwable ) )
			);
		}
	}
}
