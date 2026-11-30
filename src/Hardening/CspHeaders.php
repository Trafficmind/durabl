<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * The request-path half of the Content Security Policy: the one
 * `Content-Security-Policy` header this plugin sends on front-end pages, built from the
 * Security headers policy.
 *
 * - Front-end pages only (`send_headers`). wp-admin and `wp-login.php` are not covered:
 *   core and other plugins print inline scripts there, which a strict `script-src`
 *   would block and lock administrators out of their own screens. REST, `admin-ajax.php`
 *   and `xmlrpc.php` answer with data a browser does not render, and none of them runs
 *   `send_headers` anyway.
 * - An oEmbed `/embed/` page is framed by other sites by design, so `frame-ancestors`
 *   (with the embedding domains in it) is left out there. Whether a page is an embed
 *   is known only once the main query ran, which on WordPress before 6.1 is after
 *   `send_headers`: the header is sent for an ordinary page and exchanged on
 *   `template_redirect` for an embed.
 * - A `Content-Security-Policy` the theme, another plugin or core already set is kept,
 *   and this one is added beside it: a browser enforces every policy it receives, so a
 *   second one can only restrict further.
 * - While learning mode runs ({@see CspLearning}), the ticked, valid source rows go into
 *   `Content-Security-Policy-Report-Only` whether the card is on or off, and the enforced
 *   header keeps only `frame-ancestors`, `sandbox` and `upgrade-insecure-requests` while
 *   the card is on. No `report-uri`: the collector script reads the violations in the page
 *   ({@see CspLearningScript}). Once the session ends the usual header returns by itself.
 */
final class CspHeaders {

	public const HEADER = 'Content-Security-Policy';

	public const HEADER_REPORT_ONLY = 'Content-Security-Policy-Report-Only';

	/** The rows still enforced while learning mode runs. */
	public const ENFORCED_WHILE_LEARNING = array(
		ContentSecurityPolicy::FRAME_ANCESTORS,
		ContentSecurityPolicy::SANDBOX,
		ContentSecurityPolicy::UPGRADE_INSECURE_REQUESTS,
	);

	/**
	 * The inputs {@see self::front_value()} last read — the policy, whether the card is on
	 * and whether learning mode runs — and the values built from them.
	 *
	 * @var array{inputs: array{policy: array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}|null, enabled: bool, learning: bool}, values: array<string, string>}|null
	 */
	private static $memo = null;

	/**
	 * The value this request sent, for the embed exchange; null when it sent none.
	 *
	 * @var string|null
	 */
	private static $sent = null;

	public static function register_hooks(): void {
		if ( '' === self::front_value( false ) && '' === self::report_only_value() ) {
			return;
		}

		add_action( 'send_headers', array( self::class, 'send_front_headers' ) );
		add_action( 'template_redirect', array( self::class, 'send_embed_headers' ) );
	}

	/**
	 * The `Content-Security-Policy` value of a front-end response (`$embed` for an
	 * oEmbed `/embed/` page): the policy's directives, or only
	 * {@see self::ENFORCED_WHILE_LEARNING} while learning mode runs. Empty while the
	 * policy is off or produces none. Built once per request and page kind.
	 */
	public static function front_value( bool $embed ): string {
		return self::memoized( $embed ? 'embed' : 'page' );
	}

	/**
	 * The `Content-Security-Policy-Report-Only` value while learning mode runs: the
	 * ticked, valid source rows, whether the card is on or off. Empty outside a running
	 * session or when no source row is ticked and valid.
	 */
	public static function report_only_value(): string {
		return self::memoized( 'report_only' );
	}

	/**
	 * One of the three values, built once per set of inputs. The policy is normalised
	 * only when the card is on or learning mode runs.
	 */
	private static function memoized( string $kind ): string {
		$learning = CspLearning::STATE_RUNNING === CspLearning::state( SecurityHeaderSettings::learning(), time() );
		$enabled  = SecurityHeaderSettings::enabled( SecurityHeaderSettings::POLICY_CSP );
		$inputs   = array(
			'policy'   => $enabled || $learning ? SecurityHeaderSettings::csp() : null,
			'enabled'  => $enabled,
			'learning' => $learning,
		);

		if ( null === self::$memo || self::$memo['inputs'] !== $inputs ) {
			self::$memo = array(
				'inputs' => $inputs,
				'values' => array(),
			);
		}

		if ( ! isset( self::$memo['values'][ $kind ] ) ) {
			self::$memo['values'][ $kind ] = self::build( $kind, $inputs );
		}

		return self::$memo['values'][ $kind ];
	}

	/**
	 * The value of one kind — `page`, `embed` or `report_only` — for these inputs.
	 *
	 * @param array{policy: array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}|null, enabled: bool, learning: bool} $inputs
	 */
	private static function build( string $kind, array $inputs ): string {
		$policy = $inputs['policy'];
		if ( null === $policy ) {
			return '';
		}

		if ( 'report_only' === $kind ) {
			return $inputs['learning'] ? self::directives( $policy, false, ContentSecurityPolicy::SOURCE_DIRECTIVES ) : '';
		}

		if ( ! $inputs['enabled'] ) {
			return '';
		}

		return $inputs['learning']
			? self::directives( $policy, 'embed' === $kind, self::ENFORCED_WHILE_LEARNING )
			: self::value( $policy, 'embed' === $kind );
	}

