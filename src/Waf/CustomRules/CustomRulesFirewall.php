<?php

namespace Durabl\Plugin\Waf\CustomRules;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Model\CustomRule;
use Durabl\Plugin\Repository\CustomRulesLogsRepository;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Tools\Expression\ExpressionCompiler;
use Durabl\Plugin\Waf\Challenge\ChallengeService;
use Durabl\Plugin\Waf\ExpressionVerdict;
use Durabl\Plugin\Waf\WafErrorPage;
use Durabl\Plugin\Waf\WafExemptions;
use Durabl\Plugin\Tools\StableSort;

defined( 'ABSPATH' ) || exit;

class CustomRulesFirewall {

	private const ACTION_ALLOW     = 'allow';
	private const ACTION_BLOCK     = 'block';
	private const ACTION_CHALLENGE = 'challenge';

	private const ACTION_PRIORITY = array(
		self::ACTION_ALLOW     => 0,
		self::ACTION_BLOCK     => 1,
		self::ACTION_CHALLENGE => 2,
	);

	/** @var Request */
	private $request;
	/** @var ExpressionCompiler */
	private $compiler;
	/** @var CustomRulesLogsRepository */
	private $logs;

	public static function inspect(): void {
		( new self( Request::instance(), new ExpressionCompiler(), new CustomRulesLogsRepository() ) )->run();
	}

	public function __construct(
		Request $request,
		ExpressionCompiler $compiler,
		CustomRulesLogsRepository $logs
	) {
		$this->request  = $request;
		$this->compiler = $compiler;
		$this->logs     = $logs;
	}

	public function run(): void {
		if ( WafExemptions::is_admin_request() ) {
			return;
		}

		if ( WafExemptions::is_self_request() ) {
			return;
		}

		if ( WafExemptions::is_challenge_endpoint( $this->request ) ) {
			return;
		}

		// The panel's signed push, its proxy-detection callback or its performance host
		// proof callback, not visitor traffic.
		if ( WafExemptions::is_webhook_request( $this->request ) || WafExemptions::is_proxy_detection_callback( $this->request ) || WafExemptions::is_performance_host_proof( $this->request ) ) {
			return;
		}

		// The access-rules allowlist outranks the custom-rule set: an allowlisted
		// client matches no expression here.
		if ( WafExemptions::is_allowlisted( $this->request ) ) {
			return;
		}

		$rules = $this->get_active_rules();
		if ( empty( $rules ) ) {
			return;
		}

		$context = $this->build_context();

		foreach ( $rules as $rule ) {
			$action = (string) $rule->action;

			// The action is compile input, not only a verdict input: a permissive
			// rule must not get the leaf's BAD_UTF8 byte-mode fallback, whose
			// answer can be wider than the /u pattern's.
			$permissive = self::ACTION_ALLOW === $action;

			$matcher = $this->compiler->compile( (string) $rule->expression, $permissive );
			if ( null === $matcher ) {
				// The expression no longer compiles — a stored-configuration
				// fault, already refused at write time by ExpressionValidator —
				// or names a field only the Trafficmind edge can read.
				// Deliberately not the runtime-failure path below: one malformed
				// rule must not start blocking every visitor.
				continue;
			}

			$verdict = $matcher( $context );

			// An `allow` match returns early and skips every remaining custom
			// rule, so it is the one permissive action here: an expression the
			// engine could not evaluate must not grant it. For block/challenge
			// the same undecided result resolves to matched.
			if ( ! ExpressionVerdict::matched( $verdict, $permissive ) ) {
				continue;
			}

			$details = array(
				'rule_id'     => (string) $rule->id,
				'expression'  => (string) $rule->expression,
				'rule_action' => $action,
			);

			if ( null === $verdict ) {
				$details += ExpressionVerdict::engine_error_details();
			}

			$this->logs->record_hit( (string) $rule->id );

			if ( self::ACTION_ALLOW === $action ) {
				// Recorded beside the verdict, never as one: the request stays
				// ordinary traffic and a later layer may still block it. The
				// expression is network configuration, so only the id is kept.
				$this->request->set_allow_match(
					array(
						'layer'   => 'custom_rule',
						'rule_id' => (string) $rule->id,
					)
				);
				return;
			}

			if ( self::ACTION_CHALLENGE === $action ) {
				$this->request->set_verdict( RequestLogType::SYSTEM_TYPE_CHALLENGE_BY_CUSTOM_RULE, $details );
				$this->challenge();
				return;
			}

			$this->request->set_verdict( RequestLogType::SYSTEM_TYPE_BLOCK_BY_CUSTOM_RULE, $details );
			$this->block();
		}
	}

	/**
	 * Build a per-request context map consumed by compiled matchers.
	 *
	 * @return array<string,mixed>
	 */
	private function build_context(): array {
		return array(
			'ip'               => $this->request->get_ip(),
			'country'          => $this->request->get_country(),
			'uri'              => $this->request->get_uri(),
			'uri_path'         => $this->request->get_uri_path(),
			'uri_query_string' => $this->request->get_uri_query_string(),
			'cookie'           => $this->request->get_cookie(),
			'referer'          => $this->request->get_referer(),
			'method'           => $this->request->get_method(),
			'http_version'     => $this->request->get_http_version(),
			'user_agent'       => $this->request->get_user_agent(),
			'x_forwarded_for'  => $this->request->get_x_forwarded_for(),
			'mime_type'        => $this->request->get_mime_type(),
			'body'             => $this->request->get_body(),
		);
	}

	/**
	 * Fetch active custom rules sorted by action priority.
	 *
	 * @return \stdClass[]
	 */
	private function get_active_rules(): array {
		global $wpdb;

		$cache_key = 'custom_rules';
		$cached    = wp_cache_get( $cache_key, DURABL_PREFIX . 'waf' );

		if ( false !== $cached ) {
			return $cached;
		}

		$table = CustomRule::table();

		$suppress = $wpdb->suppress_errors();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $table is a hardcoded constant; no request data is interpolated.
		$rules = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			"SELECT LOWER(HEX(id)) AS id, `action`, `expression` FROM `{$table}` WHERE `enabled` = 1"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $suppress );

		$rules = is_array( $rules ) ? $rules : array();

		StableSort::usort(
			$rules,
			static function ( $a, $b ): int {
				$pa = self::ACTION_PRIORITY[ $a->action ] ?? PHP_INT_MAX;
				$pb = self::ACTION_PRIORITY[ $b->action ] ?? PHP_INT_MAX;
				return $pa <=> $pb;
			}
		);

		wp_cache_set( $cache_key, $rules, DURABL_PREFIX . 'waf', 300 );

		return $rules;
	}

	private function challenge(): void {
		if ( ChallengeService::has_valid_cookie( $this->request ) ) {
			return;
		}
		WafErrorPage::challenge( $this->request->get_uri() );
	}

	private function block(): void {
		WafErrorPage::forbidden();
	}
}
