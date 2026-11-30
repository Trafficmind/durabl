<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * One `action_logs` record: a request that caused one or more events, who made it and
 * what was requested.
 */
class ActionLog extends Model {

	/** @var int */
	public $id = 0;
	/** @var int */
	public $user_id = 0;
	/** @var string */
	public $email = '';
	/** @var string */
	public $ip = '';
	/** @var string */
	public $method = '';
	/** @var string */
	public $host = '';
	/** @var string */
	public $path = '';
	/** @var string */
	public $request_action = '';
	/** @var string */
	public $content_type = '';
	/** @var string */
	public $referer = '';
	/** @var int */
	public $http_status = 0;
	/** @var string */
	public $role = '';
	/** @var string */
	public $login_method = '';
	/** @var string */
	public $country = '';
	/** @var string */
	public $user_agent = '';
	/** @var mixed[] */
	public $params = array();
	/** @var string */
	public $origin = '';
	/** @var string */
	public $created_at = '';
	/** @var ActionLogEvent[] */
	public $events = array();

	public static function table_suffix(): string {
		return 'action_logs';
	}

	/**
	 * Hydrate a record from a database row. Its events are attached by the repository.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		$log = new self();

		$log->id             = (int) $row['id'];
		$log->user_id        = (int) $row['user_id'];
		$log->email          = (string) $row['email'];
		$log->ip             = (string) $row['ip'];
		$log->method         = (string) $row['method'];
		$log->host           = (string) $row['host'];
		$log->path           = (string) $row['path'];
		$log->request_action = (string) $row['request_action'];
		$log->content_type   = (string) $row['content_type'];
		$log->referer        = (string) $row['referer'];
		$log->http_status    = (int) $row['http_status'];
		$log->role           = (string) $row['role'];
		$log->login_method   = (string) $row['login_method'];
		$log->country        = (string) $row['country'];
		$log->user_agent     = (string) $row['user_agent'];
		$log->origin         = (string) ( $row['origin'] ?? '' );
		$log->created_at     = (string) $row['created_at'];

		$params      = json_decode( (string) $row['params'], true );
		$log->params = is_array( $params ) ? $params : array();

		return $log;
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'             => $this->id,
			'user_id'        => $this->user_id,
			'email'          => $this->email,
			'ip'             => $this->ip,
			'method'         => $this->method,
			'host'           => $this->host,
			'path'           => $this->path,
			'request_action' => $this->request_action,
			'content_type'   => $this->content_type,
			'referer'        => $this->referer,
			'http_status'    => $this->http_status,
			'role'           => $this->role,
			'login_method'   => $this->login_method,
			'country'        => $this->country,
			'user_agent'     => $this->user_agent,
			'params'         => $this->params,
			'origin'         => $this->origin,
			'created_at'     => $this->created_at,
			'events'         => $this->events,
		);
	}
}
