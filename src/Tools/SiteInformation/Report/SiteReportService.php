<?php

namespace Durabl\Plugin\Tools\SiteInformation\Report;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\SupportConnection;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\QuickActions\ActionJournal;
use Durabl\Plugin\Service\ActionLogParams;
use Durabl\Plugin\Service\InstallationMetadataService;

defined( 'ABSPATH' ) || exit;

/**
 * The site information PDF report and what can be done with it: download it, email it to
 * the current user, send it to Durabl support.
 *
 * The PDF is built for the request that asks for it and lives in memory only: it is never
 * written to a file, an option, a transient or a table, and no link to it exists. Each
 * action is recorded once in the audit log ({@see ActionJournal}) with how it ended and a
 * fixed reason, never with the PDF, a description or an address.
 */
class SiteReportService {

	/** Audit log keys, one per action. */
	public const ACTION_DOWNLOAD = 'site_report_download';
	public const ACTION_EMAIL    = 'site_report_email';
	public const ACTION_SUPPORT  = 'site_report_support';

	/**
	 * Where to write when a support request cannot be sent. Every support failure carries
	 * it (`data.fallback.email`), so the screen names it from one place.
	 */
	public const SUPPORT_EMAIL = 'helpdesk@durabl.net';

	/** The panel's limits on a support request (`contract/plugin-support-request/`). */
	public const MAX_MESSAGE_CHARS  = 10000;
	public const MAX_REPLY_TO_CHARS = 254;
	public const MAX_REPORT_BYTES   = 10485760;

	/** @var SiteReport */
	private $report;

	/** @var ActionJournal */
	private $journal;

	/** @var AccountMail */
	private $mail;

	/** @var SupportConnection */
	private $support;

	public function __construct( SiteReport $report, ActionJournal $journal, AccountMail $mail, SupportConnection $support ) {
		$this->report  = $report;
		$this->journal = $journal;
		$this->mail    = $mail;
		$this->support = $support;
	}

	/**
	 * The PDF, built now. Logs a fixed line and rethrows on failure: the cause can carry a
	 * server path, so it is never logged or shown.
	 *
	 * @throws \Throwable When the report cannot be collected or rendered.
	 */
	public function pdf(): string {
		self::raise_limits();
		try {
			return ReportPdf::render( $this->report->document() );
		} catch ( \Throwable $throwable ) {
			Logger::log_error( 'The site information report could not be generated.' );
			throw $throwable;
		}
	}

	/**
	 * Email the PDF to the current user, at their account's own address and nowhere else:
	 * the request names no recipient. Sent through WordPress (`wp_mail()`), with the PDF
	 * attached in memory.
	 *
	 * @return array{sent: bool, attachment: bool, recipient: string}|\WP_Error `attachment` is
	 *         false when a mail plugin that replaces `wp_mail()` sent the email without it;
	 *         `recipient` is the address, masked.
	 */
	public function email_to_current_user() {
		$user    = wp_get_current_user();
		$address = (string) $user->user_email;
		if ( 0 === (int) $user->ID || false === is_email( $address ) ) {
			$this->record( self::ACTION_EMAIL, false, 'no_email' );

			return ApiError::validation( 'site_report_no_email', __( 'Your account has no valid email address.', 'durabl' ) );
		}

		try {
			$pdf = $this->pdf();
		} catch ( \Throwable $throwable ) {
			$this->record( self::ACTION_EMAIL, false, 'unavailable' );

			return ApiError::internal( 'site_report_unavailable', __( 'The site information report could not be generated. Try again later.', 'durabl' ) );
		}

		$host    = (string) wp_parse_url( InstallationMetadataService::installation_site_url(), PHP_URL_HOST );
		$name    = $this->file_name();
		$size    = (string) size_format( strlen( $pdf ), 1 );
		$outcome = $this->mail->send_template_with_attachments(
			$user,
			$address,
			'site-information-ready',
			array(
				'site_host' => $host,
				'file_name' => $name,
				'file_size' => $size,
			),
			'site_report',
			array(
				array(
					'content'  => $pdf,
					'filename' => $name,
					'type'     => 'application/pdf',
				),
			)
		);

		if ( AccountMail::FAILED === $outcome ) {
			$this->record( self::ACTION_EMAIL, false, 'mail_failed' );

			return ApiError::internal( 'site_report_email_failed', __( 'The email could not be sent. Check the site’s email settings, or download the report instead.', 'durabl' ) );
		}

		$attached = AccountMail::SENT === $outcome;
		$this->record( self::ACTION_EMAIL, true, $attached ? '' : 'attachment_dropped' );

		return array(
			'sent'       => true,
			'attachment' => $attached,
			'recipient'  => ActionLogParams::mask( $address ),
		);
	}

