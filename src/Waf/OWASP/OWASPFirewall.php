<?php
namespace Durabl\Plugin\Waf\OWASP;

use Durabl\Plugin\Http\InspectionLimits;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Http\RequestArgs;
use Durabl\Plugin\Logging\Redactor;
use Durabl\Plugin\Model\OWASPRule;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Service\OWASPSettingsService;
use Durabl\Plugin\Tools\PcreError;
use Durabl\Plugin\Waf\OWASP\Engine\InitializationHelpers;
use Durabl\Plugin\Waf\OWASP\Engine\RequestVariables;
use Durabl\Plugin\Waf\OWASP\Engine\RuleEvaluator;
use Durabl\Plugin\Waf\OWASP\Exclusions\ChallengePayloadExclusion;
use Durabl\Plugin\Waf\OWASP\Exclusions\CspLearningReportExclusion;
use Durabl\Plugin\Waf\OWASP\Exclusions\PasswordFieldExclusion;
use Durabl\Plugin\Waf\OWASP\Exclusions\PublicFormExclusion;
use Durabl\Plugin\Waf\OWASP\Exclusions\RuleExclusionSet;
use Durabl\Plugin\Waf\OWASP\Exclusions\SignedInFieldExclusion;
use Durabl\Plugin\Waf\OWASP\Exclusions\UserSettingsCookieExclusion;
use Durabl\Plugin\Waf\OWASP\Exclusions\WordPressRuleExclusions;
use Durabl\Plugin\Waf\OWASP\Transform\TransformPipeline;
use Durabl\Plugin\Waf\WafErrorPage;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * The local OWASP layer: the CRS rules the edge runs, generated from the pinned CRS release
 * (`resources/owasp-crs/`, `make crs-php`), evaluated against the request by
 * {@see RuleEvaluator}, scored and enforced with the settings on the WAF Rules screen.
 *
 * @phpstan-import-type Link from RuleEvaluator
 */
class OWASPFirewall {

	/** The generated rule data, relative to the plugin directory. */
	const RULES_FILE = 'resources/owasp-crs/rules.php';

	/** The transaction variables a request starts with, relative to the plugin directory. */
	const TX_FILE = 'resources/owasp-crs/tx.php';

	/** The CRS initialization helpers that select a body processor ({@see InitializationHelpers}). */
	const HELPERS_FILE = 'resources/owasp-crs/helpers.php';

	private const MATCH_VALUE_MAX_LEN   = 256;
	private const MATCH_MATCHED_MAX_LEN = 256;
	private const MATCH_KEY_MAX_LEN     = 128;

	/**
	 * Cookie name prefixes that carry a session whatever the rest of the name: WordPress's
	 * sign-in cookies (`wordpress_logged_in_<hash>`, `wordpress_sec_<hash>`, …) and the
	 * WooCommerce session.
	 */
	private const SESSION_COOKIE_PREFIXES = array( 'wordpress_', 'wp_woocommerce_session_' );

	/**
	 * How much of a value is redacted. Stored evidence is cut to 256 bytes anyway; the
	 * window keeps redaction of a megabyte body bounded.
	 */
	private const REDACTION_WINDOW = 4096;

	/**
	 * Headers that carry a credential by name. A fixed list: the headers WordPress and
	 * common API clients send a credential in, not every header whose name sounds like one.
	 */
	private const CREDENTIAL_HEADERS = array( 'authorization', 'proxy-authorization', 'x-wp-nonce', 'x-api-key', 'x-auth-token', 'x-access-token', 'x-csrf-token', 'x-xsrf-token' );

	/** @var Request */
	private $request;
	/**
	 * The request's secrets ({@see self::secrets()}); collected on the first match.
	 *
	 * @var array<string, true>|null
	 */
	private $secrets;
	/**
	 * The rules by id, read from the generated file on first use ({@see self::rules_config()}).
	 *
	 * @var array<int, array{phase: int, links: list<Link>, exclusions?: list<string>}>|null
	 */
	private $config;
	/**
	 * The CRS initialization helpers, read on first use ({@see self::helpers_config()}).
	 *
	 * @var array<int, array{processor: string, link: Link}>|null
	 */
	private $helpers;
	/** @var TransformPipeline */
	private $transform_pipeline;
	/** @var WordPressRuleExclusions */
	private $wp_exclusions;

