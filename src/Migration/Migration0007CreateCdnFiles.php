<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;

defined( 'ABSPATH' ) || exit;

/**
 * Local CDN sync state for every static file the URL rewriters can rewrite: the whole
 * `wp-content` tree plus `wp-includes`, classified by path into
 * `source` = uploads/theme/plugin/core/content.
 *
 * **`blog_id` is `0` for everything but uploads.** Core, plugin, theme and content
 * assets belong to the shared tree, so they belong to the network; only
 * `source = 'uploads'` rows have an owning blog, because a subsite's media library
 * lives in its own `uploads/sites/<id>/` subtree.
 *
 * **`rel_path_hash` stays UNIQUE on its own — do not add `blog_id` to that key, and do
 * not add a `blog_id` predicate to the two reads that use it.**
 * `CdnFilesRepository::filter_synced_rel_paths()` and `synced_core_hashes()` run on
 * *every front-end render*, and the path already identifies the owner (a subsite upload
 * carries `sites/<id>/` in it). Worse than the cost: those reads have to see the
 * network's rows, so a `blog_id = <current>` filter would return nothing for core,
 * plugin and theme assets and silently stop rewriting them. The `blog_id` key here
 * exists for one purpose — sweeping a deleted blog's uploads rows.
 *
 * `idx_source_status_hash` is what makes `synced_core_hashes()` index-only — it carries
 * `content_hash` because that read *returns* the hash (the rewriter versions the object
 * key by it), and a column outside the index would turn its range scan into one clustered
 * lookup per core row. The sibling `filter_synced_rel_paths()` needs nothing: it seeks
 * through `uniq_rel_path_hash`, which does not carry `sync_status`, so it reads the row
 * anyway. `idx_sync_status` stays for `count_by_status()`. `attempts` caps the automatic
 * re-transfer retry, `last_scan_token` is how a full scan detects deletions.
 *
 * **`mtime`** is the `filemtime()` the recorded `content_hash` was taken at. Beside `size`
 * it gives {@see \Durabl\Plugin\Service\CdnFileInventoryService::build_row()} the
 * rsync-style quick check (same size **and** same mtime on a `synced` row ⇒ reuse the hash,
 * never open the file), so an hourly auto-sync stops `md5_file()`ing the whole tracked
 * tree. A raw Unix timestamp, compared for equality and never rendered; `0` is unknown —
 * a failed `filemtime()` — and is never fast-pathed.
 *
 * **`remote_key`** is where the file's object actually sits. Keys carry a content
 * fingerprint ({@see \Durabl\Plugin\Tools\Cdn\CdnObjectKey}), so a changed file lands
 * beside its predecessor and the push has to remove what it replaced. Writer bookkeeping
 * only: the public path derives the key from `rel_path` + `content_hash`. Empty means
 * never uploaded.
 */
class Migration0007CreateCdnFiles implements MigrationInterface {

	public static function up(): void {
		$c     = Schema::charset();
		$blog  = '`' . BlogScope::COLUMN . '` bigint unsigned NOT NULL';
		$table = Tables::name( Tables::CDN_FILES );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  {$blog},
			  `rel_path` varchar(1024) NOT NULL DEFAULT '',
			  `rel_path_hash` char(32) NOT NULL,
			  `remote_key` varchar(1024) NOT NULL DEFAULT '',
			  `content_hash` char(32) NOT NULL DEFAULT '',
			  `synced_hash` char(32) NOT NULL DEFAULT '',
			  `size` bigint unsigned NOT NULL DEFAULT 0,
			  `mtime` bigint unsigned NOT NULL DEFAULT 0,
			  `sync_status` varchar(20) NOT NULL DEFAULT 'pending',
			  `attempts` smallint unsigned NOT NULL DEFAULT 0,
			  `source` varchar(20) NOT NULL DEFAULT '',
			  `last_scan_token` varchar(32) NOT NULL DEFAULT '',
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uniq_rel_path_hash` (`rel_path_hash`),
			  KEY `idx_sync_status` (`sync_status`),
			  KEY `idx_source_status_hash` (`source`, `sync_status`, `rel_path_hash`, `content_hash`),
			  KEY `idx_blog_id` (`blog_id`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::CDN_FILES ) );
	}
}
