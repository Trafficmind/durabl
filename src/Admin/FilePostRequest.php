<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Ajax\AjaxDispatcher;

defined( 'ABSPATH' ) || exit;

/** Authenticates native file POSTs without exposing the shared nonce in a URL. */
final class FilePostRequest {

	/** Require the current session, network reach and a body-carried request nonce. */
	public static function require_network(): void {
		nocache_headers();
		if ( ! is_user_logged_in() ) {
			self::refuse( 401, __( 'Your session has expired. Please sign in again.', 'durabl' ) );
		}
		if ( ! Scope::permitted( Scope::NETWORK ) ) {
			self::refuse( 403, __( 'You are not allowed to access this file', 'durabl' ) );
		}
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only the exact method is accepted.
			header( 'Allow: POST' );
			self::refuse( 405, __( 'This file requires a POST request', 'durabl' ) );
		}

		$nonce = self::text( '_wpnonce' );
		if ( '' === $nonce || ! (bool) wp_verify_nonce( $nonce, AjaxDispatcher::NONCE ) ) {
			self::refuse( 403, __( 'Your security token is invalid or expired. Reload the page and try again.', 'durabl' ) );
		}
	}

	/**
	 * End the request with an escaped message and its status. The status is sent
	 * here as well: inside admin-ajax, WordPress before 5.1 dies with the message
	 * and ignores the `response` argument.
	 *
	 * @return never
	 */
	private static function refuse( int $status, string $message ): void {
		status_header( $status );
		wp_die( esc_html( $message ), '', array( 'response' => $status ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- An int status code, never printed.
	}

	/** Read a scalar text field from the body only, never from query parameters. */
	public static function text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- The caller verifies the nonce; type is checked before sanitization.
		$value = $_POST[ $key ] ?? null;
		return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	}
}
