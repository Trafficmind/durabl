<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Tools\SiteInformation\ConnectionTest;
use Durabl\Plugin\Tools\SiteInformation\Report\SiteReportService;
use Durabl\Plugin\Tools\SiteInformation\SiteInformation;

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Site Information: `GET /tools/site-info` (the report),
 * `POST /tools/connection-test` (one request to a platform address) and the PDF report's
 * actions (`POST /tools/site-info/report/email`, `POST /tools/site-info/support`). Network-scoped,
 * reads included: the server and the database are the installation's, and a subsite has
 * no Tools page.
 */
class SiteInformationController extends RestController {

	/** @var SiteInformation */
	private $info;

	/** @var ConnectionTest */
	private $connection;

	/** @var SiteReportService */
	private $reports;

	public function __construct( SiteInformation $info, ConnectionTest $connection, SiteReportService $reports ) {
		parent::__construct();
		$this->rest_base  = 'tools';
		$this->info       = $info;
		$this->connection = $connection;
		$this->reports    = $reports;
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/site-info',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_item' ),
				'permission_callback' => $network,
				'args'                => array(
					// The report for Copy and Download: addresses and server paths masked.
					'masked' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		// The PDF report, emailed to the current user's own address. The request carries
		// nothing: no argument can choose the recipient or the report's content.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/site-info/report/email',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'email_report' ),
				'permission_callback' => $network,
			)
		);

		// A support request through the panel: the description and the reply address, with
		// the PDF report attached by the server. The recipient is fixed on the panel.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/site-info/support',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'send_to_support' ),
				'permission_callback' => $network,
				'args'                => array(
					'message'  => array(
						'type'     => 'string',
						'required' => true,
					),
					'reply_to' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/time-check',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check_time' ),
				'permission_callback' => $network,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/connectivity-check',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check_connectivity' ),
				'permission_callback' => $network,
				'args'                => array(
					// The result for Copy and Download: addresses masked.
					'masked' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/connection-test',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test_connection' ),
				'permission_callback' => $network,
				'args'                => array(
					'target'    => array(
						'type'     => 'string',
						'enum'     => ConnectionTest::TARGETS,
						'required' => true,
					),
					'transport' => array(
						'type'    => 'string',
						'enum'    => ConnectionTest::TRANSPORTS,
						'default' => ConnectionTest::TRANSPORT_AUTO,
					),
				),
			)
		);
	}

	/**
	 * The report, masked when it is to be copied or downloaded.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_item( $request ) {
		$report = $this->info->collect();

		return new \WP_REST_Response( true === $request->get_param( 'masked' ) ? SiteInformation::masked( $report ) : $report, 200 );
	}

	/**
	 * Email the PDF report to the current user.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function email_report( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$result = $this->reports->email_to_current_user();

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Send the PDF report to Durabl support with the administrator's description.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function send_to_support( $request ) {
		$result = $this->reports->send_to_support( (string) $request->get_param( 'message' ), (string) $request->get_param( 'reply_to' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * One request to the chosen platform address.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function test_connection( $request ) {
		$result = $this->connection->run( (string) $request->get_param( 'target' ), (string) $request->get_param( 'transport' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * This server's clock against the platform's. A platform that cannot be reached is an
	 * answer, not an error.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function check_time( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->connection->clock(), 200 );
	}

	/**
	 * The loopback, DNS and public address checks, masked when they are to be copied.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function check_connectivity( $request ) {
		$result = $this->connection->connectivity();

		return new \WP_REST_Response( true === $request->get_param( 'masked' ) ? ConnectionTest::masked( $result ) : $result, 200 );
	}
}
