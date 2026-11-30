<?php

namespace Durabl\Plugin\Waf\MissingHeaders;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;
use Durabl\Plugin\Waf\WafErrorPage;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * Refuses a write request — POST, PUT, PATCH or DELETE — that carries neither a
 * User-Agent nor a Referer.
 *
 * Every browser sends a User-Agent, and a form a browser submits carries a
 * Referer unless a referrer policy removes it, so a write missing both comes from a
 * script that did not bother to look like one — the shape of most automated
 * credential stuffing and comment spam. The rule covers every target, not only
 * `wp-login.php`: the same clients post to XML-RPC, `admin-ajax.php` and comment
 * forms, and the REST API takes its writes on PUT, PATCH and DELETE as well.
 *
 * Option {@see LoginHardening::OPTION_BLOCK_MISSING_HEADERS}, **off by default**:
 * a server-to-server client (a payment notification, a monitoring probe) may
 * legitimately send neither header. Saved from the Brute Force Protection card
 * (Login Security → Settings) and gated by its master switch, like the other
 * hardening options.
 *
 * **A firewall layer, and the first at priority 1.** It must run on every POST,
 * so it cannot hang off a login hook. Running ahead of OWASP and the IP blacklist
 * means a flood of such requests is refused before its body is scored or its
 * address looked up.
 *
 * **The one layer that keeps running on a proxied domain.** The edge has no
 * counterpart to this rule and forwards both headers as the client sent them, so
 * `WafKernel::register()` registers it on its own there. With the recorder off,
 * the verdict is not logged; and the operator's allow rules live at the edge, so
 * the local allowlist exemption has nothing to match — switching the option off
 * is the escape hatch for a headerless integration there.
 *
 * **Cheap by construction.** The method and the two headers are tested first —
 * already parsed, and false for nearly all traffic — and the switch is read only
 * once they match. The switch is autoloaded and primed, because a match is
 * exactly the request a flood repeats.
 *
 * No temporary ban: the request is refused, and the next one is judged on its own.
 */
class MissingHeadersFirewall {

	/** `details.rule` on the recorded verdict. */
	public const RULE = 'missing_headers';

	/** The methods that change something, so the only ones the rule judges. */
	private const WRITE_METHODS = array( 'POST', 'PUT', 'PATCH', 'DELETE' );

	/** @var Request */
	private $request;

	/**
	 * Serves the refusal; {@see WafErrorPage::forbidden()} exits.
	 *
	 * @var callable(): void
	 */
	private $refuse;

	public static function inspect(): void {
		( new self( Request::instance() ) )->run();
	}

	/**
	 * Build the layer over the shared request.
	 *
	 * @param Request               $request The request being inspected.
	 * @param callable(): void|null $refuse  Seam for tests: the default serves the 403 page and exits.
	 */
	public function __construct( Request $request, ?callable $refuse = null ) {
		$this->request = $request;
		$this->refuse  = $refuse ?? array( WafErrorPage::class, 'forbidden' );
	}

	public function run(): void {
		if ( ! self::matches( $this->request ) ) {
			return;
		}

		// An externally triggered wp-cron.php hit carries no header the self-request
		// signal could recognise; the same bare check ChallengeFirewall and
		// AiCrawlerFirewall take, and harmless for the same reason: the file serves
		// no content.
		if ( Cron::doing_cron() ) {
			return;
		}

		if ( ! LoginHardening::blocking_missing_headers() ) {
			return;
		}

		if ( WafExemptions::is_admin_request() ) {
			return;
		}

		if ( WafExemptions::is_self_request() ) {
			return;
		}

		// The Altcha routes stay exempt: this layer judges the absence of headers, not
		// their content, so exempting it opens no injection path, while a browser that
		// strips both Origin and Referer would otherwise never be able to solve the
		// challenge it was just served.
		if ( WafExemptions::is_challenge_endpoint( $this->request ) ) {
			return;
		}

		// The panel's requests carry a User-Agent and never match; the exemption is
		// kept so its signed push, its proxy-detection callback and its performance host
		// proof callback are refused by no layer that judges the client.
		if ( WafExemptions::is_webhook_request( $this->request ) || WafExemptions::is_proxy_detection_callback( $this->request ) || WafExemptions::is_performance_host_proof( $this->request ) ) {
			return;
		}

		if ( WafExemptions::is_allowlisted( $this->request ) ) {
			return;
		}

		$this->request->set_verdict(
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_MISSING_HEADERS,
			array( 'rule' => self::RULE )
		);
		( $this->refuse )();
	}

	/**
	 * Whether the request is a write with neither header: each one absent, empty or
	 * whitespace only. The method is compared case-insensitively, as the REST server
	 * reads it (`WP_REST_Request::set_method()` uppercases), so `put` is a PUT there.
	 */
	public static function matches( Request $request ): bool {
		return in_array( strtoupper( $request->get_method() ), self::WRITE_METHODS, true )
			&& '' === trim( $request->get_user_agent() )
			&& '' === trim( $request->get_referer() );
	}
}