	/**
	 * `send_headers`: the value for an ordinary page — the stricter one, since an embed
	 * only drops `frame-ancestors` — and, while learning mode runs, the report-only value,
	 * the same on every page kind.
	 */
	public static function send_front_headers(): void {
		if ( ResponseHeaders::sent() ) {
			return;
		}

		$present = ResponseHeaders::present();

		$value = self::plan( self::front_value( false ), $present[ strtolower( self::HEADER ) ] ?? array() );
		if ( null !== $value ) {
			ResponseHeaders::send( self::HEADER, $value, false );
			self::$sent = $value;
		}

		$report_only = self::plan( self::report_only_value(), $present[ strtolower( self::HEADER_REPORT_ONLY ) ] ?? array() );
		if ( null !== $report_only ) {
			ResponseHeaders::send( self::HEADER_REPORT_ONLY, $report_only, false );
		}
	}

	/**
	 * `template_redirect`, once the main query decided the page: an embed gets its own
	 * value in place of the one sent for an ordinary page.
	 */
	public static function send_embed_headers(): void {
		if ( null === self::$sent || ResponseHeaders::sent() || ! is_embed() ) {
			return;
		}

		$embed = self::front_value( true );
		if ( ResponseHeaders::swap( self::HEADER, self::$sent, $embed ) ) {
			self::$sent = '' === $embed ? null : $embed;
		}
	}

	/**
	 * The header value to send, or null when there is nothing to send or the response
	 * already carries this very value. Another policy already set does not stop it.
	 *
	 * @param string   $value   What {@see self::front_value()} built.
	 * @param string[] $present The `Content-Security-Policy` values already set.
	 */
	public static function plan( string $value, array $present ): ?string {
		if ( '' === $value || in_array( $value, $present, true ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * The header value a policy produces: each ticked, valid row as a directive, in the
	 * card's order, joined by `; `. `frame-ancestors` is built from its choice and the
	 * embedding domains ({@see self::frame_ancestors()}) and left out of an embed page;
	 * `embedding_domains` is never a directive of its own. Empty while the policy is
	 * off or when no row results in a directive.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 */
	public static function value( array $policy, bool $embed ): string {
		if ( ! $policy['enabled'] ) {
			return '';
		}

		return self::directives( $policy, $embed, null );
	}

	/**
	 * The directives of the ticked, valid rows among `$rows` (every row for null), in the
	 * card's order, whether the policy is on or off.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @param string[]|null                                                               $rows
	 */
	private static function directives( array $policy, bool $embed, ?array $rows ): string {
		$errors = ContentSecurityPolicy::errors( $policy );
		$sent   = array();
		foreach ( $policy['fields'] as $key => $entry ) {
			if ( $entry['send'] && ! isset( $errors[ $key ] ) ) {
				$sent[ $key ] = $entry['value'];
			}
		}

		$directives = array();
		foreach ( array_keys( $policy['fields'] ) as $key ) {
			if ( ContentSecurityPolicy::EMBEDDING_DOMAINS === $key || ( null !== $rows && ! in_array( $key, $rows, true ) ) ) {
				continue;
			}

			if ( ContentSecurityPolicy::FRAME_ANCESTORS === $key ) {
				$sources = self::frame_ancestors(
					$sent[ $key ] ?? null,
					(array) ( $sent[ ContentSecurityPolicy::EMBEDDING_DOMAINS ] ?? array() )
				);
				if ( ! $embed && array() !== $sources ) {
					$directives[] = $key . ' ' . implode( ' ', $sources );
				}
				continue;
			}

			if ( ! array_key_exists( $key, $sent ) ) {
				continue;
			}

			if ( ContentSecurityPolicy::UPGRADE_INSECURE_REQUESTS === $key ) {
				if ( true === $sent[ $key ] ) {
					$directives[] = $key;
				}
				continue;
			}

			$directives[] = trim( $key . ' ' . implode( ' ', (array) $sent[ $key ] ) );
		}

		return implode( '; ', $directives );
	}

	/**
	 * The sources of `frame-ancestors`: `self` adds `'self'` before the embedding
	 * domains; `none` sends `'none'` only without them, since browsers ignore it beside
	 * another source; with the row unticked the domains alone. Nothing when no source
	 * results.
	 *
	 * @param mixed    $choice  The ticked, valid `frame-ancestors` value, or null.
	 * @param string[] $domains The ticked, valid embedding domains.
	 * @return string[]
	 */
	private static function frame_ancestors( $choice, array $domains ): array {
		if ( 'self' === $choice ) {
			return array_merge( array( "'self'" ), $domains );
		}

		if ( 'none' === $choice && array() === $domains ) {
			return array( "'none'" );
		}

		return $domains;
	}
}
