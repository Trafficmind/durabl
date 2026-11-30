<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Logging\Redactor;
use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Tools\AiReferralDomains;
use Durabl\Plugin\Tools\Analytics\Rollup\RollupWatermarks;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/** Narrow supplemental rollup input, never a Live Traffic or visitor log. */
class CrawlEventsRepository {

	public const MAX_ROWS_PER_BLOG = 100000;
	public const MAX_AGE_DAYS      = 3;

	public static function table(): string {
		return Tables::name( Tables::CRAWL_EVENTS );
	}

	/**
	 * The crawler population is disjoint from full logs; referral inputs exist in either mode.
	 *
	 * @param array<string, mixed> $entry The observed request.
	 */
	public function record( array $entry, bool $full_log ): bool {
		global $wpdb;
		$crawler = $full_log ? '' : (string) ( $entry['crawler_code'] ?? '' );
		$referer = AiReferralDomains::host( (string) ( $entry['referer'] ?? '' ) );
		if ( '' === $crawler && '' === $referer ) {
			return false;
		}
		$owner = BlogScope::current();
		BlogScope::assert_owner( Tables::CRAWL_EVENTS );
		$suppress = $wpdb->suppress_errors();
		try {
			$inserted = $wpdb->insert(
				self::table(),
				array(
					'blog_id'         => $owner,
					'created_at'      => current_time( 'mysql', true ),
					'crawler_code'    => substr( $crawler, 0, 64 ),
					'host'            => Utf8::cut( Utf8::clean( (string) ( $entry['host'] ?? '' ) ), 255 ),
					'path'            => Utf8::cut( Utf8::clean( Redactor::redact_path( (string) ( $entry['path'] ?? '' ) ) ), 500 ),
					'referer_host'    => $referer,
					'mime_type'       => substr( (string) ( $entry['mime_type'] ?? '' ), 0, 100 ),
					'request_type'    => substr( (string) ( $entry['request_type'] ?? '' ), 0, 20 ),
					'response_status' => max( 0, min( 599, (int) ( $entry['response_status'] ?? 0 ) ) ),
					'system_type'     => substr( (string) ( $entry['system_type'] ?? 'proxy' ), 0, 32 ),
					'bytes_out'       => max( 0, (int) ( $entry['bytes_out'] ?? 0 ) ),
				),
				array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d' )
			);
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		if ( false === $inserted ) {
			throw new \RuntimeException( 'Durabl: failed to persist minimal crawl event.' );
		}
		return true;
	}

	/** Two bounded deletes per tick; a healthy rollup protects its unconsumed tail. */
	public function purge_current_blog(): void {
		global $wpdb;
		$floor = RollupWatermarks::floor_for( BlogScope::current() );
		$age   = gmdate( 'Y-m-d H:i:s', time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS );
		$age   = null === $floor ? $age : min( $age, $floor );
		$wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE ' . BlogScope::where() . ' AND `created_at` < %s ORDER BY `id` LIMIT 5000', self::table(), $age ) );
		$id = $wpdb->get_var( Sql::prepare( 'SELECT `id` FROM %i WHERE ' . BlogScope::where() . ' ORDER BY `id` DESC LIMIT 1 OFFSET %d', self::table(), self::MAX_ROWS_PER_BLOG ) );
		if ( null !== $id ) {
			$wpdb->query(
				Sql::prepare(
					'DELETE FROM %i WHERE ' . BlogScope::where() . ' AND `id` <= %d AND `created_at` < %s ORDER BY `id` LIMIT 5000',
					self::table(),
					(int) $id,
					$floor ?? gmdate( 'Y-m-d H:i:s', time() + 1 )
				)
			);
		}
	}
}
