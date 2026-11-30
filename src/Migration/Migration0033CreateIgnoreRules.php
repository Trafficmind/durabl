<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\IgnoreRulesRepository;
use Durabl\Plugin\RequestLog\IgnoreRules;
use Durabl\Plugin\Service\IgnoreRulesService;

defined( 'ABSPATH' ) || exit;

/**
 * Live Traffic's ignore rules and their hourly hit counters.
 *
 * `id` is an auto-increment, not the UUID of the WAF rules: a rule never leaves this
 * installation, and the id is also the order rules are evaluated and listed in, which
 * `created_at` (whole seconds) cannot give for rules created together.
 *
 * Then turns the ignored IP address, user and User-Agent lists that 1.0.0's release
 * candidates kept in Live Traffic's settings into ignore rules and deletes the lists.
 * Each list is deleted once its rules are stored, so a retry after a failed save converts
 * only what is left. A rule the service refuses (the rule limit) is logged and skipped:
 * retrying would refuse it again.
 */
class Migration0033CreateIgnoreRules implements MigrationInterface {

	/** The lists, as `IgnoreRulesService::legacy_rules()` kind => option. */
	private const LISTS = array(
		'ips'         => DURABL_PREFIX . 'live_traffic_ignore_ips',
		'users'       => DURABL_PREFIX . 'live_traffic_ignore_users',
		'user_agents' => DURABL_PREFIX . 'live_traffic_ignore_user_agents',
	);

	public static function up(): void {
		$c     = Schema::charset();
		$rules = Tables::name( Tables::IGNORE_RULES );
		$hits  = Tables::name( Tables::IGNORE_RULE_HITS );

		Schema::create(
			"CREATE TABLE `{$rules}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `name` varchar(100) NOT NULL,
			  `expression` text NOT NULL,
			  `enabled` tinyint(1) NOT NULL DEFAULT 1,
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`)
			) ENGINE=InnoDB $c;"
		);
		Schema::assert_created( $rules );

		Schema::create(
			"CREATE TABLE `{$hits}` (
			  `rule_id` bigint unsigned NOT NULL,
			  `hour` datetime NOT NULL,
			  `hits` int unsigned NOT NULL DEFAULT 0,
			  PRIMARY KEY  (`rule_id`, `hour`),
			  KEY `idx_hour` (`hour`)
			) ENGINE=InnoDB $c;"
		);
		Schema::assert_created( $hits );

		self::import_lists();
	}

	/** Nothing of the lists is restored: no build after this one reads them. */
	public static function down(): void {
		Schema::drop( Tables::name( Tables::IGNORE_RULE_HITS ) );
		Schema::drop( Tables::name( Tables::IGNORE_RULES ) );
		NetworkOptions::delete( IgnoreRules::OPTION );
	}

	private static function import_lists(): void {
		$service = new IgnoreRulesService( new IgnoreRulesRepository() );

		foreach ( self::LISTS as $kind => $option ) {
			$list = NetworkOptions::get( $option, '' );
			if ( ! is_string( $list ) ) {
				$list = '';
			}

			foreach ( IgnoreRulesService::legacy_rules( $kind, $list ) as $rule ) {
				$created = $service->create( $rule['name'], $rule['expression'], true );
				if ( ! $created instanceof \WP_Error ) {
					continue;
				}
				if ( 'ignore_rule_save_failed' === $created->get_error_code() ) {
					throw new \RuntimeException( 'Durabl: failed to store an ignore rule converted from an ignore list.' );
				}
				Logger::log_warning(
					'Ignore list entry not converted into an ignore rule.',
					array(
						'kind'  => $kind,
						'error' => $created->get_error_code(),
					)
				);
			}

			NetworkOptions::delete( $option );
		}
	}
}
