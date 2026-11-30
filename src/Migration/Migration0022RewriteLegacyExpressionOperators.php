<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Tools\Expression\LegacyOperatorRewriter;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites the stored custom rules and expression-scoped rate limits that use an
 * operator the expression grammar no longer offers (`ieq`, `icontains`, `cidr`).
 *
 * Those operators had no expr-lang equivalent, so they were removed to keep every local
 * rule runnable at the edge. A rule stored with one stopped compiling: both firewalls
 * skip it, the listing still showed it enabled, the protective counts still counted it,
 * an edit was refused, and the move into a zone forwarded it untranslated for the panel
 * to refuse. {@see LegacyOperatorRewriter} rewrites each such comparison into the
 * current grammar (`ieq` → `eq`/`matches "(?i)^…$"`, `icontains` → `contains`/
 * `matches "(?i)…"`, `cidr` → `eq`/`in { … }`), so the rule keeps running here and
 * moves like any other.
 *
 * A rule it cannot rewrite (a range wider than
 * {@see LegacyOperatorRewriter::MAX_RANGE_ADDRESSES}, a cased `ieq`/`icontains` on the
 * IP field) keeps its expression as written and is **disabled**: it was already enforced
 * nowhere, and disabled is what the listing, the counts and the firewalls then agree
 * on. The listing flags it ({@see \Durabl\Plugin\Model\CustomRule::$unsupported}),
 * it cannot be enabled again until its expression is rewritten, and its ids are logged.
 *
 * No schema change. Idempotent: a rewritten rule uses none of the operators, and a
 * disabled one is found again and left as it is.
 */
class Migration0022RewriteLegacyExpressionOperators implements MigrationInterface {

	public static function up(): void {
		$rewriter = new LegacyOperatorRewriter();

		self::rewrite_table( Tables::name( Tables::CUSTOM_RULES ), 'custom_rules', false, $rewriter );
		self::rewrite_table( Tables::name( Tables::RATE_LIMITS ), 'rate_limits', true, $rewriter );

		wp_cache_delete( 'custom_rules', DURABL_PREFIX . 'waf' );
		wp_cache_delete( 'active_rate_limit_rules', DURABL_PREFIX . 'waf' );
	}

	/**
	 * Nothing to restore: the rewritten expressions match what the originals matched,
	 * and the operators they replaced no longer compile.
	 */
	public static function down(): void {}

	/**
	 * Rewrite one table's rules; throw when a write fails, so the chain retries.
	 *
	 * @param bool $scoped Whether a row carries an expression only under `scope_type = 'expression'`.
	 */
	private static function rewrite_table( string $table, string $section, bool $scoped, LegacyOperatorRewriter $rewriter ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i; one-time migration.
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT LOWER(HEX(id)) AS id, `enabled`, `expression`' . ( $scoped ? ', `scope_type`' : '' ) . '
				 FROM %i WHERE `expression` LIKE %s OR `expression` LIKE %s OR `expression` LIKE %s',
				$table,
				'%ieq%',
				'%icontains%',
				'%cidr%'
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$now       = (string) current_time( 'mysql', true );
		$rewritten = 0;
		$disabled  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$expression = (string) ( $row['expression'] ?? '' );
			if ( ( $scoped && 'expression' !== ( $row['scope_type'] ?? '' ) ) || ! $rewriter->uses_removed_operator( $expression ) ) {
				continue;
			}

			$id     = (string) $row['id'];
			$update = $rewriter->rewrite( $expression );
			if ( null !== $update ) {
				self::write( $table, $id, 'expression', $update, $now );
				++$rewritten;
				continue;
			}

			$disabled[] = $id;
			if ( ! empty( $row['enabled'] ) ) {
				self::write( $table, $id, 'enabled', 0, $now );
			}
		}

		if ( $rewritten > 0 ) {
			Logger::log_info(
				'Migration0022: rewrote WAF rules that used a removed expression operator.',
				array(
					'section' => $section,
					'count'   => $rewritten,
				)
			);
		}

		if ( array() !== $disabled ) {
			Logger::log_warning(
				'Migration0022: WAF rules use a removed expression operator with no equivalent; they are disabled until their expression is rewritten.',
				array(
					'section' => $section,
					'value'   => implode( ',', $disabled ),
					'count'   => count( $disabled ),
				)
			);
		}
	}

	/**
	 * Write one column of one rule.
	 *
	 * @param string|int $value
	 */
	private static function write( string $table, string $id, string $column, $value, string $now ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table and column via %i; one-time migration.
		$result = $wpdb->query(
			Sql::prepare(
				'UPDATE %i SET %i = ' . ( is_int( $value ) ? '%d' : '%s' ) . ', `updated_at` = %s WHERE `id` = UNHEX(%s)',
				$table,
				$column,
				$value,
				$now,
				$id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false === $result ) {
			throw new \RuntimeException( 'Durabl: failed to rewrite a stored WAF rule expression.' );
		}
	}
}