	/** @var ChallengePayloadExclusion */
	private $challenge_exclusion;

	/** @var CspLearningReportExclusion */
	private $csp_report_exclusion;

	/** @var PasswordFieldExclusion */
	private $password_exclusion;

	/** @var PublicFormExclusion */
	private $public_form_exclusion;

	/** @var SignedInFieldExclusion */
	private $signed_in_exclusion;

	/** @var UserSettingsCookieExclusion */
	private $user_settings_exclusion;
	/**
	 * Whether the request is in the trusted body-limit tier ({@see InspectionLimits}).
	 *
	 * @var bool
	 */
	private $trusted = false;

	public static function inspect(): void {
		( new self( Request::instance() ) )->run();
	}

	public function __construct( Request $request ) {
		$this->request             = $request;
		$this->transform_pipeline  = new TransformPipeline();
		$this->wp_exclusions       = new WordPressRuleExclusions( $request );
		$this->challenge_exclusion = new ChallengePayloadExclusion( $request );

		$this->csp_report_exclusion = new CspLearningReportExclusion( $request );
		$this->password_exclusion   = new PasswordFieldExclusion( $request );

		$this->public_form_exclusion = new PublicFormExclusion( $request );
		$this->signed_in_exclusion   = new SignedInFieldExclusion( $request );

		$this->user_settings_exclusion = new UserSettingsCookieExclusion( $request );
	}

	/**
	 * The generated rule data, loaded when the first rule is about to run: a request the
	 * engine leaves alone (mode off, an administrator's own request, a self-request, the
	 * allowlist) reads none of its half a megabyte, which without OPcache is parsed on every
	 * request, WP-CLI and cron included.
	 *
	 * @return array<int, array{phase: int, links: list<Link>, exclusions?: list<string>}>
	 */
	private function rules_config(): array {
		if ( null === $this->config ) {
			$this->config = require dirname( __DIR__, 3 ) . '/' . self::RULES_FILE;
		}

		return $this->config;
	}

	/**
	 * The generated initialization helpers, read when the rules are about to run.
	 *
	 * @return array<int, array{processor: string, link: Link}>
	 */
	private function helpers_config(): array {
		if ( null === $this->helpers ) {
			$this->helpers = require dirname( __DIR__, 3 ) . '/' . self::HELPERS_FILE;
		}

		return $this->helpers;
	}

