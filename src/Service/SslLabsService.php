<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The SSL Health check: assesses this installation's own host with Qualys SSL Labs
 * API v3, called from this server.
 *
 * The host is always {@see self::host()}, never taken from the caller. SSL Labs'
 * `info` messages are fetched before any assessment starts, so the screen can show
 * them first. {@see self::start()} starts an assessment; {@see self::state()}, the
 * screen's read, advances a running one by one upstream call per
 * {@see self::POLL_INTERVAL}. A finished assessment is reduced by
 * {@see SslLabsReport} and kept until the next one finishes. The assessment and the
 * report record their host and are shown only while it is still the current one.
 * The report also records who served the host when it finished
 * ({@see self::served_by()}), since the certificate it describes belongs to that moment.
 */
class SslLabsService {

	public const API_BASE   = 'https://api.ssllabs.com/api/v3/';
	public const TERMS_URL  = 'https://www.ssllabs.com/about/terms.html';
	public const REPORT_URL = 'https://www.ssllabs.com/ssltest/analyze.html';

	/** The assessment in flight, or the one that failed. */
	public const OPTION_ASSESSMENT = DURABL_PREFIX . 'ssl_labs_assessment';

	/** The last finished assessment, reduced by {@see SslLabsReport::from_host()}. */
	public const OPTION_REPORT = DURABL_PREFIX . 'ssl_labs_report';

	/** The `messages` of the last `info` answer, shown before any assessment is requested. */
	public const INFO_TRANSIENT = DURABL_PREFIX . 'ssl_labs_info';

	/** Set while a failed `info` call is not retried by a screen read. */
	public const INFO_FAILED_TRANSIENT = DURABL_PREFIX . 'ssl_labs_info_failed';

	public const STATUS_RUNNING = 'running';
	public const STATUS_ERROR   = 'error';

	public const SERVED_BY_EDGE   = 'edge';
	public const SERVED_BY_ORIGIN = 'origin';

	private const POLL_INTERVAL = 10;
	private const STALE_AFTER   = 15 * MINUTE_IN_SECONDS;
	private const TIMEOUT       = 20;
	private const MAX_BYTES     = 4194304;
	private const INFO_TIMEOUT  = 10;
	private const INFO_TTL      = HOUR_IN_SECONDS;
	private const INFO_RETRY    = 5 * MINUTE_IN_SECONDS;

	/** Hosts SSL Labs cannot reach from the internet. */
	private const PRIVATE_SUFFIXES = array( '.localhost', '.local', '.test', '.example', '.invalid', '.internal', '.lan', '.home.arpa' );

