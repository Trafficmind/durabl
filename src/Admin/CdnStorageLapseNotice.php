<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\CdnStorageLapseState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Compat\Time;

defined( 'ABSPATH' ) || exit;

/**
 * The wp-admin notice for a CDN storage the panel reports `grace` (deletion date known) or
 * `deleted`. Self-clearing: every render reads {@see CdnStorageLapseState}, so `active` or a
 * heartbeat without the field removes it with nothing to invalidate.
 *
 * Dismissal is per administrator and per occasion: the user meta holds `<state>|<delete_at>`,
 * so a new date or the move to `deleted` shows the notice again. Rendered where the CDN
 * lives, as {@see CriticalFindingsNotice} is: the main admin or the Network Admin.
 */
class CdnStorageLapseNotice {

	/** User-meta key: the `<state>|<delete_at>` this administrator dismissed. */
	public const META_DISMISSED = DURABL_PREFIX . 'cdn_lapse_notice_dismissed';

	/** Query arg that carries a dismissal, nonce-protected. */
	public const DISMISS_ARG = DURABL_PREFIX . 'dismiss_cdn_lapse_notice';

	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_dismiss' ) );
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'network_admin_notices', array( $this, 'render' ) );
	}

	public function maybe_dismiss(): void {
		if ( ! isset( $_GET[ self::DISMISS_ARG ] ) || ! Scope::permitted( Scope::NETWORK ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified immediately below.
			return;
		}

		ActionLinkNonce::verify( self::DISMISS_ARG );

		update_user_meta( get_current_user_id(), self::META_DISMISSED, self::key() );

		wp_safe_redirect( remove_query_arg( array( self::DISMISS_ARG, '_wpnonce' ) ) );
		exit;
	}

	public function render(): void {
		if ( ! Scope::served_here( Scope::NETWORK ) || ! Scope::permitted( Scope::NETWORK ) ) {
			return;
		}

		$state = CdnStorageLapseState::state();
		if ( CdnStorageLapseState::GRACE !== $state && CdnStorageLapseState::DELETED !== $state ) {
			return;
		}

		if ( get_user_meta( get_current_user_id(), self::META_DISMISSED, true ) === self::key() ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%1$s</p><p><a href="%2$s">%3$s</a></p></div>',
			esc_html( self::message( $state ) ),
			esc_url( wp_nonce_url( add_query_arg( self::DISMISS_ARG, '1' ), self::DISMISS_ARG ) ),
			esc_html__( 'Dismiss', 'durabl' )
		);
	}

	private static function message( string $state ): string {
		if ( CdnStorageLapseState::DELETED === $state ) {
			return __( 'Your CDN storage was deleted. Enable the CDN again after renewing your subscription to upload your files.', 'durabl' );
		}

		$delete_at = CdnStorageLapseState::delete_at();
		if ( null === $delete_at ) {
			return __( 'Your Trafficmind CDN subscription has ended. Your site now loads files from its own server. The CDN storage and its files will be deleted soon. Renew your subscription to keep them.', 'durabl' );
		}

		return sprintf(
			/* translators: %s: the date the CDN storage will be deleted on or after */
			__( 'Your Trafficmind CDN subscription has ended. Your site now loads files from its own server. The CDN storage and its files will be deleted on or after %s. Renew your subscription to keep them.', 'durabl' ),
			Time::date( get_option( 'date_format' ), $delete_at )
		);
	}

	private static function key(): string {
		return CdnStorageLapseState::state() . '|' . (string) CdnStorageLapseState::delete_at_iso();
	}
}
