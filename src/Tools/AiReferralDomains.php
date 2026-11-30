<?php

namespace Durabl\Plugin\Tools;

defined( 'ABSPATH' ) || exit;

/** Exact, bounded referral-host vocabulary; URLs never become stored labels. */
final class AiReferralDomains {

	/** One primary vendor code, independent of the visiting browser's identity. */
	private const HOST_CODES = array(
		'chatgpt.com'             => 'gptbot',
		'chat.openai.com'         => 'gptbot',
		'claude.ai'               => 'claudebot',
		'perplexity.ai'           => 'perplexitybot',
		'www.perplexity.ai'       => 'perplexitybot',
		'gemini.google.com'       => 'googlebot',
		'copilot.microsoft.com'   => 'bingbot',
		'copilot.com'             => 'bingbot',
		'www.copilot.com'         => 'bingbot',
		'copilot.cloud.microsoft' => 'bingbot',
	);

	public static function code( string $host ): string {
		return self::HOST_CODES[ $host ] ?? '';
	}

	/**
	 * SQL CASE over the already validated, bounded stored hostname.
	 *
	 * @phpstan-return literal-string
	 */
	public static function code_sql(): string {
		$cases = array();
		foreach ( self::HOST_CODES as $host => $code ) {
			$cases[] = "WHEN '{$host}' THEN '{$code}'";
		}
		return 'CASE `referer_host` ' . implode( ' ', $cases ) . " ELSE '' END";
	}

	public static function host( string $referer ): string {
		if ( strlen( $referer ) > 4096 ) {
			return '';
		}
		$parts = wp_parse_url( $referer );
		if ( ! is_array( $parts ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) ) {
			return '';
		}
		$host = strtolower( rtrim( $parts['host'] ?? '', '.' ) );
		return isset( self::HOST_CODES[ $host ] ) ? $host : '';
	}
}
