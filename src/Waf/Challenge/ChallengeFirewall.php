<?php

namespace Durabl\Plugin\Waf\Challenge;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Waf\WafErrorPage;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

class ChallengeFirewall {

	public static function inspect(): void {
		if ( ! ChallengeService::is_enabled() ) {
			return;
		}

		// No human to solve a challenge on wp-cron.php. Deliberately the bare
		// `wp_doing_cron()`, not the signature the recorder demands: an externally
		// triggered cron carries no header, and challenging it stops cron outright
		// under Under Attack Mode. Cheap looseness — the rule layers still
		// police wp-cron.php and the file serves no content.
		if ( Cron::doing_cron() ) {
			return;
		}

		$request = Request::instance();

		if ( WafExemptions::is_admin_request() ) {
			return;
		}

		if ( WafExemptions::is_challenge_endpoint( $request ) ) {
			return;
		}

		if ( WafExemptions::is_self_request() ) {
			return;
		}

		// The panel's signed push, its proxy-detection callback and its performance host
		// proof callback cannot solve a challenge, so challenging them only discards the
		// event or fails the detection or the verification.
		if ( WafExemptions::is_webhook_request( $request ) || WafExemptions::is_proxy_detection_callback( $request ) || WafExemptions::is_performance_host_proof( $request ) ) {
			return;
		}

		// An operator-allowlisted client is trusted outright: Under Attack Mode
		// must not put a challenge in front of it either.
		if ( WafExemptions::is_allowlisted( $request ) ) {
			return;
		}

		if ( ChallengeService::has_valid_cookie( $request ) ) {
			return;
		}

		$request->set_verdict( RequestLogType::SYSTEM_TYPE_CHALLENGE );
		WafErrorPage::challenge( $request->get_uri() );
	}
}