	public function run(): void {
		// Only an administrator's own request skips inspection, not every request their
		// browser sends: a link followed from another site is scored like anyone's.
		if ( WafExemptions::is_first_party_admin_request( $this->request ) ) {
			return;
		}

		if ( WafExemptions::is_self_request() ) {
			return;
		}

		// No exemption for the Altcha routes: they loop only through a layer that
		// challenges, and the verify request carries client-controlled headers, cookies
		// and a JSON body that a plugin may store, so it is inspected like any other.

		// The panel's signed push or its proxy-detection callback: inspecting the
		// body as untrusted input can only yield false positives.
		if ( WafExemptions::is_webhook_request( $this->request ) || WafExemptions::is_proxy_detection_callback( $this->request ) ) {
			return;
		}

		// Allowlisted client — no anomaly scoring at all, so a trusted integration
		// posting payloads that look like an attack is never blocked.
		if ( WafExemptions::is_allowlisted( $this->request ) ) {
			return;
		}

		$mode = OWASPSettingsService::mode();

		if ( OWASPSettingsService::OWASP_MODE_OFF === $mode ) {
			return;
		}

		$threshold = OWASPSettingsService::anomaly_threshold();

		$this->apply_body_tier();

		$limit = $this->uninspectable();
		if ( null !== $limit ) {
			$this->refuse( $mode, $threshold, $limit );
			return;
		}

		$variables = new RequestVariables( $this->request );
		$variables->leave_out_body_fields( $this->password_exclusion->excluded_args() );
		$evaluator = new RuleEvaluator( $variables, $this->transform_pipeline, require dirname( __DIR__, 3 ) . '/' . self::TX_FILE );
		$time_ms   = InspectionLimits::get()['time_ms'];
		$started   = microtime( true );
		$evaluator->limit_time( $time_ms / 1000 );
		InitializationHelpers::apply( $this->helpers_config(), $evaluator, $variables );

		$matched          = array();
		$score            = 0;
		$evidence_by_rule = array();

		// Engine failures are scored apart from matches and folded in once, below.
		$engine_error_score = 0;

		$config = $this->rules_config();

		foreach ( $this->in_rule_order( $this->get_active_rules() ) as $rule ) {
			$id     = (int) $rule->id;
			$exact  = $this->excluded_exactly( $id );
			$result = $evaluator->evaluate( $config[ $id ], $this->excluded_args( $id ), $this->wp_exclusions->excluded_headers( $id ), $exact['names'], $exact['fields'], $exact['members'] );

			if ( $evaluator->timed_out() ) {
				// The rest of the rule set was never evaluated: uninspectable, like a body
				// past its limit, and refused in block mode whatever has scored so far.
				$this->refuse(
					$mode,
					$threshold,
					array(
						'reason'   => 'inspection_time',
						'observed' => (int) round( ( microtime( true ) - $started ) * 1000 ),
						'limit'    => $time_ms,
					)
				);
				return;
			}

			if ( null === $result ) {
				continue;
			}

			$matched[] = $rule;

			if ( null !== $result['error'] ) {
				// One undecidable request, not N findings. Every rule sharing a
				// transform stumbles over the same bytes, so charging each of
				// them its own severity multiplies a single root cause by the
				// size of the rule set. Take the highest severity among them and
				// add it once, after the loop: order-independent, and still enough
				// for one CRITICAL failure to reach the default threshold on its
				// own (CRS does the same in rule 200005). Every failing rule is
				// still recorded in `matched` and in the evidence.
				$evidence_by_rule[ $id ] = $this->engine_error_evidence( $result['var'], $result['error'] );
				$engine_error_score      = max( $engine_error_score, OWASPSeverity::score( $rule->severity ) );
				continue;
			}

			// The edge's score: the severity once per matched variable member, once for a
			// chain (go-web-server calculateRuleAnomalyScore), so the threshold on the WAF
			// Rules screen means the same here and there.
			$evidence_by_rule[ $id ]          = $this->evidence( $result['var'], $result['value'], $result['matched'], $result['key'] );
			$evidence_by_rule[ $id ]['count'] = $result['count'];
			$score                           += OWASPSeverity::score( $rule->severity ) * max( 1, $result['count'] );
		}

		$score += $engine_error_score;

		if ( empty( $matched ) || $score < $threshold ) {
			$this->note_unscored_pass( $mode );
			return;
		}

		$top              = $matched[0];
		$matched_rule_ids = array();
		foreach ( $matched as $rule ) {
			$matched_rule_ids[] = (int) $rule->id;
		}

		$details = array(
			'mode'           => $mode,
			'rules'          => $matched_rule_ids,
			'owasp_group_id' => isset( $top->owasp_group_id ) ? (int) $top->owasp_group_id : null,
			'matches'        => $evidence_by_rule,
		);

		$this->request->set_owasp_match( array_merge( $details, $this->inspection_notes() ) );

		if ( OWASPSettingsService::OWASP_MODE_BLOCK === $mode ) {
			$this->request->set_verdict(
				RequestLogType::SYSTEM_TYPE_CORAZA_WAF,
				array(),
				$score
			);
			$this->block();
		} else {
			$this->request->set_verdict(
				RequestLogType::SYSTEM_TYPE_PROXY,
				array(),
				$score
			);
		}
	}

