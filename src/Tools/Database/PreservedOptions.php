<?php

namespace Durabl\Plugin\Tools\Database;

use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\OriginAuthKeys;
use Durabl\Plugin\Access\WebhookSecretState;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Lifecycle\Upgrader;
use Durabl\Plugin\Migration\Migrator;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Service\TrafficmindService;
use Durabl\Plugin\Tools\LoopbackDetector;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * What a restore gives back to the installation it runs on rather than to the backup
 * (TM-3009).
 *
 * A backup is a picture of an earlier database; some of what that database held belongs
 * to the installation, not to the moment: the panel identity (token, instance id, webhook
 * secret, bound zone, origin keys), the loopback secret the restore's own next step is
 * signed with, where the backups live and their schedule — and Durabl being active at all.
 * A backup taken before Durabl was installed would otherwise switch the plugin off along
 * with its own Undo, and one taken under another connection would hand the site a
 * revoked token. So these rows are read before the swap and written back over it, by
 * raw SQL on the rows themselves: the option caches describe the database before the
 * swap, and the option API would trust them.
 *
 * The run state the backup carries is dropped instead — the network job markers — so an
 * old "ran a minute ago" cannot hold a job back.
 */
final class PreservedOptions {

	/**
	 * The network-scoped rows kept as they are now.
	 *
	 * @return string[]
	 */
	public static function network_keys(): array {
		return array(
			InstallationTokenState::OPTION_TOKEN,
			// Names the home URL the token was issued to, so it travels with the token.
			InstallationTokenState::OPTION_HOME_HASH,
			InstallationTokenState::OPTION_RECONNECT_REQUIRED,
			TrafficmindService::OPTION_PLUGIN_INSTANCE_ID,
			ApiClient::OPTION_BASE_URL,
			WebhookSecretState::OPTION_SECRET,
			DomainState::OPTION_DOMAIN_ID,
			// Describe the token and zone above, so they travel with them.
			DomainState::OPTION_LINKED_AT,
			InstallationState::OPTION_ACCOUNT_EMAIL,
			OriginAuthKeys::OPTION,
			DURABL_LOOPBACK_SECRET_OPTION,
			LoopbackDetector::OPTION_KEY,
			LoopbackDetector::OPTION_KEY_V4,
			BackupDirectory::OPTION,
			DURABL_PREFIX . 'backup_schedule',
		);
	}

	/**
	 * The rows as they are now, read straight from the tables.
	 *
	 * @param bool $schema Keep the schema and build stamps too: the backup holds no Durabl
	 *                     table, so every Durabl table stays as it is now and the stamps the
	 *                     backup carries would not describe them
	 *                     ({@see RestoreRunner::keeps_schema_stamps()}).
	 * @return array{network:array<string,string|null>,blog:array<string,string|null>,active_plugins:string|null,sitewide:string|null}
	 */
	public static function capture( bool $schema = false ): array {
		$network = array();
		foreach ( array_merge( self::network_keys(), $schema ? array( Migrator::OPTION_SCHEMA_VERSION, Upgrader::OPTION_VERSION ) : array() ) as $key ) {
			$network[ $key ] = self::read_network( $key );
		}

		return array(
			'network'        => $network,
			'blog'           => $schema ? array( Upgrader::OPTION_VERSION_BLOG => self::read_blog_option( Upgrader::OPTION_VERSION_BLOG ) ) : array(),
			'active_plugins' => self::read_blog_option( 'active_plugins' ),
			'sitewide'       => is_multisite() ? self::read_network( 'active_sitewide_plugins' ) : null,
		);
	}

