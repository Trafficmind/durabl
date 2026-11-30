<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PerformanceConnection;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Service\PerformanceCredential;
use Durabl\Plugin\Service\PerformanceHostVerification;

defined( 'ABSPATH' ) || exit;

/**
 * The Performance screen's REST surface (`/performance*`).
 *
 * The benchmark is free: every route is open to the site's administrator on any
 * plan, with or without an account, except the two tracked-URL writes, which need
 * the `performance` capability (tracked performance URLs) and network reach. The
 * calls go out under the installation's account token while connected and its
 * restricted key otherwise ({@see PerformanceCredential},
 * {@see PerformanceConnection}); no route needs a connected domain. A run and a
 * tracked URL target this blog's own `home_url()`, after the panel verified the
 * host ({@see PerformanceHostVerification}).
 */
class PerformanceController extends RestController {
	use MapsApiException;

	/** The statuses a benchmark run can be in, as the panel reports them. */
	private const RUN_STATUSES = array( 'waiting', 'in_process', 'success', 'error' );

	/** The columns the panel sorts the run history by. */
	private const LIST_SORTS = array( 'created_time', 'source', 'status', 'score' );

	/** The columns the panel sorts the one-row-per-URL history by. */
	private const GROUPED_SORTS = array( 'created_time', 'source', 'status', 'runs_count', 'score' );

	/** The sort directions the panel accepts. */
	private const SORT_ORDERS = array( 'asc', 'desc' );

	/** The most rows one history page carries. */
	private const PAGE_MAX = 100;

	/** The furthest row a history page may start at. */
	private const START_MAX = 1000000;

	/** The first instant the panel refuses as `since`: 9999-01-01T00:00:00Z. */
	private const SINCE_MAX = 253370764800;

	/** @var PerformanceConnection */
	private $connection;
	/** @var PerformanceCredential */
	private $credential;
	/** @var PerformanceHostVerification */
	private $hosts;

	public function __construct( PerformanceConnection $connection, PerformanceCredential $credential, PerformanceHostVerification $hosts ) {
		parent::__construct();
		$this->rest_base  = 'performance';
		$this->connection = $connection;
		$this->credential = $credential;
		$this->hosts      = $hosts;
	}

