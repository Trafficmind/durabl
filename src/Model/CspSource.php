<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * A source CSP (Content Security Policy) learning mode recorded: the directive the
 * browser reported it under (`script-src-elem`, `frame-src`, …, not the card row it
 * belongs to) and the source as the collector built it. `dismissed` is the
 * administrator's decision; whether the source is allowed is read from the policy.
 */
class CspSource extends Model {

	/** @var int */
	public $id;
	/** @var string */
	public $directive;
	/** @var string */
	public $source;
	/** @var bool */
	public $dismissed;
	/** @var string */
	public $created_at;

	public function __construct( int $id, string $directive, string $source, bool $dismissed, string $created_at ) {
		$this->id         = $id;
		$this->directive  = $directive;
		$this->source     = $source;
		$this->dismissed  = $dismissed;
		$this->created_at = $created_at;
	}

	public static function table_suffix(): string {
		return Tables::CSP_SOURCES;
	}

	/**
	 * Hydrate a source from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			(string) $row['directive'],
			(string) $row['source'],
			! empty( $row['dismissed'] ),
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
			'directive'  => $this->directive,
			'source'     => $this->source,
			'dismissed'  => $this->dismissed,
			'created_at' => $this->created_at,
		);
	}
}