	/**
	 * Write the captured rows back after a swap, keep Durabl active where it was, drop the
	 * job markers, and empty every cache that still describes the old tables.
	 *
	 * @param array{network:array<string,string|null>,blog?:array<string,string|null>,active_plugins:string|null,sitewide:string|null} $captured
	 */
	public static function restore( array $captured ): void {
		foreach ( $captured['network'] as $key => $value ) {
			self::write_network( (string) $key, $value );
		}
		foreach ( (array) ( $captured['blog'] ?? array() ) as $name => $value ) {
			self::write_blog_option( (string) $name, $value );
		}

		$basename = DURABL_PLUGIN_BASENAME;
		if ( null !== $captured['active_plugins'] && in_array( $basename, (array) maybe_unserialize( $captured['active_plugins'] ), true ) ) {
			$active = maybe_unserialize( (string) self::read_blog_option( 'active_plugins' ) );
			$active = is_array( $active ) ? $active : array();
			if ( ! in_array( $basename, $active, true ) ) {
				$active[] = $basename;
				self::write_blog_option( 'active_plugins', serialize( array_values( $active ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the row's own format
			}
		}
		if ( null !== $captured['sitewide'] && is_multisite() ) {
			$before = maybe_unserialize( $captured['sitewide'] );
			if ( is_array( $before ) && isset( $before[ $basename ] ) ) {
				$after = maybe_unserialize( (string) self::read_network( 'active_sitewide_plugins' ) );
				$after = is_array( $after ) ? $after : array();
				if ( ! isset( $after[ $basename ] ) ) {
					$after[ $basename ] = $before[ $basename ];
					self::write_network( 'active_sitewide_plugins', serialize( $after ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- the row's own format
				}
			}
		}

		foreach ( NetworkJobGuard::marker_keys() as $marker ) {
			self::write_network( $marker, null );
		}

		wp_cache_flush();
	}

	/** A network option row's raw value, or null when absent. */
	private static function read_network( string $key ): ?string {
		global $wpdb;

		if ( ! is_multisite() ) {
			return self::read_blog_option( $key );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$value = $wpdb->get_var(
			Sql::prepare( 'SELECT `meta_value` FROM %i WHERE `site_id` = %d AND `meta_key` = %s LIMIT 1', $wpdb->sitemeta, get_current_network_id(), $key )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		return null === $value ? null : (string) $value;
	}

	/** Write a network option row's raw value; null removes it. */
	private static function write_network( string $key, ?string $value ): void {
		global $wpdb;

		if ( ! is_multisite() ) {
			self::write_blog_option( $key, $value );
			return;
		}

		// Set on every multisite load (wpdb::set_prefix()); only a single site leaves it null.
		$sitemeta = (string) $wpdb->sitemeta;
		$network  = get_current_network_id();
		$wpdb->delete(
			$sitemeta,
			array(
				'site_id'  => $network,
				'meta_key' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			),
			array( '%d', '%s' )
		);
		if ( null !== $value ) {
			$wpdb->insert(
				$sitemeta,
				array(
					'site_id'    => $network,
					'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				),
				array( '%d', '%s', '%s' )
			);
		}
	}

	/** The main site's option row, raw; null when absent. */
	private static function read_blog_option( string $name ): ?string {
		global $wpdb;

		$table = self::options_table();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$value = $wpdb->get_var(
			Sql::prepare( 'SELECT `option_value` FROM %i WHERE `option_name` = %s LIMIT 1', $table, $name )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		return null === $value ? null : (string) $value;
	}

	/** Write the main site's option row, raw; null removes it. New rows are not autoloaded. */
	private static function write_blog_option( string $name, ?string $value ): void {
		global $wpdb;

		$table = self::options_table();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		if ( null === $value ) {
			$wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `option_name` = %s', $table, $name ) );
			return;
		}

		$wpdb->query(
			Sql::prepare(
				"INSERT INTO %i (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')"
				. ' ON DUPLICATE KEY UPDATE `option_value` = VALUES(`option_value`)',
				$table,
				$name,
				$value
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
	}

	/** The main site's options table — the one `active_plugins` and single-site options live in. */
	private static function options_table(): string {
		global $wpdb;

		return $wpdb->base_prefix . 'options';
	}
}