	public function register_routes(): void {
		// Runs consume the owner's monthly quota, but the target is never the
		// caller's to choose: `enqueue()` builds it from this blog's own
		// `home_url()` and an optional path out of this blog's own content, so a
		// benchmark started on a subsite can only ever measure that subsite. That is
		// what lets the page stay the blog administrator's — the shared quota is the
		// panel's own rate limiter to defend. No plan is needed: the benchmark is free.
		$site = $this->require_all();
		// Tracked URLs are the paid part, and budgeted per installation, not per
		// blog: the panel caps the whole network at a handful, so adding or removing
		// one spends or frees a budget every other blog shares.
		$network = $this->require_all( Scope::requires( Scope::NETWORK ), AccessGate::require_feature( FeaturesState::PERFORMANCE ) );
		$id_arg  = array(
			'type'              => 'integer',
			'required'          => true,
			'sanitize_callback' => 'absint',
			'validate_callback' => function ( $value ) {
				return is_numeric( $value ) && (int) $value > 0;
			},
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'enqueue' ),
					'permission_callback' => $site,
					'args'                => array(
						'path' => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => array( $this, 'sanitize_path' ),
						),
					),
				),
			)
		);

		$history_args = array(
			'_start' => array(
				'type'              => 'integer',
				'required'          => false,
				'default'           => 0,
				'sanitize_callback' => 'absint',
			),
			'_end'   => array(
				'type'              => 'integer',
				'required'          => false,
				'default'           => 10,
				'sanitize_callback' => 'absint',
			),
			'_order' => array(
				'type'              => 'string',
				'required'          => false,
				'validate_callback' => array( $this, 'validate_sort_order' ),
			),
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/list',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_list' ),
					'permission_callback' => $site,
					'args'                => array_merge(
						$history_args,
						array(
							'url'    => array(
								'type'              => 'string',
								'required'          => false,
								'validate_callback' => array( $this, 'validate_run_url' ),
							),
							'status' => array(
								'type'              => 'string',
								'required'          => false,
								'validate_callback' => array( $this, 'validate_run_statuses' ),
							),
							'since'  => array(
								'type'              => 'string',
								'required'          => false,
								'validate_callback' => array( $this, 'validate_since' ),
							),
							'_sort'  => array(
								'type'              => 'string',
								'required'          => false,
								'validate_callback' => array( $this, 'validate_list_sort' ),
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/grouped',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_grouped' ),
					'permission_callback' => $site,
					'args'                => array_merge(
						$history_args,
						array(
							'_sort' => array(
								'type'              => 'string',
								'required'          => false,
								'validate_callback' => array( $this, 'validate_grouped_sort' ),
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/paths',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_paths' ),
					'permission_callback' => $site,
					'args'                => array(
						'search' => array(
							'type'     => 'string',
							'required' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/raw',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_raw' ),
					'permission_callback' => $site,
					'args'                => array( 'id' => $id_arg ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/usage',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_usage' ),
					'permission_callback' => $site,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/report',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_report' ),
					'permission_callback' => $site,
					'args'                => array( 'id' => $id_arg ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/delivery',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_delivery' ),
					'permission_callback' => $site,
					'args'                => array( 'id' => $id_arg ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/tracked',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_tracked' ),
					'permission_callback' => $site,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_tracked' ),
					'permission_callback' => $network,
					'args'                => array(
						'path' => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => array( $this, 'sanitize_path' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/tracked/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_tracked' ),
					'permission_callback' => $network,
					'args'                => array( 'id' => $id_arg ),
				),
			)
		);
	}

	/**
	 * Enqueue a benchmark for this site. The platform resolves and
	 * SSRF-guards the URL server-side, so we send the canonical site_url. An
	 * optional path benchmarks a specific page instead of the home page. The host is
	 * verified first ({@see PerformanceHostVerification::with_verified_host()}).
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function enqueue( $request ) {
		$resource = $this->upstream(
			function () use ( $request ): array {
				return $this->hosts->with_verified_host(
					function () use ( $request ): array {
						return $this->connection->performance_scan( $this->benchmark_payload( $request ) );
					}
				);
			},
			'performance_benchmark_failed',
			'Performance benchmark enqueue'
		);
		if ( is_wp_error( $resource ) ) {
			return $resource;
		}

		return new \WP_REST_Response( $resource, 202 );
	}

	/**
	 * One panel call of this surface: refused before it goes out while there is no
	 * credential to send ({@see PerformanceCredential::unavailable()}, which registers
	 * the restricted key on this administrator's request when it needs registering),
	 * and its failure mapped onto the screen's answer ({@see self::upstream_error()}).
	 *
	 * @template T of array
	 * @param callable(): T $call
	 * @return T|\WP_Error
	 */
	private function upstream( callable $call, string $code, string $context ) {
		$unavailable = $this->credential->unavailable();
		if ( null !== $unavailable ) {
			return $unavailable;
		}

		try {
			return $call();
		} catch ( ApiException $e ) {
			return $this->upstream_error( $e, $code, $context );
		}
	}

	/**
	 * A failed panel call as the screen's answer: the key's state when a 401 left it
	 * unusable, one sentence for a host the panel could not verify, and the shared
	 * mapping ({@see MapsApiException}) for everything else.
	 */
	private function upstream_error( ApiException $e, string $code, string $context ): \WP_Error {
		$refused = $this->credential->refused( $e );
		if ( null !== $refused ) {
			return $refused;
		}

		if ( PerformanceHostVerification::is_host_refusal( $e ) ) {
			Logger::log_warning(
				$context . ': the service could not verify this site\'s address.',
				array(
					'status' => $e->status,
					'type'   => $e->type,
				)
			);

			return ApiError::from_upstream(
				$e,
				'performance_host_not_verified',
				__( 'Trafficmind could not confirm that this site answers at its own address, so the request was not sent. Check that the site is publicly reachable and that its REST API is not blocked, then try again.', 'durabl' )
			);
		}

		return $this->api_error( $e, $code, $context );
	}

	/**
	 * Return a paginated page of this site's benchmark history (newest first
	 * unless `_sort`/`_order` say otherwise) for the observatory-style table. The
	 * response carries `{ data, totalCount }` so the frontend table can paginate.
	 * The optional `status` (comma-separated) and `since` filters are checked by
	 * the route's arguments and forwarded in the panel's form.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_list( $request ) {
		list( $start, $end ) = $this->page_bounds( $request );

		// A page's history is this blog's to ask for only when the page is: the
		// panel narrows by the caller's host too, but that is its check, not ours.
		$url = (string) $request->get_param( 'url' );
		if ( '' !== $url && ! $this->may_read_url( $url ) ) {
			return $this->foreign_benchmark();
		}

		$status = $this->run_statuses( $request->get_param( 'status' ) ) ?? array();
		$since  = $this->since_utc( $request->get_param( 'since' ) ) ?? '';
		$sort   = $this->one_of( $request->get_param( '_sort' ), self::LIST_SORTS ) ?? '';
		$order  = $this->one_of( $request->get_param( '_order' ), self::SORT_ORDERS ) ?? '';

		$result = $this->upstream(
			function () use ( $start, $end, $url, $status, $since, $sort, $order ): array {
				return $this->connection->performance_scan_list( $start, $end, $url, $status, $since, $sort, $order );
			},
			'performance_benchmark_failed',
			'Performance benchmark list'
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$result['data'] = array_map( array( $this, 'without_account_email' ), $result['data'] );

		return new \WP_REST_Response( $this->own_rows_only( $result ), 200 );
	}

	/**
	 * Return a paginated page of this site's benchmarked URLs: one row per unique
	 * URL with its latest run and `runs_count`. Answered and narrowed exactly as
	 * {@see self::get_list()}: `totalCount` is the panel's count of unique URLs.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_grouped( $request ) {
		list( $start, $end ) = $this->page_bounds( $request );
		$sort                = $this->one_of( $request->get_param( '_sort' ), self::GROUPED_SORTS ) ?? '';
		$order               = $this->one_of( $request->get_param( '_order' ), self::SORT_ORDERS ) ?? '';

		$result = $this->upstream(
			function () use ( $start, $end, $sort, $order ): array {
				return $this->connection->performance_scan_grouped( $start, $end, $sort, $order );
			},
			'performance_benchmark_failed',
			'Performance benchmark grouped list'
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$result['data'] = array_map( array( $this, 'without_account_email' ), $result['data'] );

		return new \WP_REST_Response( $this->own_rows_only( $result ), 200 );
	}

	/**
	 * The `_start`/`_end` window of a history page; an empty or inverted window
	 * becomes ten rows from `_start`. The start is held within `START_MAX` and the
	 * window within `PAGE_MAX` rows, so neither the arithmetic leaves the integers
	 * nor one call asks the panel for the whole history.
	 *
	 * @param \WP_REST_Request $request
	 * @return array{0: int, 1: int}
	 */
	private function page_bounds( $request ): array {
		$start = max( 0, min( (int) $request->get_param( '_start' ), self::START_MAX ) );
		$end   = (int) $request->get_param( '_end' );
		if ( $end <= $start ) {
			$end = $start + 10;
		}

		return array( $start, min( $end, $start + self::PAGE_MAX ) );
	}

	/**
	 * A history row without the panel account's email address.
	 *
	 * Older panels put the account owner's address on every row, and this page is
	 * open to blog administrators, while the address is served only to a caller
	 * with network reach elsewhere in the plugin. The panel no longer sends it;
	 * dropping it here keeps an older panel from showing it.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function without_account_email( array $row ): array {
		unset( $row['user_email'] );

		return $row;
	}

	/**
	 * Drop the rows of a benchmark page that the network does not route to this
	 * blog, for a caller who may not act on the network.
	 *
	 * The history is the installation's, so a panel that ignored the `host`/`path`
	 * pair would answer with every blog's history — on a subdomain network the
	 * neighbours' URLs under a blog administrator's "your site" table. The panel
	 * narrows by that pair itself (`Client\PanelScope`), so this filter is the check
	 * that does not depend on it and normally removes nothing.
	 *
	 * `totalCount` is the panel's and is left alone: recomputing it from the rows
	 * that survive on one page would report at most a page, hide the pager and make
	 * every later page — and the runs on it that two-run comparison needs —
	 * unreachable.
	 *
	 * A network administrator, and every caller on single-site, is answered
	 * verbatim: `Scope::permitted()` is capability-only, which is the right reading
	 * inside a REST request — `is_network_admin()` is false on `admin-ajax.php`
	 * whoever is calling.
	 *
	 * @param array{data: array<int, array<string, mixed>>, totalCount: int} $result
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	private function own_rows_only( array $result ): array {
		if ( Scope::permitted( Scope::NETWORK ) ) {
			return $result;
		}

		$result['data'] = array_values(
			array_filter(
				$result['data'],
				function ( array $row ): bool {
					return $this->is_own_url( (string) ( $row['url'] ?? '' ) );
				}
			)
		);

		return $result;
	}

	/**
	 * Whether a caller without network reach may read this raw report.
	 *
	 * The report is Lighthouse's own document, so the URL it was run against is
	 * read from the fields Lighthouse writes, newest name first; `requestedUrl` is
	 * preferred over the final one because a redirect can land off the blog that
	 * asked for the run. A report carrying none of them is refused rather than
	 * served — the caller-scope work that will let the panel answer per host is not
	 * here yet, and an unrecognisable document is not evidence of ownership.
	 *
	 * @param array<string, mixed> $report
	 */
	private function own_report( array $report ): bool {
		if ( Scope::permitted( Scope::NETWORK ) ) {
			return true;
		}

		foreach ( array( 'requestedUrl', 'mainDocumentUrl', 'finalDisplayedUrl', 'finalUrl' ) as $key ) {
			$url = $report[ $key ] ?? '';

			if ( is_string( $url ) && '' !== $url ) {
				return $this->is_own_url( $url );
			}
		}

		return false;
	}

	/**
	 * Whether this caller may read what the panel holds about `$url`: anyone with
	 * network reach, otherwise only the blog WordPress routes that URL to.
	 */
	private function may_read_url( string $url ): bool {
		return Scope::permitted( Scope::NETWORK ) || $this->is_own_url( $url );
	}

	/**
	 * The refusal for a run, report or page another blog of the network owns.
	 *
	 * @return \WP_Error
	 */
	private function foreign_benchmark() {
		return ApiError::permission(
			'rest_forbidden',
			__( 'This benchmark belongs to another site on the network', 'durabl' )
		);
	}

	/**
	 * Whether a benchmarked URL belongs to this blog — asked the way WordPress
	 * routes a request: which site of this network serves that host and path.
	 *
	 * Comparing the URL against this blog's own host and path prefix is what a
	 * first version did, and it answered wrongly for the one blog whose prefix is
	 * the bare root: on a subfolder network the main site's base is `/`, which
	 * every sibling path also starts with, so the filter passed the whole zone
	 * through. `get_site_by_path()` has no such blind spot — it resolves the
	 * longest matching site path, so `/site1/pricing` resolves to that blog and
	 * `/about/` to the main site, and it costs one cached site query per row.
	 *
	 * Fails closed: a URL that parses to no host, or that resolves to no site of
	 * this network (a blog deleted since the run, a host the network never
	 * served), is not this blog's.
	 */
	private function is_own_url( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		if ( '' === $host ) {
			return false;
		}

		// `get_site_by_path()` ships in the multisite-only `ms-load.php`, and a
		// single site has no sibling to be confused with anyway.
		if ( ! is_multisite() ) {
			return strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) === $host;
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$site = get_site_by_path( $host, '' === $path ? '/' : $path );

		$blog_id = is_object( $site ) ? (int) $site->blog_id : 0;

		return 0 !== $blog_id && BlogScope::current() === $blog_id;
	}

	/**
	 * Return the raw Lighthouse report for a finished benchmark so the detail
	 * view can render the full audit breakdown.
	 *
	 * The id addresses the installation's history, not this blog's, so it carries the same
	 * ownership check {@see self::own_rows_only()} applies to the listing — without
	 * it the narrowing there is one incremented id away from being bypassed.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_raw( $request ) {
		$id = (int) $request->get_param( 'id' );

		$resource = $this->upstream(
			function () use ( $id ): array {
				return $this->connection->performance_scan_raw( $id );
			},
			'performance_benchmark_failed',
			'Performance benchmark raw report'
		);
		if ( is_wp_error( $resource ) ) {
			return $resource;
		}

		if ( ! $this->own_report( $resource ) ) {
			return $this->foreign_benchmark();
		}

		return new \WP_REST_Response( $resource, 200 );
	}

	/**
	 * The owner's monthly allowance of manual runs. One figure for every blog of a
	 * network, since the allowance is the installation's.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_usage( $request ) {
		$usage = $this->upstream(
			function (): array {
				return $this->connection->performance_usage();
			},
			'performance_benchmark_failed',
			'Performance benchmark usage'
		);
		if ( is_wp_error( $usage ) ) {
			return $usage;
		}

		return new \WP_REST_Response( $usage, 200 );
	}

	/**
	 * The standalone Lighthouse HTML report of a finished run, for the browser to
	 * save as a file.
	 *
	 * The id addresses the installation's whole history, so the run's URL decides who may
	 * have it, as for the raw report — and a report without one is refused even
	 * to a network administrator, because the file name is built from it. That
	 * name is built here from the host and the id alone, never from panel text.
	 * The HTML runs Lighthouse's own renderer and must never be rendered inside
	 * the admin: the screen hands it to the browser as a download.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_report( $request ) {
		$id = (int) $request->get_param( 'id' );

		$resource = $this->upstream(
			function () use ( $id ): array {
				return $this->connection->performance_report( $id );
			},
			'performance_benchmark_failed',
			'Performance benchmark HTML report'
		);
		if ( is_wp_error( $resource ) ) {
			return $resource;
		}

		$url  = is_string( $resource['url'] ?? null ) ? $resource['url'] : '';
		$host = $this->file_name_host( $url );
		if ( '' === $host || ! $this->may_read_url( $url ) ) {
			return $this->foreign_benchmark();
		}

		$html = $resource['html'] ?? null;
		if ( ! is_string( $html ) || '' === $html ) {
			Logger::log_warning( 'Performance benchmark HTML report arrived without a document', array( 'id' => $id ) );

			return ApiError::upstream( 'performance_benchmark_failed' );
		}

		return new \WP_REST_Response(
			array(
				'filename' => sprintf( 'durabl-performance-%s-%d.html', $host, $id ),
				'html'     => $html,
			),
			200
		);
	}

	/**
	 * How the edge served a finished run's page in the 24 hours before the run.
	 *
	 * Only the edge logs those requests, and whether it serves *this run's* host is
	 * a question about that host. Where the caller can only read this blog's own runs
	 * ({@see self::verdict_is_local()}) this blog's verdict is that answer and no
	 * panel call is made for a host the edge does not serve. A caller who reads other
	 * blogs' runs (a network administrator, from the main site) gets the panel's
	 * answer, since the main site's state describes none of theirs. With no bound
	 * zone nothing of this installation is proxied, so the panel is not asked — and an
	 * installation without an account never has one, so its restricted key is never
	 * sent here. A local answer carries no URL and discloses nothing.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_delivery( $request ) {
		if ( $this->verdict_is_local() ? ! $this->edge_serves_this_site() : ! $this->zone_is_bound() ) {
			return new \WP_REST_Response(
				array(
					'available' => false,
					'reason'    => 'not_proxied',
				),
				200
			);
		}

		$id = (int) $request->get_param( 'id' );

		$delivery = $this->upstream(
			function () use ( $id ): array {
				return $this->connection->performance_delivery( $id );
			},
			'performance_benchmark_failed',
			'Performance benchmark delivery'
		);
		if ( is_wp_error( $delivery ) ) {
			return $delivery;
		}

		// Fails closed: an answer without the run's URL proves no ownership.
		$url = is_string( $delivery['url'] ?? null ) ? $delivery['url'] : '';
		if ( '' === $url || ! $this->may_read_url( $url ) ) {
			return $this->foreign_benchmark();
		}

		return new \WP_REST_Response( $delivery, 200 );
	}

	/**
	 * The tracked URLs, narrowed to this blog's own for a caller without network
	 * reach. `limit` and `used` stay the installation's, so a blog sees how much
	 * of the shared budget is taken. Each item carries `removable`: whether it is
	 * the page of the blog serving this request (the main site in Network Admin).
	 * Open on every plan: an owner without the tracked URLs capability is answered
	 * `limit: 0` by the panel, which is what the screen's upsell reads.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_tracked( $request ) {
		$tracked = $this->upstream(
			function (): array {
				return $this->connection->tracked_list();
			},
			'performance_tracked_failed',
			'Performance tracked URLs list'
		);
		if ( is_wp_error( $tracked ) ) {
			return $tracked;
		}

		$items = is_array( $tracked['items'] ?? null ) ? array_values( array_filter( $tracked['items'], 'is_array' ) ) : array();
		if ( ! Scope::permitted( Scope::NETWORK ) ) {
			$items = array_values(
				array_filter(
					$items,
					function ( array $item ): bool {
						return $this->is_own_url( (string) ( $item['url'] ?? '' ) );
					}
				)
			);
		}

		// A tracked URL is added for the blog the screen is served from, so only that
		// blog's can be removed from it; the panel answers 404 for any other id.
		$items = array_map(
			function ( array $item ): array {
				$item['removable'] = $this->is_own_url( (string) ( $item['url'] ?? '' ) );

				return $item;
			},
			$items
		);

		// Whether this blog has tracked URLs of its own, for the background renewal of
		// its host verification: the own items are exactly the removable ones.
		PerformanceHostVerification::remember_tracked( in_array( true, array_column( $items, 'removable' ), true ) );

		return new \WP_REST_Response(
			array(
				'items' => $items,
				'limit' => (int) ( $tracked['limit'] ?? 0 ),
				'used'  => (int) ( $tracked['used'] ?? 0 ),
			),
			200
		);
	}

	/**
	 * Start tracking a page of this blog. The target is built like a manual run's:
	 * this blog's own front page plus an optional path, on a verified host.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_tracked( $request ) {
		$tracked = $this->upstream(
			function () use ( $request ): array {
				return $this->hosts->with_verified_host(
					function () use ( $request ): array {
						return $this->connection->tracked_add( $this->benchmark_payload( $request ) );
					}
				);
			},
			'performance_tracked_failed',
			'Performance tracked URL add'
		);
		if ( is_wp_error( $tracked ) ) {
			return $tracked;
		}

		// The URL is this blog's: keep its host verification renewed in the background.
		PerformanceHostVerification::remember_tracked( true );

		return new \WP_REST_Response( $tracked, 201 );
	}

	/**
	 * Stop tracking a URL. The panel answers 404 for an id outside this
	 * installation or this blog.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_tracked( $request ) {
		$id = (int) $request->get_param( 'id' );

		$deleted = $this->upstream(
			function () use ( $id ): array {
				$this->connection->tracked_delete( $id );

				return array();
			},
			'performance_tracked_failed',
			'Performance tracked URL delete'
		);
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}

		return new \WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			),
			200
		);
	}

	/**
	 * Whether this blog's own proxy verdict answers for the run asked about: on a
	 * single site, or for a caller without network reach, who can read only this
	 * blog's runs ({@see self::may_read_url()}). A network administrator on a network
	 * can read any blog's run, so the verdict of the blog they happen to be on does
	 * not apply. Being wrong in the "not local" direction costs one panel call, which
	 * always answers right; the other direction would show the wrong blog's verdict.
	 */
	protected function verdict_is_local(): bool {
		return ! Scope::network_installation() || ! Scope::permitted( Scope::NETWORK );
	}

	/**
	 * Whether the edge serves this blog's host: the zone is bound, its nameservers
	 * are delegated and the host has a proxied record.
	 */
	protected function edge_serves_this_site(): bool {
		return AccessGate::domain_proxied();
	}

	/**
	 * Whether a zone is bound — the precondition of any host being served by the edge.
	 */
	protected function zone_is_bound(): bool {
		return AccessGate::domain_linked();
	}

	/**
	 * The host part of a report's file name: the run's host, reduced to the
	 * characters a host name may hold, or '' when there is none.
	 */
	private function file_name_host( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		return (string) preg_replace( '/[^a-z0-9.-]/', '', $host );
	}

	/**
	 * Validate the list's optional page filter: an absolute `http` or `https` URL
	 * of at most 255 characters, the panel's own bound.
	 *
	 * @param mixed $value
	 */
	public function validate_run_url( $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		if ( '' === $value ) {
			return true;
		}

		$scheme = strtolower( (string) wp_parse_url( $value, PHP_URL_SCHEME ) );

		return strlen( $value ) <= 255
			&& in_array( $scheme, array( 'http', 'https' ), true )
			&& '' !== (string) wp_parse_url( $value, PHP_URL_HOST );
	}

	/**
	 * Validate the run history's optional `status` filter: a comma-separated list
	 * of run statuses (`waiting`, `in_process`, `success`, `error`).
	 *
	 * @param mixed $value
	 */
	public function validate_run_statuses( $value ): bool {
		return null !== $this->run_statuses( $value );
	}

	/**
	 * Validate the run history's optional `since` filter: an RFC 3339 date and
	 * time, for example `2026-11-01T00:00:00Z`.
	 *
	 * @param mixed $value
	 */
	public function validate_since( $value ): bool {
		return null !== $this->since_utc( $value );
	}

	/**
	 * Validate the run history's optional sort column.
	 *
	 * @param mixed $value
	 */
	public function validate_list_sort( $value ): bool {
		return null !== $this->one_of( $value, self::LIST_SORTS );
	}

	/**
	 * Validate the one-row-per-URL history's optional sort column.
	 *
	 * @param mixed $value
	 */
	public function validate_grouped_sort( $value ): bool {
		return null !== $this->one_of( $value, self::GROUPED_SORTS );
	}

	/**
	 * Validate a history's optional sort direction: `asc` or `desc`.
	 *
	 * @param mixed $value
	 */
	public function validate_sort_order( $value ): bool {
		return null !== $this->one_of( $value, self::SORT_ORDERS );
	}

	/**
	 * The run statuses named by a comma-separated `status` value, each once:
	 * an empty list when the value is absent or empty, null when it is not a
	 * string or names a status the panel does not have.
	 *
	 * @param mixed $value
	 * @return array<int, string>|null
	 */
	private function run_statuses( $value ): ?array {
		if ( null === $value ) {
			return array();
		}
		if ( ! is_string( $value ) ) {
			return null;
		}

		$statuses = array();
		foreach ( explode( ',', $value ) as $status ) {
			$status = trim( $status );
			if ( '' === $status || in_array( $status, $statuses, true ) ) {
				continue;
			}
			if ( ! in_array( $status, self::RUN_STATUSES, true ) ) {
				return null;
			}
			$statuses[] = $status;
		}

		return $statuses;
	}

	/**
	 * A `since` value as the RFC 3339 UTC instant the panel parses: '' when the
	 * value is absent or empty, null when it is not an RFC 3339 date and time or
	 * falls outside the range the panel accepts (from 1970 up to the year 9999).
	 *
	 * @param mixed $value
	 */
	private function since_utc( $value ): ?string {
		if ( null === $value || '' === $value ) {
			return '';
		}
		if ( ! is_string( $value ) ) {
			return null;
		}

		$time = rest_parse_date( $value );
		if ( false === $time || $time < 0 || $time >= self::SINCE_MAX ) {
			return null;
		}

		return gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	/**
	 * A value from a fixed set: '' when it is absent or empty, null when it is
	 * not one of `$allowed`.
	 *
	 * @param mixed              $value
	 * @param array<int, string> $allowed
	 */
	private function one_of( $value, array $allowed ): ?string {
		if ( null === $value || '' === $value ) {
			return '';
		}

		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : null;
	}

	/**
	 * Return the relative paths of this site's published content so the admin
	 * can pick a page to benchmark instead of typing a path by hand. Each path
	 * is relative to the site root (e.g. `/about/`) so it lines up with the
	 * `path` param `enqueue()` accepts. An optional `search` term filters the
	 * list by post title/content (WP_Query `s`) so the picker can stay
	 * responsive on sites with more pages than the result cap.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_paths( $request ): \WP_REST_Response {
		$search = (string) $request->get_param( 'search' );
		return new \WP_REST_Response( $this->site_paths( $search ), 200 );
	}

	/**
	 * The target of a manual run or a tracked URL: this blog's front page and the
	 * optional path the request names.
	 *
	 * The front page is **this blog's** ({@see PerformanceHostVerification::site_url()}).
	 * `network_home_url()` used to stand in on multisite, and it benchmarked the
	 * wrong site: a subsite's paths come from its own content ({@see self::get_paths()}),
	 * so a run started on `site2.example.com` measured `example.com/about/` — a URL
	 * that usually does not exist, and never belongs to the operator who asked for
	 * it. A blog administrator may only ever benchmark their own blog, and the
	 * network administrator benchmarks whichever blog's screen they are on.
	 *
	 * @param \WP_REST_Request $request
	 * @return array{site_url: string, path?: string}
	 */
	private function benchmark_payload( $request ): array {
		$payload = array( 'site_url' => PerformanceHostVerification::site_url() );

		$path = $request->get_param( 'path' );
		if ( is_string( $path ) && '' !== $path ) {
			$payload['path'] = $path;
		}

		return $payload;
	}

	/**
	 * Collect the relative paths of published, publicly-viewable pages and
	 * posts, ordered by title. Paths are made relative to the site's home path
	 * (dropping any subdirectory-install prefix) so they match the `site_url`
	 * the benchmark is enqueued against. An optional search term filters by
	 * post title/content (WP_Query `s`); the result stays capped so the picker
	 * ships a bounded payload even on sites with thousands of pages.
	 *
	 * @param string $search Optional term: a post ID when purely numeric,
	 *                       otherwise a title/content search (WP_Query `s`).
	 * @return array<int, array{path: string, title: string}>
	 */
	private function site_paths( string $search = '' ): array {
		$post_types = get_post_types(
			array(
				'public'              => true,
				'exclude_from_search' => false,
			),
			'names'
		);
		unset( $post_types['attachment'] );

		if ( empty( $post_types ) ) {
			return array();
		}

		$args = array(
			'post_type'              => array_values( $post_types ),
			'post_status'            => 'publish',
			'posts_per_page'         => 100,
			'orderby'                => 'title',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'ignore_sticky_posts'    => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		$search = trim( $search );
		if ( '' !== $search ) {
			if ( ctype_digit( $search ) ) {
				// A purely numeric term is treated as a post ID, so typing "3"
				// finds the page the "plain" permalink shows as `?page_id=3`
				// rather than doing a title/content search for the digits.
				$args['post__in'] = array( (int) $search );
			} else {
				$args['s'] = $search;
				// A search is relevance-ranked by WP; keep that order.
				$args['orderby'] = 'relevance';
				unset( $args['order'] );
			}
		}

		$query = new \WP_Query( $args );

		$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$paths     = array();
		$seen      = array();

		foreach ( is_array( $query->posts ) ? $query->posts : array() as $post ) {
			$permalink = get_permalink( $post );
			if ( ! is_string( $permalink ) || '' === $permalink ) {
				continue;
			}

			$path = $this->relative_path( $permalink, $home_path );
			if ( '' === $path || isset( $seen[ $path ] ) ) {
				continue;
			}

			$seen[ $path ] = true;

			// The path is the benchmark target; the title rides along so the
			// picker can show it as a hint next to the path (the FE composes
			// `path (title)`) — useful under "plain" permalinks where the path
			// is an opaque `?page_id=N`. Empty for untitled content.
			$paths[] = array(
				'path'  => $path,
				'title' => trim( wp_strip_all_tags( get_the_title( $post ) ) ),
			);
		}

		return $paths;
	}

	/**
	 * Reduce a permalink to a path relative to the site root, stripping the
	 * scheme/host and any subdirectory-install prefix. The query string is kept:
	 * under "plain" permalinks the post is encoded there (`?p=123` / `?page_id=7`),
	 * so dropping it would collapse every page onto `/` and dedupe to one entry.
	 */
	private function relative_path( string $permalink, string $home_path ): string {
		$parts = wp_parse_url( $permalink );
		$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '';

		if ( '' !== $home_path && '/' !== $home_path && Str::starts_with( $path, $home_path ) ) {
			$path = (string) substr( $path, strlen( $home_path ) - 1 );
		}

		if ( '' === $path ) {
			$path = '/';
		} elseif ( '/' !== $path[0] ) {
			$path = '/' . $path;
		}

		$query = isset( $parts['query'] ) ? (string) $parts['query'] : '';
		if ( '' !== $query ) {
			$path .= '?' . $query;
		}

		return $path;
	}

	/**
	 * Sanitize the optional benchmark path, keeping only the characters the
	 * gateway's `url_path` validator accepts (letters, digits and a small set
	 * of URL punctuation). The backend re-validates and SSRF-guards the
	 * resolved URL, so this is a defensive first pass.
	 *
	 * @param mixed $value
	 */
	public function sanitize_path( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$path = preg_replace( '#[^a-zA-Z0-9\-._~/?&=+%:@!,;]#', '', $value );

		return null === $path ? '' : $path;
	}
}