	/**
	 * The active rules the generated data holds, phase 1 before phase 2 and by id within a
	 * phase — the order CRS runs them in, which a rule reading a variable another set relies on.
	 *
	 * @param \stdClass[] $rules
	 * @return \stdClass[]
	 */
	private function in_rule_order( array $rules ): array {
		$config = $this->rules_config();
		$rules  = array_values(
			array_filter(
				$rules,
				function ( \stdClass $rule ) use ( $config ): bool {
					return isset( $config[ (int) $rule->id ] );
				}
			)
		);

		usort(
			$rules,
			function ( \stdClass $a, \stdClass $b ) use ( $config ): int {
				$phase = $config[ (int) $a->id ]['phase'] <=> $config[ (int) $b->id ]['phase'];

				return 0 !== $phase ? $phase : (int) $a->id <=> (int) $b->id;
			}
		);

		return $rules;
	}

	/**
	 * The argument names whose values a rule leaves out: the editor's content for the rules
	 * ordinary content sets off ({@see WordPressRuleExclusions::editor_content_excluded_args()}),
	 * and on the Altcha requests and the CSP learning reports what their own exclusions leave
	 * out. The password fields of WordPress's forms are left out of every rule by their exact
	 * names, not through this list ({@see PasswordFieldExclusion}).
	 *
	 * @return list<string>
	 */
	private function excluded_args( int $id ): array {
		return array_values(
			array_merge(
				$this->wp_exclusions->editor_content_excluded_args( $id ),
				$this->challenge_exclusion->excluded_args( $id ),
				$this->csp_report_exclusion->excluded_args( $id )
			)
		);
	}

	/**
	 * What a rule leaves out by exact name as sent: the password fields of WordPress's forms for
	 * every rule ({@see PasswordFieldExclusion}), the fields of its anonymous forms for the rules
	 * listed for each ({@see PublicFormExclusion}), what it sends for a signed-in user
	 * ({@see SignedInFieldExclusion}), its interface settings cookies
	 * ({@see UserSettingsCookieExclusion}), and the editor's helper fields
	 * ({@see WordPressRuleExclusions::for_rule()}).
	 *
	 * @return array{fields: list<string>, names: list<string>, members: array<string, list<array{0: string, 1: string|null}>>}
	 */
	private function excluded_exactly( int $id ): array {
		return RuleExclusionSet::merge(
			array(
				'fields'  => $this->password_exclusion->excluded_args(),
				'names'   => $this->password_exclusion->excluded_names(),
				'members' => array(),
			),
			$this->public_form_exclusion->for_rule( $id ),
			$this->signed_in_exclusion->for_rule( $id ),
			$this->user_settings_exclusion->for_rule( $id ),
			$this->wp_exclusions->for_rule( $id )
		);
	}

	/**
	 * The limit a request is over, or null when it can be inspected completely.
	 *
	 * A body cut at the inspection limit, an argument list cut at the count limit, an
	 * argument set too large to scan, or a content-encoded body the engine cannot read would
	 * each leave bytes WordPress receives that no rule saw. That is not inspected in part:
	 * {@see self::run()} refuses the request in block mode, whatever the threshold and the
	 * rule overrides — a score could be outvoted by a high threshold or a disabled rule.
	 * Only a parameter-bearing body counts against the body limit, so file uploads (multipart,
	 * a declared binary type whose content is not parameters) are not refused here.
	 *
	 * @return array{reason:string, observed:int, limit:int}|null
	 */
	private function uninspectable(): ?array {
		$request = $this->request;
		$tier    = InspectionLimits::for_tier( $this->trusted );
		$limits  = InspectionLimits::get();

		// The body limit is judged from the bytes read and the body's kind alone, before the
		// arguments are built: an oversized body is refused without paying for its parsing.
		// A content-encoded body is left to the check below, which names it.
		if ( $request->is_body_overflow() && ! $this->is_content_encoded() ) {
			$kind = RequestArgs::classify_body( $request->get_raw_body(), $request->get_header( 'Content-Type' ), array(), array(), true );

			if ( in_array( $kind, RequestArgs::PARAMETER_BEARING, true ) ) {
				return array(
					'reason'   => 'body_bytes',
					'observed' => max( $request->body_limit() + 1, (int) $request->get_header( 'Content-Length' ) ),
					'limit'    => $tier['body_bytes'],
				);
			}
		}

		$args = $request->args();

		if ( $args->is_encoded() ) {
			return array(
				'reason'   => 'encoded_body',
				'observed' => 0,
				'limit'    => 0,
			);
		}

		if ( $args->args_overflow() ) {
			return array(
				'reason'   => 'args_count',
				'observed' => $args->count(),
				'limit'    => $limits['args'],
			);
		}

		if ( $args->combined_size() > $tier['args_bytes'] ) {
			return array(
				'reason'   => 'args_bytes',
				'observed' => $args->combined_size(),
				'limit'    => $tier['args_bytes'],
			);
		}

		return null;
	}

