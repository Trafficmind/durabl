<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * A page that reported a {@see CspSource}: its path, prefixed with the host on a
 * network, without a query string or fragment.
 */
class CspSourcePage extends Model {

	/** @var int */
	public $id;
	/** @var int */
	public $source_id;
	/** @var string */
	public $page;
	/** @var string */
	public $created_at;

	public function __construct( int $id, int $source_id, string $page, string $created_at ) {
		$this->id         = $id;
		$this->source_id  = $source_id;
		$this->page       = $page;
		$this->created_at = $created_at;
	}

	public static function table_suffix(): string {
		return Tables::CSP_SOURCE_PAGES;
	}

	/**
	 * Hydrate a page from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			(int) $row['source_id'],
			(string) $row['page'],
			(string) ( $row['created_at'] ?? '' )
		);
	}

	/**
	 * The row as stored.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'         => $this->id,
			'source_id'  => $this->source_id,
			'page'       => $this->page,
			'created_at' => $this->created_at,
		);
	}
}
