<?php

namespace Durabl\Plugin\Hardening;

use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * CSP (Content Security Policy) learning mode's collector, `assets/js/csp-learning.js`:
 * it reads the violations `Content-Security-Policy-Report-Only` raises in the page and
 * posts them to the report route ({@see CspLearning::REPORT_PATH}).
 *
 * Printed only on the pages that get the report-only header — front-end pages, while a
 * session runs with a non-empty report-only value ({@see CspHeaders::report_only_value()}).
 * It is the first thing `wp_head` prints (priority 0), without `async` or `defer`, so it
 * listens before the page's own resources load. The report address goes in the tag's
 * `data-endpoint` attribute, never in an inline script, which the policy would report
 * itself.
 */
final class CspLearningScript {

	public const HANDLE = 'durabl-csp-learning';

	public const PATH = 'assets/js/csp-learning.min.js';

	/** The attribute that carries the report address. */
	public const ENDPOINT_ATTRIBUTE = 'data-endpoint';

	public static function register_hooks(): void {
		if ( '' === CspHeaders::report_only_value() ) {
			return;
		}

		add_action( 'wp_head', array( self::class, 'print_script' ), 0 );
	}

	/**
	 * `wp_head` at priority 0: the collector's tag, printed by WordPress's script
	 * registry with the report address added.
	 */
	public static function print_script(): void {
		wp_register_script( self::HANDLE, DURABL_PLUGIN_URL . self::PATH, array(), DURABL_PLUGIN_VERSION, false );

		add_filter( 'script_loader_tag', array( self::class, 'tag' ), 10, 2 );
		try {
			wp_scripts()->do_items( array( self::HANDLE ) );
		} finally {
			remove_filter( 'script_loader_tag', array( self::class, 'tag' ), 10 );
		}
	}

	/**
	 * `script_loader_tag` callback: the report address on the collector's tag only.
	 *
	 * @param string $tag    The script tag.
	 * @param string $handle The script handle.
	 */
	public static function tag( $tag, $handle = '' ): string {
		$tag = (string) $tag;
		if ( self::HANDLE !== $handle ) {
			return $tag;
		}

		return (string) preg_replace(
			'/<script(?=[\s>])/i',
			'<script ' . self::ENDPOINT_ATTRIBUTE . '="' . esc_url( self::report_url() ) . '"',
			$tag,
			1
		);
	}

	/**
	 * The report route's address, which the collector and the start's self-check both post
	 * to: the path form (`/wp-json/…`) under pretty or index permalinks, the `?rest_route=`
	 * form only under plain permalinks ({@see WafExemptions::rest_url()}). The edge applies
	 * the CRS (Core Rule Set) without this plugin's exclusion, and at paranoia level 4 it
	 * scores the slashes of `rest_route` (920273); the path form carries no query argument.
	 */
	public static function report_url(): string {
		return WafExemptions::rest_url( CspLearning::REPORT_PATH );
	}
}