	/**
	 * Record, for a request that was inspected and not blocked, what the rules could not do
	 * with it ({@see self::inspection_notes()}). Nothing is added to a request that was
	 * inspected completely, so an ordinary pass stays out of the details; the recorder
	 * persists this only where it writes a row anyway, and `rules` stays absent, so the
	 * request is not counted as a rule match.
	 */
	private function note_unscored_pass( string $mode ): void {
		$notes = $this->inspection_notes();

		if ( array() !== $notes ) {
			$this->request->set_owasp_match( array_merge( array( 'mode' => $mode ), $notes ) );
		}
	}

	/**
	 * What was not inspected completely, for the request's details; empty when everything was.
	 *
	 * `reqbody_error` says the body did not parse as its type declares (the rules read it as
	 * raw text and as one argument). `inspection` lists every reason the request was only
	 * partly inspected, with the size of the body and the body-limit tier it was held to.
	 *
	 * @return array{reqbody_error?: true, inspection?: array{partial: true, reasons: list<string>, body_bytes: int, tier: string}}
	 */
	private function inspection_notes(): array {
		$args    = $this->request->args();
		$reasons = array();
		$notes   = array();

		if ( $args->has_body_error() ) {
			$notes['reqbody_error'] = true;
			$reasons[]              = 'body_error';
		}

		if ( RequestArgs::BODY_MULTIPART === $args->body_kind() && array() !== $args->files() ) {
			$reasons[] = 'multipart_file_contents';
		}

		if ( RequestArgs::BODY_BINARY === $args->body_kind() && '' !== $this->request->get_raw_body() ) {
			$reasons[] = 'binary_body';
		}

		if ( array() !== $reasons ) {
			$notes['inspection'] = array(
				'partial'    => true,
				'reasons'    => $reasons,
				'body_bytes' => strlen( $this->request->get_raw_body() ),
				'tier'       => $this->trusted ? 'trusted' : 'default',
			);
		}

		return $notes;
	}

	/**
	 * Move a signed-in user who holds the capability of an editor route to the trusted body
	 * tier. Identity is checked only for a body past the default limit, so the common request
	 * pays nothing; everyone else stays in the default tier and is refused past it.
	 */
	private function apply_body_tier(): void {
		if ( ! $this->request->is_body_overflow() || ! $this->wp_exclusions->holds_editor_capability() ) {
			return;
		}

		$this->trusted = true;
		$this->request->widen_body_limit( InspectionLimits::for_tier( true )['body_bytes'] );
	}

	/** Whether the request declares a content encoding other than `identity`. */
	private function is_content_encoded(): bool {
		$encoding = strtolower( trim( $this->request->get_header( 'Content-Encoding' ) ) );

		return '' !== $encoding && 'identity' !== $encoding;
	}