	/**
	 * What the SSL/TLS screen renders: the host, SSL Labs' messages, the running
	 * assessment and the last report. Advances a running assessment first.
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		$host = self::host();

		// A record taken for another host is not this host's.
		$assessment = self::assessment();
		if ( null !== $assessment && $assessment['host'] !== $host ) {
			$assessment = null;
		}

		if ( null !== $assessment && self::STATUS_RUNNING === $assessment['status'] ) {
			$assessment = $this->advance( $assessment );
		}

		$report = self::report();
		if ( null !== $report && ( $report['host'] ?? '' ) !== $host ) {
			$report = null;
		}

		$available = self::assessable( $host );
		$messages  = $available ? $this->messages() : null;

		return array(
			'host'       => $host,
			'available'  => $available,
			'messages'   => null !== $messages ? $messages : array(),
			'assessment' => null !== $assessment ? array(
				'status'     => $assessment['status'],
				'progress'   => $assessment['progress'],
				'started_at' => gmdate( 'c', $assessment['started_at'] ),
			) : null,
			'report'     => $report,
			'terms_url'  => self::TERMS_URL,
			// Opening the link neither lists the site publicly nor starts a public assessment.
			'report_url' => add_query_arg(
				array(
					'd'           => rawurlencode( $host ),
					'hideResults' => 'on',
					'fromCache'   => 'on',
				),
				self::REPORT_URL
			),
		);
	}

	/**
	 * Ask SSL Labs for a fresh assessment of this installation's host.
	 *
	 * @return array<string, mixed>|\WP_Error The new state.
	 */
	public function start() {
		$host = self::host();
		if ( ! self::assessable( $host ) ) {
			return ApiError::precondition(
				'ssl_labs_host_private',
				__( 'SSL Labs can only check a site that is reachable from the internet', 'durabl' )
			);
		}

		$current = self::assessment();
		if ( null !== $current && self::STATUS_RUNNING === $current['status'] && $current['host'] === $host ) {
			return $this->state();
		}

		// SSL Labs asks for its `info` messages to be shown before an assessment.
		if ( null === $this->messages( true ) ) {
			return self::unavailable();
		}

		$result = $this->analyze( $host, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$this->record(
			array(
				'host'       => $host,
				'status'     => self::STATUS_RUNNING,
				'progress'   => 0,
				'started_at' => time(),
				'polled_at'  => time(),
			),
			$result
		);

		return $this->state();
	}

	/**
	 * Who answered for this host when the assessment finished: the edge, the origin,
	 * or null when that cannot be told. A domain still being checked or half
	 * delegated may be served by either, and a lapsed or unlinked zone can keep
	 * answering at the edge, so only an assigned host and one with no zone, or a
	 * zone not routed at all, give an answer.
	 */
	private static function served_by(): ?string {
		$status = DomainState::status();

		if ( DomainState::STATUS_ASSIGNED === $status ) {
			return self::SERVED_BY_EDGE;
		}

		if ( DomainState::STATUS_UNASSIGNED === $status || DomainState::BINDING_NONE === DomainState::binding() ) {
			return self::SERVED_BY_ORIGIN;
		}

		return null;
	}

	/** The host SSL Labs assesses: the host of `network_home_url()`, lowercased. */
	public static function host(): string {
		return strtolower( (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) );
	}

	/** Whether SSL Labs can reach this host from the internet at all. */
	public static function assessable( string $host ): bool {
		if ( '' === $host || false === strpos( $host, '.' ) || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		foreach ( self::PRIVATE_SUFFIXES as $suffix ) {
			if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * One poll of the running assessment, at most once per {@see self::POLL_INTERVAL}.
	 *
	 * The poll time is stored before the upstream call, so a concurrent read usually
	 * finds the window taken; it is not a lock. An assessment older than
	 * {@see self::STALE_AFTER} fails only when this poll does not finish it, since
	 * one nobody polled may already be finished upstream.
	 *
	 * @param array<string, mixed> $assessment
	 * @return array<string, mixed>|null The assessment after the poll, null once it finished.
	 */
	private function advance( array $assessment ): ?array {
		if ( time() - $assessment['polled_at'] < self::POLL_INTERVAL ) {
			return $assessment;
		}

		$assessment['polled_at'] = time();
		NetworkOptions::update( self::OPTION_ASSESSMENT, $assessment, false );

		$result = $this->analyze( $assessment['host'], false );

		// A busy or briefly unreachable service is retried on the next poll.
		$after = is_wp_error( $result ) ? $assessment : $this->record( $assessment, $result );

		if ( null !== $after && self::STATUS_RUNNING === $after['status'] && time() - $after['started_at'] > self::STALE_AFTER ) {
			Logger::log_warning( 'SSL Labs assessment abandoned.', array( 'reason' => 'no result within ' . self::STALE_AFTER . 's' ) );

			return $this->fail( $after );
		}

		return $after;
	}

	/**
	 * Fold one `analyze` answer into the stored assessment and report.
	 *
	 * @param array<string, mixed> $assessment
	 * @param array<string, mixed> $host_object SSL Labs `Host` object.
	 * @return array<string, mixed>|null The assessment still to show, null when finished.
	 */
	private function record( array $assessment, array $host_object ): ?array {
		$status = (string) ( $host_object['status'] ?? '' );

		if ( 'READY' === $status ) {
			$report = SslLabsReport::from_host( $host_object );

			if ( null === $report ) {
				Logger::log_warning( 'SSL Labs assessment unusable.', array( 'reason' => 'no endpoint finished' ) );

				return $this->fail( $assessment );
			}

			// The host as {@see self::host()} spells it, which state() compares with.
			$report = array(
				'host'      => $assessment['host'],
				'served_by' => self::served_by(),
			) + $report;
			NetworkOptions::update( self::OPTION_REPORT, $report, false );
			NetworkOptions::delete( self::OPTION_ASSESSMENT );

			return null;
		}

		if ( 'ERROR' === $status ) {
			Logger::log_warning(
				'SSL Labs assessment failed.',
				array( 'message' => substr( (string) ( $host_object['statusMessage'] ?? '' ), 0, 300 ) )
			);

			return $this->fail( $assessment );
		}

		$assessment['progress'] = self::progress( $host_object );
		NetworkOptions::update( self::OPTION_ASSESSMENT, $assessment, false );

		return $assessment;
	}

	/**
	 * Mark the assessment failed; it stays on screen until the next start.
	 *
	 * @param array<string, mixed> $assessment
	 * @return array<string, mixed>
	 */
	private function fail( array $assessment ): array {
		$assessment['status'] = self::STATUS_ERROR;
		NetworkOptions::update( self::OPTION_ASSESSMENT, $assessment, false );

		return $assessment;
	}

	/**
	 * SSL Labs' `info` messages, cached for {@see self::INFO_TTL}. After a failure a
	 * screen read does not retry for {@see self::INFO_RETRY}.
	 *
	 * @param bool $retry_failed Call again even within the failure window.
	 * @return array<int, string>|null Null when the call failed.
	 */
	private function messages( bool $retry_failed = false ): ?array {
		$cached = get_site_transient( self::INFO_TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		if ( ! $retry_failed && false !== get_site_transient( self::INFO_FAILED_TRANSIENT ) ) {
			return null;
		}

		$messages = $this->fetch_messages();

		if ( null === $messages ) {
			set_site_transient( self::INFO_FAILED_TRANSIENT, 1, self::INFO_RETRY );

			return null;
		}

		delete_site_transient( self::INFO_FAILED_TRANSIENT );
		set_site_transient( self::INFO_TRANSIENT, $messages, self::INFO_TTL );

		return $messages;
	}

	/**
	 * One `info` call.
	 *
	 * @return array<int, string>|null Null when the call failed.
	 */
	private function fetch_messages(): ?array {
		$response = self::get( self::API_BASE . 'info', self::INFO_TIMEOUT );

		if ( null !== self::transport_failure( $response, 'info' ) ) {
			return null;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! is_array( $body ) ) {
			Logger::log_warning( 'SSL Labs info request failed.', array( 'status' => (int) wp_remote_retrieve_response_code( $response ) ) );

			return null;
		}

		$messages = array();
		foreach ( (array) ( $body['messages'] ?? array() ) as $message ) {
			if ( is_string( $message ) && '' !== trim( $message ) ) {
				$messages[] = trim( $message );
			}
		}

		return $messages;
	}

	/**
	 * One `analyze` call: start a fresh assessment, or read the one in progress.
	 *
	 * @return array<string, mixed>|\WP_Error SSL Labs `Host` object.
	 */
	private function analyze( string $host, bool $start_new ) {
		$args = array(
			'host'    => $host,
			'all'     => 'done',
			'publish' => 'off',
		);
		if ( $start_new ) {
			$args['startNew'] = 'on';
		}

		$response = self::get( add_query_arg( $args, self::API_BASE . 'analyze' ), self::TIMEOUT );

		$failure = self::transport_failure( $response, 'analyze' );
		if ( null !== $failure ) {
			return $failure;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( 429 === $status ) {
			return ApiError::rate_limited(
				'ssl_labs_busy',
				__( 'SSL Labs is limiting new assessments right now. Try again in a few minutes.', 'durabl' )
			);
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $status || ! is_array( $body ) ) {
			Logger::log_warning( 'SSL Labs assessment request failed.', array( 'status' => $status ) );

			return 400 === $status
				? ApiError::unprocessable(
					'ssl_labs_host_rejected',
					__( 'SSL Labs could not assess this site\'s address', 'durabl' )
				)
				: self::unavailable();
		}

		return $body;
	}

	/**
	 * One GET to SSL Labs: no redirects, a capped body, the plugin's user agent.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function get( string $url, int $timeout ) {
		return wp_safe_remote_get(
			$url,
			array(
				'timeout'             => $timeout,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => 'Durabl/' . DURABL_PLUGIN_VERSION,
			)
		);
	}

	/**
	 * A failed transport or a service-side outage, or null for an answer to read.
	 *
	 * @param array<string, mixed>|\WP_Error $response
	 */
	private static function transport_failure( $response, string $call ): ?\WP_Error {
		if ( is_wp_error( $response ) ) {
			Logger::log_warning( 'SSL Labs unreachable.', array( 'call' => $call ) );

			return self::unavailable();
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( $status >= 500 ) {
			Logger::log_warning(
				'SSL Labs unavailable.',
				array(
					'call'   => $call,
					'status' => $status,
				)
			);

			return self::unavailable();
		}

		return null;
	}

	/**
	 * Overall progress across the host's endpoints, 0–100.
	 *
	 * @param array<string, mixed> $host_object
	 */
	private static function progress( array $host_object ): int {
		$endpoints = isset( $host_object['endpoints'] ) && is_array( $host_object['endpoints'] ) ? $host_object['endpoints'] : array();
		if ( array() === $endpoints ) {
			return 0;
		}

		$sum = 0;
		foreach ( $endpoints as $endpoint ) {
			$sum += 'Ready' === ( $endpoint['statusMessage'] ?? '' ) ? 100 : max( 0, (int) ( $endpoint['progress'] ?? 0 ) );
		}

		return (int) min( 99, round( $sum / count( $endpoints ) ) );
	}

	/**
	 * The assessment in flight or the one that failed, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function assessment(): ?array {
		$assessment = NetworkOptions::get( self::OPTION_ASSESSMENT, null );

		if ( ! is_array( $assessment ) || ! in_array( $assessment['status'] ?? '', array( self::STATUS_RUNNING, self::STATUS_ERROR ), true ) ) {
			return null;
		}

		return array(
			'host'       => (string) ( $assessment['host'] ?? '' ),
			'status'     => $assessment['status'],
			'progress'   => (int) ( $assessment['progress'] ?? 0 ),
			'started_at' => (int) ( $assessment['started_at'] ?? 0 ),
			'polled_at'  => (int) ( $assessment['polled_at'] ?? 0 ),
		);
	}

	/**
	 * The last finished report, or null before the first one.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function report(): ?array {
		$report = NetworkOptions::get( self::OPTION_REPORT, null );

		return is_array( $report ) ? $report : null;
	}

	private static function unavailable(): \WP_Error {
		return ApiError::external_unavailable(
			'ssl_labs_unavailable',
			__( 'SSL Labs is not available right now. Try again in a few minutes.', 'durabl' )
		);
	}
}
