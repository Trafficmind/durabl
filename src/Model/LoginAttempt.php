<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class LoginAttempt extends Model {

	public const STATUS_SUCCESS = 'success';
	public const STATUS_FAILED  = 'failed';

	public const STATUSES = array( self::STATUS_SUCCESS, self::STATUS_FAILED );

	/** @var int */
	public $id;
	/** @var string */
	public $status;
	/** @var string */
	public $username;
	/** @var string */
	public $ip;
	/** @var string */
	public $country;
	/** @var string */
	public $site;
	/** @var string */
	public $origin;
	/** @var string */
	public $created_at;
	/** @var bool */
	public $credential_failure;
	/** @var string */
	public $reason;
	/** @var string */
	public $user_agent;

	public function __construct(
		int $id,
		string $status,
		string $username,
		string $ip,
		string $country,
		string $site,
		string $created_at,
		string $origin = '',
		bool $credential_failure = false,
		string $reason = '',
		string $user_agent = ''
	) {
		$this->id                 = $id;
		$this->status             = $status;
		$this->username           = $username;
		$this->ip                 = $ip;
		$this->country            = $country;
		$this->site               = $site;
		$this->created_at         = $created_at;
		$this->origin             = $origin;
		$this->credential_failure = $credential_failure;
		$this->reason             = $reason;
		$this->user_agent         = $user_agent;
	}

	public static function table_suffix(): string {
		return 'login_attempts';
	}

	/**
	 * Hydrate a login attempt from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			(string) $row['status'],
			(string) $row['username'],
			(string) $row['ip'],
			(string) $row['country'],
			(string) $row['site'],
			(string) $row['created_at'],
			(string) ( $row['origin'] ?? '' ),
			! empty( $row['credential_failure'] ),
			(string) ( $row['reason'] ?? '' ),
			(string) ( $row['user_agent'] ?? '' )
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'         => $this->id,
			'status'     => $this->status,
			'username'   => $this->username,
			'ip'         => $this->ip,
			'country'    => $this->country,
			'site'       => $this->site,
			'created_at' => $this->created_at,
			// The lockout this failure installed, e.g. `shared_bruteforce`; empty when none.
			'reason'     => $this->reason,
		);
	}
}