	/**
	 * Record an uninspectable request and, in block mode, refuse it.
	 *
	 * Recorded with the threshold as its score so every report that lists OWASP events keeps
	 * it; `rules` is empty because no rule ran, and `limit` says why.
	 *
	 * @param array{reason:string, observed:int, limit:int} $limit
	 */
	private function refuse( string $mode, int $threshold, array $limit ): void {
		$this->request->set_owasp_match(
			array(
				'mode'           => $mode,
				'rules'          => array(),
				'owasp_group_id' => null,
				'matches'        => array(),
				'limit'          => $limit,
			)
		);

		$names   = array(
			'encoded_body'    => 'Compressed request body',
			'inspection_time' => 'Request too complex to inspect',
		);
		$details = array( 'rule_name' => $names[ $limit['reason'] ] ?? 'Request too large to inspect' );

		if ( OWASPSettingsService::OWASP_MODE_BLOCK !== $mode ) {
			$this->request->set_verdict( RequestLogType::SYSTEM_TYPE_PROXY, $details, max( 1, $threshold ) );
			return;
		}

		$this->request->set_verdict( RequestLogType::SYSTEM_TYPE_CORAZA_WAF, $details, max( 1, $threshold ) );

		if ( 'encoded_body' === $limit['reason'] ) {
			WafErrorPage::unsupported_encoding();
		} elseif ( 'inspection_time' === $limit['reason'] ) {
			WafErrorPage::forbidden();
		} else {
			WafErrorPage::payload_too_large();
		}
	}
	/**
	 * Fetch active WAF rules for the current paranoia level from cache or DB.
	 *
	 * @return \stdClass[]
	 */
	private function get_active_rules(): array {
		global $wpdb;

		$paranoia_level = OWASPSettingsService::paranoia_level();
		$cache_key      = 'active_rules_pl' . $paranoia_level;
		$cached         = wp_cache_get( $cache_key, DURABL_PREFIX . 'waf' );

		if ( false !== $cached ) {
			return $cached;
		}

		$table = OWASPRule::table();

		$suppress = $wpdb->suppress_errors();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare(); the table name is bound with %i.
		$rules = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `owasp_group_id`, `severity` FROM %i
				 WHERE `enabled_override` = 1
				    OR ( `enabled_override` IS NULL AND `paranoia_level` <= %d )',
				$table,
				$paranoia_level
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $suppress );

		$rules = is_array( $rules ) ? $rules : array();

		wp_cache_set( $cache_key, $rules, DURABL_PREFIX . 'waf', 300 );

