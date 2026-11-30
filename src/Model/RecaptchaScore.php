<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * One counter of `recaptcha_scores`: how many scored submissions of one form landed in
 * one score bucket on one UTC day.
 *
 * An aggregate: no row names a visitor, an account or an address.
 */
class RecaptchaScore extends Model {

	/** @var string */
	public $day;
	/** @var string */
	public $form;
	/** @var int */
	public $bucket;
	/** @var int */
	public $hits;

	public function __construct(
		string $day,
		string $form,
		int $bucket,
		int $hits
	) {
		$this->day    = $day;
		$this->form   = $form;
		$this->bucket = $bucket;
		$this->hits   = $hits;
	}

	public static function table_suffix(): string {
		return 'recaptcha_scores';
	}

	/**
	 * Hydrate a reCAPTCHA score counter from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(string) ( $row['day'] ?? '' ),
			(string) ( $row['form'] ?? '' ),
			(int) ( $row['bucket'] ?? 0 ),
			(int) ( $row['hits'] ?? 0 )
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'day'    => $this->day,
			'form'   => $this->form,
			'bucket' => $this->bucket,
			'hits'   => $this->hits,
		);
	}
}
