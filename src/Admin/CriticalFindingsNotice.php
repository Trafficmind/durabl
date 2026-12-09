<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Scanner\Notifications\ScanReportLink;
use Durabl\Plugin\Service\IncrementalFindingsService;
use Durabl\Plugin\Service\ScanResultsService;

defined( 'ABSPATH' ) || exit;

/**
 * The wp-admin notice for outstanding **critical** scan findings.
 *
 * Deliberately severity-limited: only `critical` reaches this surface. A notice
 * on every admin page is the most intrusive channel the plugin has, so it is
 * reserved for findings that warrant interrupting whatever the admin came to do;
 * everything else stays on the scan page and in the report email. Do not widen
 * it to other severities without a product decision.
 *
 * **Self-clearing, by construction.** The notice stores nothing about which
 * findings exist. Every render re-reads
 * {@see ScanResultsService::outstanding_critical_summary()}, scoped to the newest
 * closed run and status `new` — so a finding the next scan stops reproducing,
 * or one that gets ignored or fixed, silences the notice with nothing to
 * invalidate anywhere.
 *
 * **Dismissal lasts until the next scan, and no longer.** WordPress's
 * `is-dismissible` only hides the box client-side for one page view, so
 * persistence is ours; {@see self::META_DISMISSED_RUN} holds the id of the run
 * whose criticals were acknowledged. A later scan is a new run id, so anything
 * still critical after it is shown again — **even if it is the same finding the
 * admin already dismissed**. That is the intent: a critical issue that survives
 * a rescan has been re-confirmed and must not stay hidden. The trade-off is that
 * dismissing does not permanently silence an unfixed finding; use Ignore on the
 * scan page for that (it moves the finding off `new`, which drops it here too).
 *
 * **Per administrator, not per site.** The acknowledgement lives in user meta, so
 * one admin dismissing the box does not hide a critical finding from the others —
 * every administrator has to see it (and dismiss it) themselves.
 *
 * Keying on the run id rather than on finding identities is also why nothing
 * needs pruning: one integer per admin, replaced on each dismissal and deleted on
 * the first render that finds nothing outstanding.
 *
 * **Never on the plugin's own pages** ({@see Admin::is_plugin_screen()}): both notices
 * link to the Vulnerability Scanner page and would only repeat what any Durabl page shows.
 *
 * **It lives wherever the scanner lives.** Registered on both notice hooks, with
 * {@see Scope::served_here()} deciding which admin renders it — exactly as menu
 * registration does. On a subsite it would announce a finding to an administrator who
 * cannot open the report and usually does not own the file it names.
 *
 * **A second notice, for background monitoring (TM-2899).** Findings the incremental
 * pipeline records between scans live outside `scan_runs`, so the first notice never sees
 * them. The second one states how many files the Scan page's "Detected since last scan"
 * panel lists ({@see IncrementalFindingsService::notice_summary()}), every severity, under
 * the same gate. Its dismissal is keyed by the newest of those findings (`detected_at|id`,
 * carried in the dismiss link so the admin acknowledges what was on screen): a new or
 * reactivated finding raises the watermark and shows the notice again.
 */
class CriticalFindingsNotice {

	/**
	 * User-meta key: id of the scan run whose critical findings *this* admin has
	 * acknowledged. Prefixed, so the uninstaller's `durabl_%` user-meta sweep
	 * ({@see \Durabl\Plugin\Lifecycle\Uninstaller::purge_user_meta()}) removes it.
	 */
	public const META_DISMISSED_RUN = DURABL_PREFIX . 'critical_notice_dismissed_run';

	/** Query arg that carries a dismissal, nonce-protected. */
	public const DISMISS_ARG = DURABL_PREFIX . 'dismiss_critical_notice';

	/** User-meta key: the background-findings watermark *this* admin acknowledged. */
	public const META_DISMISSED_INCREMENTAL = DURABL_PREFIX . 'incremental_notice_dismissed';

	/** Query arg carrying a background-notice dismissal (the watermark), nonce-protected. */
	public const DISMISS_INCREMENTAL_ARG = DURABL_PREFIX . 'dismiss_incremental_notice';

	/** @var ScanResultsService */
	private $results;
	/** @var IncrementalFindingsService */
	private $incremental;

	public function __construct(
		ScanResultsService $results,
		IncrementalFindingsService $incremental
	) {
		$this->results     = $results;
		$this->incremental = $incremental;
	}

