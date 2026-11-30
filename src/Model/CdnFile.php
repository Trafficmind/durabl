<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * One tracked static file in a CDN target directory.
 *
 * `sync_status` is the change-tracking state machine:
 *   - `pending`  — new file, never pushed to the CDN API (needs upload).
 *   - `uploaded` — the bytes are on the storage (`remote_key`), but the data centers have
 *                  not confirmed a refresh since, so the edge may not serve them yet. The
 *                  URL rewriter keeps such a file on the origin; the push's confirmation
 *                  moves it to `synced` ({@see \Durabl\Plugin\Service\CdnEdgeConfirmation}).
 *                  `synced_hash` stays empty until then, so a scan never reads the
 *                  unconfirmed copy as the one the edge serves.
 *   - `synced`   — pushed, confirmed by the edge and unchanged since
 *                  (`content_hash === synced_hash`).
 *   - `modified` — was synced, but the file changed since (needs re-upload).
 *   - `failed`   — an upload attempt failed; still needs upload (`synced_hash`
 *                  never caught up). Distinct from `pending`/`modified` so the
 *                  re-transfer cycle can target just the files that stuck, and so
 *                  the Control tab can surface a real "failed" count. A `failed`
 *                  file that disappears is hard-deleted like `pending` (it was
 *                  never pushed, nothing to remove upstream). `attempts` counts the
 *                  consecutive failures so the auto retry can give up on a file the
 *                  target permanently rejects (see the repository's attempt cap).
 *   - `deleted`  — gone from disk after having been synced (needs a delete on the
 *                  API). A `pending` file that disappears is hard-deleted instead,
 *                  since it was never pushed.
 *   - `origin`   — a file served from the origin on purpose: a script that loads files
 *                  relative to its own address, which the fingerprinted object keys do not
 *                  hold, or that is too large to check
 *                  ({@see \Durabl\Plugin\Tools\Cdn\CdnScriptLoaderDetector}), or a
 *                  stylesheet whose references could not be rewritten
 *                  ({@see \Durabl\Plugin\Service\CdnCssRewriter}). It holds no
 *                  object on the storage (`remote_key` and `synced_hash` are empty), so
 *                  the URL rewriter never points at it and a file that disappears is
 *                  hard-deleted like `pending`.
 */
class CdnFile extends Model {

	const STATUS_PENDING  = 'pending';
	const STATUS_UPLOADED = 'uploaded';
	const STATUS_SYNCED   = 'synced';
	const STATUS_MODIFIED = 'modified';
	const STATUS_FAILED   = 'failed';
	const STATUS_DELETED  = 'deleted';
	const STATUS_ORIGIN   = 'origin';

	const SOURCE_UPLOADS = 'uploads';
	const SOURCE_THEME   = 'theme';
	const SOURCE_PLUGIN  = 'plugin';
	// `wp-includes` (WP core assets served via `includes_url`).
	const SOURCE_CORE = 'core';
	// Anything under `wp-content` that is not uploads/theme/plugin (mu-plugins,
	// languages, drop-ins, root files).
	const SOURCE_CONTENT = 'content';

	/** @var int */
	public $id;
	/** @var string */
	public $rel_path;
	/** @var string */
	public $content_hash;
	/** @var string */
	public $synced_hash;
	/** @var int */
	public $size;
	/** @var string */
	public $sync_status;
	/** @var int */
	public $attempts;
	/** @var string */
	public $source;
	/** @var string */
	public $created_at;
	/** @var string */
	public $updated_at;
	/** @var string */
	public $remote_key = '';

	public function __construct(
		int $id,
		string $rel_path,
		string $content_hash,
		string $synced_hash,
		int $size,
		string $sync_status,
		int $attempts,
		string $source,
		string $created_at,
		string $updated_at,
		string $remote_key = ''
	) {
		$this->id           = $id;
		$this->rel_path     = $rel_path;
		$this->content_hash = $content_hash;
		$this->synced_hash  = $synced_hash;
		$this->size         = $size;
		$this->sync_status  = $sync_status;
		$this->attempts     = $attempts;
		$this->source       = $source;
		$this->created_at   = $created_at;
		$this->updated_at   = $updated_at;
		/**
		 * Where this file's object currently sits on the CDN storage. The key carries a
		 * content fingerprint ({@see \Durabl\Plugin\Tools\Cdn\CdnObjectKey}), so the
		 * push needs it to remove what it replaces. Empty means never uploaded, or
		 * uploaded under the legacy un-versioned layout — whose key *was* `rel_path`.
		 */
		$this->remote_key = $remote_key;
	}

	public static function table_suffix(): string {
		return 'cdn_files';
	}

	/**
	 * Hydrate a CDN file record from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			(string) $row['rel_path'],
			(string) $row['content_hash'],
			(string) $row['synced_hash'],
			(int) $row['size'],
			(string) $row['sync_status'],
			(int) ( $row['attempts'] ?? 0 ),
			(string) $row['source'],
			(string) $row['created_at'],
			(string) $row['updated_at'],
			(string) ( $row['remote_key'] ?? '' )
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'           => $this->id,
			'rel_path'     => $this->rel_path,
			'content_hash' => $this->content_hash,
			'synced_hash'  => $this->synced_hash,
			'size'         => $this->size,
			'sync_status'  => $this->sync_status,
			'attempts'     => $this->attempts,
			'source'       => $this->source,
			'created_at'   => $this->created_at,
			'updated_at'   => $this->updated_at,
		);
	}
}
