<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * PHP's response header functions behind one object, so a test can replace them
 * ({@see ResponseHeaders::override_output_for_testing()}): under the CLI they keep no
 * header list and report the headers as already sent.
 */
class HeaderOutput {

	public function sent(): bool {
		return headers_sent();
	}

	/**
	 * The header lines set on this response.
	 *
	 * @return string[]
	 */
	public function lines(): array {
		return headers_list();
	}

	public function add( string $line, bool $replace ): void {
		header( $line, $replace );
	}

	public function remove( string $name ): void {
		header_remove( $name );
	}
}
