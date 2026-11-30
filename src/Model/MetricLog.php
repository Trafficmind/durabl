<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * Row model for durabl_metric_logs.
 *
 * One row per page load. Timing fields (page_load_time … processing_time) come from
 * Navigation Timing (beacon eventType=1). Web-vitals fields (lcp … cls) come from
 * Core Web Vitals observers (beacon eventType=3). Both events share the same request_id
 * and are merged via INSERT IGNORE + UPDATE in the repository layer.
 *
 * Dimension column names (country, browser, os, device_type, referer) follow the same
 * convention as durabl_request_logs. All timing values are in milliseconds;
 * cls is a dimensionless score.
 */
class MetricLog extends Model {

	/** @var string */
	public $request_id;
	/** @var string */
	public $uri;
	/** @var string */
	public $host;
	/** @var string */
	public $referer;
	/** @var string */
	public $country;
	/** @var string */
	public $browser;
	/** @var string */
	public $os;
	/** @var string */
	public $device_type;
	/** @var float|null */
	public $page_load_time;
	/** @var float|null */
	public $request_time;
	/** @var float|null */
	public $response_time;
	/** @var float|null */
	public $processing_time;
	/** @var float|null */
	public $lcp;
	/** @var string|null */
	public $lcp_element;
	/** @var float|null */
	public $inp;
	/** @var string|null */
	public $inp_element;
	/** @var float|null */
	public $cls;
	/** @var string */
	public $created_at;

	public static function table_suffix(): string {
		return 'metric_logs';
	}

	/**
	 * Hydrate a page-load performance metric record from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		$m              = new self();
		$m->request_id  = bin2hex( (string) $row['request_id'] );
		$m->uri         = (string) $row['uri'];
		$m->host        = (string) $row['host'];
		$m->referer     = (string) $row['referer'];
		$m->country     = (string) $row['country'];
		$m->browser     = (string) $row['browser'];
		$m->os          = (string) $row['os'];
		$m->device_type = (string) $row['device_type'];

		$m->page_load_time  = isset( $row['page_load_time'] ) ? (float) $row['page_load_time'] : null;
		$m->request_time    = isset( $row['request_time'] ) ? (float) $row['request_time'] : null;
		$m->response_time   = isset( $row['response_time'] ) ? (float) $row['response_time'] : null;
		$m->processing_time = isset( $row['processing_time'] ) ? (float) $row['processing_time'] : null;

		$m->lcp         = isset( $row['lcp'] ) ? (float) $row['lcp'] : null;
		$m->lcp_element = isset( $row['lcp_element'] ) ? (string) $row['lcp_element'] : null;
		$m->inp         = isset( $row['inp'] ) ? (float) $row['inp'] : null;
		$m->inp_element = isset( $row['inp_element'] ) ? (string) $row['inp_element'] : null;
		$m->cls         = isset( $row['cls'] ) ? (float) $row['cls'] : null;

		$m->created_at = (string) $row['created_at'];
		return $m;
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'request_id'      => $this->request_id,
			'uri'             => $this->uri,
			'host'            => $this->host,
			'referer'         => $this->referer,
			'country'         => $this->country,
			'browser'         => $this->browser,
			'os'              => $this->os,
			'device_type'     => $this->device_type,
			'page_load_time'  => $this->page_load_time,
			'request_time'    => $this->request_time,
			'response_time'   => $this->response_time,
			'processing_time' => $this->processing_time,
			'lcp'             => $this->lcp,
			'lcp_element'     => $this->lcp_element,
			'inp'             => $this->inp,
			'inp_element'     => $this->inp_element,
			'cls'             => $this->cls,
			'created_at'      => $this->created_at,
		);
	}
}
