<?php

namespace Durabl\Plugin\Cli;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\ActionLog\SettingsEvents;
use Durabl\Plugin\Notifications\Events\Firewall\FirewallModeNotifier;
use Durabl\Plugin\Service\OWASPSettingsService;
use Durabl\Plugin\Service\ActionLogsService;
use Durabl\Plugin\Waf\FirewallOverride;

defined( 'ABSPATH' ) || exit;

/**
 * Switches the Durabl firewall off and on again from the server.
 *
 * Registered as `wp durabl firewall` by {@see \Durabl\Plugin\Plugin} only when WP-CLI
 * is running. Meant for an administrator the firewall keeps out of wp-admin: whoever
 * can run WP-CLI on the server already reaches the database the rules are stored in,
 * so the shell is the authorisation. On a multisite network the switch covers every
 * site of the network. A change of the switch is recorded in the audit log whatever its
 * mode, like a change of the mode itself.
 */
class FirewallCommand {

	/** @var ActionLogsService */
	private $log;

	public function __construct( ActionLogsService $log ) {
		$this->log = $log;
	}

	/**
	 * Switches the firewall off.
	 *
	 * Every firewall layer stops checking requests: the OWASP rules, IP and country
	 * rules, rate limits, custom rules, the challenge, the missing header check and AI
	 * crawler blocking. The rules themselves are kept. Requests are still logged.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp durabl firewall disable
	 *     Success: The firewall is switched off. Run "wp durabl firewall enable" to switch it on again.
	 *
	 * @param string[]             $args       Unused.
	 * @param array<string, mixed> $assoc_args Unused.
	 */
	public function disable( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( self::store( true ) ) {
			$this->log->record( ActionLogsService::CATEGORY_FIREWALL, SettingsEvents::FIREWALL_SWITCHED_OFF, 'wp durabl firewall disable', array() );
			// The notification email (`firewall.disabled`) goes out when the command ends. The local
			// mode is the previous one: the switch stops every layer whatever the OWASP mode is.
			do_action( OWASPSettingsService::MODE_CHANGED_HOOK, OWASPSettingsService::mode(), OWASPSettingsService::OWASP_MODE_OFF, FirewallModeNotifier::SOURCE_CLI ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}

		self::warn_about_the_edge();
		\WP_CLI::success( 'The firewall is switched off. Run "wp durabl firewall enable" to switch it on again.' );
	}

	/**
	 * Switches the firewall on again after `wp durabl firewall disable`.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp durabl firewall enable
	 *     Success: The firewall is switched on.
	 *
	 * @param string[]             $args       Unused.
	 * @param array<string, mixed> $assoc_args Unused.
	 */
	public function enable( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$in_config = FirewallOverride::disabled_in_config();
		if ( self::store( false ) ) {
			$this->log->record( ActionLogsService::CATEGORY_FIREWALL, SettingsEvents::FIREWALL_SWITCHED_ON, 'wp durabl firewall enable', $in_config ? array( 'disabled_in_config' => true ) : array() );
		}

		if ( $in_config ) {
			\WP_CLI::warning( sprintf( 'The firewall stays off while %s is set in wp-config.php. Remove it to switch the firewall on.', FirewallOverride::DISABLE_CONSTANT ) );

			return;
		}

		\WP_CLI::success( 'The firewall is switched on.' );
	}

	/**
	 * Shows whether the firewall is on, and what switched it off.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp durabl firewall status
	 *     The firewall is on.
	 *
	 * @param string[]             $args       Unused.
	 * @param array<string, mixed> $assoc_args Unused.
	 */
	public function status( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$source = FirewallOverride::disabled_by();

		if ( FirewallOverride::SOURCE_CONFIG === $source && FirewallOverride::disabled_with_cli() ) {
			\WP_CLI::log( sprintf( 'The firewall is off: %s is set in wp-config.php, and it was also switched off with "wp durabl firewall disable". Remove the constant and run "wp durabl firewall enable" to switch it on.', FirewallOverride::DISABLE_CONSTANT ) );
		} elseif ( FirewallOverride::SOURCE_CONFIG === $source ) {
			\WP_CLI::log( sprintf( 'The firewall is off: %s is set in wp-config.php.', FirewallOverride::DISABLE_CONSTANT ) );
		} elseif ( FirewallOverride::SOURCE_CLI === $source ) {
			\WP_CLI::log( 'The firewall is off: it was switched off with "wp durabl firewall disable".' );
		} else {
			\WP_CLI::log( 'The firewall is on.' );
		}

		self::warn_about_the_edge();
	}

	/** Store the switch; true when it changed. A failed write ends the command with an error. */
	private static function store( bool $disabled ): bool {
		try {
			return FirewallOverride::set_disabled( $disabled );
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() . ' The firewall is unchanged.' );

			return false;
		}
	}

	/** The switch covers this server only; a proxied site is also filtered at the edge. */
	private static function warn_about_the_edge(): void {
		if ( AccessGate::domain_proxied() ) {
			\WP_CLI::warning( 'The site is served through the Trafficmind edge, which applies the firewall rules before requests reach this server. This switch does not change that.' );
		}
	}
}