		return $rules;
	}
	/**
	 * Build a truncated match-evidence record for storage in details.owasp.matches.
	 *
	 * @return array{var:string,value:string,matched:string,key:string}
	 */
	private function evidence( string $variable, string $value, string $matched, string $key ): array {
		list( $value, $matched ) = $this->redact_evidence( $variable, $value, $matched, $key );

		// $variable is a controlled label (safe ASCII); request-derived fields are
		// redacted above, then truncated and stripped of invalid UTF-8 — see
		// sanitize_evidence().
		return array(
			'var'     => $variable,
			'value'   => self::sanitize_evidence( $value, self::MATCH_VALUE_MAX_LEN ),
			'matched' => self::sanitize_evidence( $matched, self::MATCH_MATCHED_MAX_LEN ),
			'key'     => self::sanitize_evidence( $key, self::MATCH_KEY_MAX_LEN ),
		);
	}
	/**
	 * The evidence without the request's secrets ({@see Redactor}).
	 *
	 * The field is hidden, not the request, so the administrator still sees what an
	 * attack sent in an ordinary field or cookie. A value that is a secret keeps neither
	 * its value nor its matched substring: a parameter with a secret name, or a value
	 * equal to one, to a session cookie, to the `Cookie` header, to a credential header
	 * or to an XML body (see {@see self::secrets()}). Any other value is redacted by name and shape: a URI, a
	 * path or an absolute URL as a URI, the request line's target as a URI, anything else
	 * as text, then as a form, then as text again.
	 *
	 * The matched substring comes from the rule's transformed input, so it is kept only
	 * where it still shows in the redacted value; a fragment of a secret the redaction
	 * removed does not.
	 *
	 * Best effort by design: a secret the client repeats under an ordinary name is not
	 * looked for. The rule id, the variable and the anomaly score do not depend on the
	 * evidence and are never affected.
	 *
	 * @return array{0: string, 1: string} The value and the matched substring.
	 */
	private function redact_evidence( string $variable, string $value, string $matched, string $key ): array {
		$hidden = '' === $matched ? '' : Redactor::MARKER;

		if ( ( '' !== $key && Redactor::is_secret_name( $key, Redactor::CREDENTIALS ) )
			|| isset( $this->secrets()[ $value ] ) ) {
			return array( Redactor::MARKER, $hidden );
		}

		// Cut before redaction, to bound its cost.
		$window  = (string) substr( $value, 0, self::REDACTION_WINDOW );
		$matched = (string) substr( $matched, 0, self::MATCH_MATCHED_MAX_LEN );

		if ( 'REQUEST_LINE' === $variable && 1 === preg_match( '#^(\S++ )(\S++)((?: \S++)?)$#D', $window, $line ) ) {
			// The method and the protocol around the request target, which is a URI.
			$redacted = $line[1] . Redactor::redact_text( Redactor::redact_uri( $line[2], Redactor::CREDENTIALS ), true, Redactor::CREDENTIALS ) . $line[3];
		} elseif ( 'REQUEST_URI' === $variable || 'REQUEST_URI_RAW' === $variable || 0 === strpos( $window, '/' ) || 1 === preg_match( '#^[a-z][a-z0-9+.-]*+://#i', $window ) ) {
			$redacted = Redactor::redact_text( Redactor::redact_uri( $window, Redactor::CREDENTIALS ), true, Redactor::CREDENTIALS );
		} else {
			// A body that is not a form (JSON) loses its secret fields before the form pass, which
			// re-encodes a value it changed and would hide the field names from the JSON pass.
			$redacted = Redactor::redact_text( Redactor::redact_query( Redactor::redact_text( $window, true, Redactor::CREDENTIALS ), Redactor::CREDENTIALS ), true, Redactor::CREDENTIALS );
		}

		if ( '' !== $matched ) {
			// An unchanged window proves nothing about a match taken past its end.
			$unchanged  = $redacted === $window && strlen( $value ) <= self::REDACTION_WINDOW;
			$normalised = self::normalise( $matched );
			$shown      = $unchanged || '' === $normalised || false !== strpos( self::normalise( $redacted ), $normalised );
			$matched    = $shown ? Redactor::redact_text( $matched, true, Redactor::CREDENTIALS ) : Redactor::MARKER;
		}

		return array( $redacted, $matched );
	}
	/** Lower case, decoded and without whitespace: the shape most transforms leave. */
	private static function normalise( string $text ): string {
		return strtolower( (string) preg_replace( '/\s++/', '', urldecode( $text ) ) );
	}
	/**
	 * The values hidden wherever an evidence value is exactly one of them, collected once
	 * per request: each parameter with a secret name (a JSON field also by its own name,
	 * the last segment of `json.<path>`), each session cookie ({@see self::is_session_cookie()})
	 * and the whole `Cookie` header, which nearly always carries one, each header
	 * on {@see self::CREDENTIAL_HEADERS}, and an XML body (XML-RPC carries the password
	 * with no parameter name to find it by). An unnamed sweep such as `TARGET_ALL` reaches
	 * these values without their names.
	 *
	 * When a secret-named parameter is present, so are the decoded query and the decoded
	 * form body: there a secret holding an `&` splits its pair, so the redaction by name
	 * would leave the part after the `&` standing as a pair of its own. The raw forms keep
	 * the `&` encoded and are redacted by name.
	 *
	 * @return array<string, true>
	 */
	private function secrets(): array {
		if ( null !== $this->secrets ) {
			return $this->secrets;
		}

		$whole  = array( $this->request->get_header( 'Cookie' ) );
		$secret = false;
		foreach ( array_merge( $this->request->get_arg_pairs(), $this->request->args()->args() ) as $pair ) {
			if ( Redactor::is_secret_name( $pair['name'], Redactor::CREDENTIALS )
				|| Redactor::is_secret_name( self::field_name( $pair['name'] ), Redactor::CREDENTIALS ) ) {
				$whole[] = $pair['value'];
				$secret  = $secret || '' !== $pair['value'];
			}
		}
		if ( $secret ) {
			if ( $this->request->get_decoded_query() !== $this->request->get_raw_query() ) {
				$whole[] = $this->request->get_decoded_query();
			}
			if ( $this->request->get_body() !== $this->request->get_raw_body() ) {
				$whole[] = $this->request->get_body();
			}
		}
		foreach ( $this->request->get_cookie_arg_pairs() as $pair ) {
			if ( self::is_session_cookie( $pair['name'] ) ) {
				$whole[] = $pair['value'];
			}
		}
		foreach ( $this->request->get_headers() as $name => $value ) {
			if ( in_array( strtolower( (string) $name ), self::CREDENTIAL_HEADERS, true ) ) {
				$whole[] = (string) $value;
			}
		}
		$raw_body = $this->request->get_raw_body();
		if ( 0 === strpos( ltrim( $raw_body ), '<' ) || false !== stripos( $this->request->get_header( 'Content-Type' ), 'xml' ) ) {
			$whole[] = $raw_body;
			$whole[] = $this->request->get_body();
		}

		$this->secrets = array();
		foreach ( $whole as $item ) {
			if ( '' !== $item ) {
				$this->secrets[ $item ] = true;
			}
		}

		return $this->secrets;
	}
	/**
	 * Whether a cookie carries a session: a WordPress sign-in cookie, the WooCommerce
	 * session, or a name the secret vocabulary marks (`PHPSESSID`, `*session*`, `*token*`,
	 * `*auth*`). Any other cookie (`lang`, a currency, a consent choice) is evidence like
	 * any other value, so an injection sent in it stays readable.
	 */
	private static function is_session_cookie( string $name ): bool {
		foreach ( self::SESSION_COOKIE_PREFIXES as $prefix ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				return true;
			}
		}

		return Redactor::is_secret_name( $name, Redactor::CREDENTIALS );
	}
	/**
	 * The name a parameter's value is filed under: a JSON field ({@see Request::get_arg_pairs()}
	 * names it `json.<path>`) by its own key, the last segment that is not a list index, so
	 * `json.user.password` and `json.pwd.0` read as `password` and `pwd`. Any other name as is.
	 */
	private static function field_name( string $name ): string {
		if ( 0 !== strpos( $name, 'json.' ) ) {
			return $name;
		}

		$segments = explode( '.', (string) substr( $name, 5 ) );
		$last     = (string) array_pop( $segments );
		while ( ctype_digit( $last ) && array() !== $segments ) {
			$last = (string) array_pop( $segments );
		}

		return $last;
	}
	/**
	 * Evidence for a rule whose evaluation ended in a PCRE engine failure.
	 *
	 * Deliberately carries no request bytes. On an engine error there is no
	 * matched substring, and the candidate is up to MAX_BODY_BYTES of
	 * attacker-chosen input with no detection value — storing a slice of it would
	 * only add credentials/PII to `details`, which the WAF context file already
	 * flags as sensitive. The variable label is a controlled ASCII constant and
	 * the error name comes from a fixed map, never from request data.
	 *
	 * @return array{var:string,value:string,matched:string,key:string,error:string}
	 */
	private function engine_error_evidence( string $variable, int $code ): array {
		return array(
			'var'     => $variable,
			'value'   => '',
			'matched' => '',
			'key'     => '',
			'error'   => PcreError::name( $code ),
		);
	}
	/**
	 * Make a request-derived string safe to store in the `details` JSON column:
	 * truncate to a byte cap, then strip invalid UTF-8. `details` is a JSON column,
	 * so a single non-UTF-8 byte would make wp_json_encode() fail and drop the whole
	 * details blob (including owasp.rules). Truncation runs first because a byte-wise
	 * cut can itself split a multibyte character.
	 */
	private static function sanitize_evidence( string $value, int $max ): string {
		return wp_check_invalid_utf8( self::truncate( $value, $max ), true );
	}
	private static function truncate( string $value, int $max ): string {
		return strlen( $value ) > $max ? (string) substr( $value, 0, $max ) : $value;
	}
	private function block(): void {
		WafErrorPage::forbidden();
	}
}