	public function register(): void {
		// admin_init, not admin_notices: the dismissal has to be persisted and
		// redirected away before any output starts, so a refresh cannot re-apply it.
		add_action( 'admin_init', array( $this, 'maybe_dismiss' ) );

		// Exactly one of these fires per request — core gates `admin_notices` on
		// `! is_network_admin()` — so the admin context picks the surface and
		// render() only has to agree with it.
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'network_admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Persists a dismissal for the run currently being reported, then redirects
	 * to the same screen without the query arg so the URL stays clean and a
	 * refresh is a no-op.
	 */
	public function maybe_dismiss(): void {
		if ( isset( $_GET[ self::DISMISS_INCREMENTAL_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified in the handler.
			$this->maybe_dismiss_incremental();
			return;
		}

		if ( ! isset( $_GET[ self::DISMISS_ARG ] ) || ! Scope::permitted( Scope::NETWORK ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified immediately below.
			return;
		}

		ActionLinkNonce::verify( self::DISMISS_ARG );

		$summary = $this->results->outstanding_critical_summary();
		if ( null !== $summary ) {
			update_user_meta( get_current_user_id(), self::META_DISMISSED_RUN, (int) $summary['run_id'] );
		}

		wp_safe_redirect( remove_query_arg( array( self::DISMISS_ARG, '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Stores the background-findings watermark the dismiss link carries, then redirects
	 * like the critical dismissal. A value that is not a watermark stores nothing.
	 */
	private function maybe_dismiss_incremental(): void {
		if ( ! Scope::permitted( Scope::NETWORK ) ) {
			return;
		}

		ActionLinkNonce::verify( self::DISMISS_INCREMENTAL_ARG );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified by ActionLinkNonce::verify() above.
		$watermark = isset( $_GET[ self::DISMISS_INCREMENTAL_ARG ] ) && is_string( $_GET[ self::DISMISS_INCREMENTAL_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::DISMISS_INCREMENTAL_ARG ] ) ) : '';
		if ( 1 === preg_match( IncrementalFindingsService::WATERMARK_PATTERN, $watermark ) ) {
			update_user_meta( get_current_user_id(), self::META_DISMISSED_INCREMENTAL, $watermark );
		}

		wp_safe_redirect( remove_query_arg( array( self::DISMISS_INCREMENTAL_ARG, '_wpnonce' ) ) );
		exit;
	}

	public function render(): void {
		// Both notices send the administrator to the Vulnerability Scanner page; on a
		// page of the plugin itself they would only repeat what the page shows.
		if ( Admin::is_plugin_screen() ) {
			return;
		}

		if ( ! Scope::served_here( Scope::NETWORK ) || ! Scope::permitted( Scope::NETWORK ) ) {
			return;
		}

		$this->render_critical();
		$this->render_incremental();
	}

	private function render_critical(): void {
		$summary = $this->results->outstanding_critical_summary();
		if ( null === $summary ) {
			// Nothing outstanding — drop this admin's acknowledgement so it can never
			// apply to a future run that happens to reuse the stored id.
			$this->forget_dismissal();
			return;
		}

		if ( (int) $summary['run_id'] === $this->dismissed_run() ) {
			return;
		}

		$this->output( (int) $summary['count'] );
	}

	private function render_incremental(): void {
		$summary   = $this->incremental->notice_summary();
		$dismissed = (string) get_user_meta( get_current_user_id(), self::META_DISMISSED_INCREMENTAL, true );

		if ( $summary['count'] < 1 ) {
			if ( '' !== $dismissed ) {
				delete_user_meta( get_current_user_id(), self::META_DISMISSED_INCREMENTAL );
			}
			return;
		}

		// Fixed-width watermarks: string order is time-then-id order (see WATERMARK_PATTERN).
		if ( strcmp( $summary['watermark'], $dismissed ) <= 0 ) {
			return;
		}

		$message = sprintf(
			/* translators: %d: number of suspicious files background monitoring found */
			_n(
				'Background monitoring found %d suspicious file.',
				'Background monitoring found %d suspicious files.',
				$summary['count'],
				'durabl'
			),
			$summary['count']
		);

		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p><p><a href="%4$s">%5$s</a></p></div>',
			esc_html( $message ),
			esc_url( ScanReportLink::url() ),
			esc_html__( 'Open the Vulnerability Scanner page', 'durabl' ),
			esc_url( wp_nonce_url( add_query_arg( self::DISMISS_INCREMENTAL_ARG, rawurlencode( $summary['watermark'] ) ), self::DISMISS_INCREMENTAL_ARG ) ),
			esc_html__( 'Dismiss', 'durabl' )
		);
	}

	private function output( int $count ): void {
		// Installation-neutral wording: the scan covers the whole WordPress
		// install, which on a network is every site on it.
		$message = sprintf(
			/* translators: %d: number of critical findings the scan reported */
			_n(
				'Durabl found %d critical security issue in this WordPress installation.',
				'Durabl found %d critical security issues in this WordPress installation.',
				$count,
				'durabl'
			),
			$count
		);

		printf(
			'<div class="notice notice-error"><p>%1$s <a href="%2$s">%3$s</a></p><p><a href="%4$s">%5$s</a></p></div>',
			esc_html( $message ),
			esc_url( ScanReportLink::url() ),
			esc_html__( 'Review the scan results', 'durabl' ),
			esc_url( wp_nonce_url( add_query_arg( self::DISMISS_ARG, '1' ), self::DISMISS_ARG ) ),
			esc_html__( 'Dismiss', 'durabl' )
		);
	}

	private function dismissed_run(): int {
		return (int) get_user_meta( get_current_user_id(), self::META_DISMISSED_RUN, true );
	}

	private function forget_dismissal(): void {
		if ( 0 !== $this->dismissed_run() ) {
			delete_user_meta( get_current_user_id(), self::META_DISMISSED_RUN );
		}
	}
}
