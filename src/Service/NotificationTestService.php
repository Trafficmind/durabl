<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Notifications\DeliveryResolver;
use Durabl\Plugin\Notifications\DeliveryStatus;
use Durabl\Plugin\Notifications\EmailTemplateRenderer;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Notifications\InstallationLocale;
use Durabl\Plugin\Notifications\Report\ReportFormat;
use Durabl\Plugin\Notifications\Report\ReportLinks;
use Durabl\Plugin\Tools\OriginAuth;
use Durabl\Plugin\Scanner\ScanSites;

defined( 'ABSPATH' ) || exit;

/**
 * The "Send test email" action (spec `test.delivery`): a fixed message to every address on the
 * channel {@see DeliveryResolver::plan()} assigns it, through the very path a real notification
 * takes — the fallback, and forgetting the addresses the panel reports as not verified, included.
 *
 * The panel renders its own test email from the site identity; the `wp_mail()` copy is the
 * `test-email` template, whole in the installation's language (D16). It is an administrator's
 * own click: the event switches and the alert limit do not apply, and each channel's outcome is
 * recorded as its last delivery.
 */
class NotificationTestService {

	/** @var DeliveryResolver */
	private $delivery;
	/** @var EmailTemplateRenderer */
	private $templates;

	public function __construct( DeliveryResolver $delivery, EmailTemplateRenderer $templates ) {
		$this->delivery  = $delivery;
		$this->templates = $templates;
	}

	/**
	 * Send the test email and record the attempt. Returns { ok } — except with nobody to send to
	 * (no account owner on the panel and no address), a WP_Error (422). A delivery failure stays
	 * ok:false (200, not 422) so the UI separates "misconfigured" from "configured but
	 * undeliverable"; `ok` needs every channel that tried to have delivered.
	 *
	 * @return array{ok:bool,error?:string}|\WP_Error
	 */
	public function send_test() {
		if ( ! $this->delivery->reaches_anyone() ) {
			return ApiError::unprocessable(
				'tm_no_recipients',
				__( 'Add at least one recipient before sending a test email', 'durabl' )
			);
		}

		$site     = ScanSites::network_identity()['name'];
		$delivery = $this->delivery->deliver(
			new NotificationEvent(
				'',
				array(
					'site_name'  => $site,
					// As the dispatcher fills it: the served home only on a saved host, never the request's.
					'site_url'   => OriginAuth::saved_host_url( (string) network_home_url() ),
					'report_url' => ReportLinks::notifications(),
				),
				true
			),
			$this->test_rendered( $site ),
			InstallationTokenState::ownership_unproven() ? null : $this->test_rendered( $site, true )
		);
		DeliveryStatus::record( $delivery, 'test' );

		if ( $delivery->all_sent() ) {
			return array( 'ok' => true );
		}

		foreach ( $delivery->channels() as $result ) {
			if ( ! $result->is_sent() && '' !== $result->error_message() ) {
				return array(
					'ok'    => false,
					'error' => $result->error_message(),
				);
			}
		}

		return array( 'ok' => false );
	}

	/**
	 * The `wp_mail()` copy: the `test-email` template, rendered whole in the installation's
	 * language. It carries no test banner: its own heading and intro say it is a test.
	 *
	 * @return array{subject:string,body:string,is_html:bool,text?:string}
	 */
	private function test_rendered( string $site, bool $unsubscribe = false ): array {
		return InstallationLocale::run(
			function () use ( $site, $unsubscribe ): array {
				$data            = array(
					'site'          => $site,
					'site_host'     => ReportLinks::host(),
					'sent_at'       => ReportFormat::datetime( time() ),
					'footer_reason' => ReportLinks::test_footer(),
					'manage_url'    => ReportLinks::notifications(),
					'test'          => true,
				);
				$unsubscribe_url = $unsubscribe ? ReportLinks::unsubscribe() : '';
				if ( '' !== $unsubscribe_url ) {
					$data['footer_reason']   = '';
					$data['unsubscribe_url'] = $unsubscribe_url;
				}
				return $this->templates->render( 'test-email', $data );
			}
		);
	}
}