	/**
	 * Send a support request: the description, the reply address, the site address and the
	 * PDF, through the panel, which emails Durabl support. Always through the panel,
	 * connected or not, never through `wp_mail()`: a site that needs support often has no
	 * working mail. The input is checked here first, so a request the panel would refuse
	 * never spends its budget.
	 *
	 * Every failure carries `data.fallback.email` ({@see self::SUPPORT_EMAIL}). Nothing the
	 * administrator typed and nothing the panel answered is logged or recorded.
	 *
	 * @return array{status: string}|\WP_Error
	 */
	public function send_to_support( string $message, string $reply_to ) {
		$fallback = array( 'fallback' => array( 'email' => self::SUPPORT_EMAIL ) );
		$message  = self::clean_message( $message );
		if ( '' === $message || mb_strlen( $message, 'UTF-8' ) > self::MAX_MESSAGE_CHARS ) {
			return ApiError::validation( 'support_request_invalid_message', __( 'Describe the problem in at most 10,000 characters.', 'durabl' ), $fallback );
		}
		$reply_to = trim( $reply_to );
		if ( ! self::valid_reply_to( $reply_to ) ) {
			return ApiError::validation( 'support_request_invalid_reply_to', __( 'Enter one email address, in ASCII characters only.', 'durabl' ), $fallback );
		}

		try {
			$pdf = $this->pdf();
		} catch ( \Throwable $throwable ) {
			$this->record( self::ACTION_SUPPORT, false, 'unavailable' );

			return ApiError::internal( 'site_report_unavailable', __( 'The site information report could not be generated. Try again later.', 'durabl' ), $fallback );
		}
		if ( strlen( $pdf ) > self::MAX_REPORT_BYTES ) {
			$this->record( self::ACTION_SUPPORT, false, 'too_large' );

			return ApiError::too_large( 'site_report_too_large', __( 'The report is larger than Durabl support accepts (10 MB). Download it and email it to support instead.', 'durabl' ), $fallback );
		}

		try {
			$this->support->submit( $message, $reply_to, InstallationMetadataService::installation_site_url(), $pdf );
		} catch ( ApiException $e ) {
			return $this->support_refused( $e, $fallback );
		}

		$this->record( self::ACTION_SUPPORT, true );

		return array( 'status' => 'sent' );
	}

	/**
	 * The answer to a support request the panel did not queue. The panel's own sentence is
	 * never shown: the input was checked here, so its refusal is not the administrator's to fix.
	 *
	 * @param array<string, mixed> $fallback
	 */
	private function support_refused( ApiException $e, array $fallback ): \WP_Error {
		Logger::log_warning( 'A support request was not accepted.', array( 'status' => $e->status ) );

		if ( 429 === $e->status ) {
			$this->record( self::ACTION_SUPPORT, false, 'rate_limited' );

			return ApiError::rate_limited(
				'support_request_rate_limited',
				__( 'Too many support requests were sent from this site. Try again later.', 'durabl' ),
				$fallback + array( 'retry_after' => $e->retry_after )
			);
		}
		if ( ! $e->is_upstream_unavailable() ) {
			$this->record( self::ACTION_SUPPORT, false, 'rejected' );

			return ApiError::unprocessable( 'support_request_rejected', __( 'Durabl support could not accept this request.', 'durabl' ), $fallback );
		}

		$this->record( self::ACTION_SUPPORT, false, 'unavailable' );

		return ApiError::upstream( 'support_request_unavailable', null, 502, $fallback );
	}

	/**
	 * The description as plain text: valid UTF-8, line breaks normalised, no control
	 * characters but line breaks and tabs, trimmed of ASCII and Unicode whitespace.
	 */
	private static function clean_message( string $message ): string {
		$message = wp_check_invalid_utf8( $message, true );
		$message = str_replace( array( "\r\n", "\r" ), "\n", $message );

		$message = (string) preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]/u', '', $message );

		// Unicode spaces (no-break space, ideographic space) count as blank, as the panel counts them.
		return (string) preg_replace( '/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $message );
	}

	/**
	 * One bare email address the panel accepts: printable ASCII, no display name, no list,
	 * at most 254 characters.
	 */
	private static function valid_reply_to( string $address ): bool {
		return '' !== $address
			&& strlen( $address ) <= self::MAX_REPLY_TO_CHARS
			&& 1 === preg_match( '/^[\x21-\x7E]+$/', $address )
			&& 1 === substr_count( $address, '@' )
			&& 0 === preg_match( '/[,;<>"()\[\]\\\\]/', $address )
			&& false === strpos( $address, '=?' )
			&& self::valid_local_part( $address )
			&& false !== is_email( $address );
	}

	/** Whether the part before the `@` has no leading dot, trailing dot or `..`, which the panel's parser refuses. */
	private static function valid_local_part( string $address ): bool {
		$local = (string) strstr( $address, '@', true );

		return '.' !== substr( $local, 0, 1 ) && '.' !== substr( $local, -1 ) && false === strpos( $local, '..' );
	}

	/** The file name the PDF is saved or attached under. */
	public function file_name(): string {
		return SiteReport::file_name( InstallationMetadataService::installation_site_url(), time() );
	}

	/**
	 * Record one action in the audit log.
	 *
	 * @param string $reason A fixed reason code, '' for none.
	 */
	public function record( string $action, bool $success, string $reason = '' ): void {
		$this->journal->record(
			$action,
			$success ? ActionJournal::STATUS_SUCCESS : ActionJournal::STATUS_FAILED,
			'' === $reason ? array() : array( 'reason' => $reason )
		);
	}

	/**
	 * More memory and time for this request: a large site's table list and phpinfo() make a
	 * long document.
	 */
	private static function raise_limits(): void {
		wp_raise_memory_limit( 'admin' );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- may be disabled on the host; the default limit then applies.
		}
	}
}
