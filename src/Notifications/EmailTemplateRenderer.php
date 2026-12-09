<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Graphics\EmailGraphics;
use Durabl\Plugin\Notifications\Report\AttackRateReport;
use Durabl\Plugin\Notifications\Report\CoreFilesChangedReport;
use Durabl\Plugin\Notifications\Report\DatabaseBackupFailedReport;
use Durabl\Plugin\Notifications\Report\DigestReport;
use Durabl\Plugin\Notifications\Report\FirewallActivityReport;
use Durabl\Plugin\Notifications\Report\FirewallTurnedOffReport;
use Durabl\Plugin\Notifications\Report\IpAddressBlockedReport;
use Durabl\Plugin\Notifications\Report\IpBlocklistedReport;
use Durabl\Plugin\Notifications\Report\LeakedPasswordSignInReport;
use Durabl\Plugin\Notifications\Report\NewAdministratorReport;
use Durabl\Plugin\Notifications\Report\NewSignInReport;
use Durabl\Plugin\Notifications\Report\PasswordResetReport;
use Durabl\Plugin\Notifications\Report\PluginDeactivatedReport;
use Durabl\Plugin\Notifications\Report\PluginUpdatedReport;
use Durabl\Plugin\Notifications\Report\ReportFormat;
use Durabl\Plugin\Notifications\Report\ReportLinks;
use Durabl\Plugin\Notifications\Report\ScanFailedReport;
use Durabl\Plugin\Notifications\Report\ScanIssuesReport;
use Durabl\Plugin\Notifications\Report\SignInLockoutReport;
use Durabl\Plugin\Notifications\Report\SslExpiringReport;
use Durabl\Plugin\Notifications\Report\TwoFactorFailuresReport;
use Durabl\Plugin\Notifications\Report\WeeklyTrafficReport;
use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the file-based email templates in `resources/email/` into the shared layout.
 *
 * @phpstan-import-type Rendered from Mailer
 * @phpstan-import-type Attachment from Mailer
 * @phpstan-import-type Image from EmailGraphics
 */
class EmailTemplateRenderer {

	private const TEMPLATES = array(
		'verification-code'        => 'account/verification-code/verification-code',
		'password-reset'           => 'account/password-reset/password-reset',
		'two-factor-reset'         => 'account/two-factor-reset/two-factor-reset',
		'passkey-added'            => 'account/passkey-added/passkey-added',
		'passkeys-removed'         => 'account/passkeys-removed/passkeys-removed',
		'password-auth-enabled'    => 'account/password-auth-enabled/password-auth-enabled',
		'sign-in-settings-updated' => 'account/sign-in-settings-updated/sign-in-settings-updated',
		'new-device'               => 'account/new-device/new-device',
		'two-factor-locked'        => 'account/two-factor-locked/two-factor-locked',
		'recaptcha-confirmation'   => 'account/recaptcha-confirmation/recaptcha-confirmation',
		'login-security-reminder'  => 'account/login-security-reminder/login-security-reminder',
		'account-email-changed'    => 'account/account-email-changed/account-email-changed',
		'code-address-old'         => 'account/code-address-old/code-address-old',
		'code-address-new'         => 'account/code-address-new/code-address-new',
		'firewall-summary'         => 'report/firewall-summary/firewall-summary',
		'weekly-report'            => 'report/weekly-report/weekly-report',
		'new-sign-in'              => 'alert/new-sign-in/new-sign-in',
		'attack-rate'              => 'alert/attack-rate/attack-rate',
		'ip-blocked'               => 'alert/ip-blocked/ip-blocked',
		'ip-rule-blocked'          => 'alert/ip-rule-blocked/ip-rule-blocked',
		'breached-password'        => 'alert/breached-password/breached-password',
		'unlock-access'            => 'account/unlock-access/unlock-access',
		'scan-issues'              => 'alert/scan-issues/scan-issues',
		'core-files-changed'       => 'alert/core-files-changed/core-files-changed',
		'scan-failed'              => 'alert/scan-failed/scan-failed',
		'ip-blocklisted'           => 'alert/ip-blocklisted/ip-blocklisted',
		'firewall-off'             => 'alert/firewall-off/firewall-off',
		'admin-created'            => 'alert/admin-created/admin-created',
		'two-factor-failures'      => 'alert/two-factor-failures/two-factor-failures',
		'backup-failed'            => 'alert/backup-failed/backup-failed',
		'site-information-ready'   => 'report/site-information-ready/site-information-ready',
		'site-information-report'  => 'report/site-information-report/site-information-report',
		'plugin-deactivated'       => 'alert/plugin-deactivated/plugin-deactivated',
		'password-reset-requested' => 'alert/password-reset-requested/password-reset-requested',
		'plugin-updated'           => 'alert/plugin-updated/plugin-updated',
		'digest-batched'           => 'alert/digest-batched/digest-batched',
		'test-email'               => 'alert/test-email/test-email',
		'ssl-expiring'             => 'alert/ssl-expiring/ssl-expiring',
	);

	/** Inner width of a data table: the 550px content column less its 1px borders. */
	private const TABLE_WIDTH = 548;

	/** Horizontal padding of a data-table cell, in px (components/table-*.html). */
	private const CELL_PADDING = 16;

	/** KPI cards per row; `components/kpi-row-gap.html` spans their 2N-1 cells. */
	private const KPIS_PER_ROW = 3;

	/**
	 * The five shades of a calendar grid, lightest first: the design's Requests blues, and its
	 * Visitors greys (#242528 at 10, 22, 38, 56 and 76% on white, as solid hex for Outlook).
	 */
	private const CALENDAR_SHADES = array(
		'accent' => array( '#E4ECFF', '#BFD1FF', '#8FAEFF', '#5585FF', '#1B5FFF' ),
		'muted'  => array( '#E9E9EA', '#CFCFD0', '#ACACAD', '#848587', '#59595C' ),
	);

	/** Bar colour per chart series. */
	private const SERIES = array(
		'accent' => '#1B5FFF',
		'muted'  => '#CFCFD0',
	);

	/**
	 * The events rendered from a file-based template of their own: the template key and the class
	 * whose `facts()` reads the event's data and `template()` turns the facts into the template's data.
	 */
	private const EVENT_TEMPLATES = array(
		EventCatalogue::REPORT_TRAFFIC          => array( 'weekly-report', WeeklyTrafficReport::class ),
		EventCatalogue::REPORT_FIREWALL         => array( 'firewall-summary', FirewallActivityReport::class ),
		EventCatalogue::LOGIN_SIGN_IN           => array( 'new-sign-in', NewSignInReport::class ),
		EventCatalogue::LOGIN_TWO_FACTOR        => array( 'two-factor-failures', TwoFactorFailuresReport::class ),
		EventCatalogue::LOGIN_PASSWORD_RESET    => array( 'password-reset-requested', PasswordResetReport::class ),
		EventCatalogue::SCAN_CORE_FILES         => array( 'core-files-changed', CoreFilesChangedReport::class ),
		EventCatalogue::SCAN_FAILED             => array( 'scan-failed', ScanFailedReport::class ),
		EventCatalogue::SCAN_IP_BLOCKLISTED     => array( 'ip-blocklisted', IpBlocklistedReport::class ),
		EventCatalogue::SITE_PLUGIN_DEACTIVATED => array( 'plugin-deactivated', PluginDeactivatedReport::class ),
		EventCatalogue::FIREWALL_DISABLED       => array( 'firewall-off', FirewallTurnedOffReport::class ),
		EventCatalogue::FIREWALL_IP_BLOCKED     => array( 'ip-rule-blocked', IpAddressBlockedReport::class ),
		EventCatalogue::LOGIN_NEW_ADMIN         => array( 'admin-created', NewAdministratorReport::class ),
		EventCatalogue::LOGIN_IP_LOCKED_OUT     => array( 'ip-blocked', SignInLockoutReport::class ),
		EventCatalogue::LOGIN_PASSWORD_BREACH   => array( 'breached-password', LeakedPasswordSignInReport::class ),
		EventCatalogue::FIREWALL_ATTACK_LIMIT   => array( 'attack-rate', AttackRateReport::class ),
		EventCatalogue::SITE_BACKUP_FAILED      => array( 'backup-failed', DatabaseBackupFailedReport::class ),
		EventCatalogue::SCAN_NEW_ISSUES         => array( 'scan-issues', ScanIssuesReport::class ),
		EventCatalogue::SITE_PLUGIN_UPDATED     => array( 'plugin-updated', PluginUpdatedReport::class ),
		EventCatalogue::DIGEST_BATCHED          => array( 'digest-batched', DigestReport::class ),
		EventCatalogue::SITE_SSL_EXPIRING       => array( 'ssl-expiring', SslExpiringReport::class ),
	);

	/**
	 * How a template references an inline image. Escaped data turns `"` into an entity,
	 * so only template markup can contain it; a bare `cid:` in the text (a logged URI,
	 * a user name) is not a reference.
	 */
	private const CID_REFERENCE = 'src="cid:';

	/** The one flag set every entity decoding of the renderer uses: quotes, and HTML5's named entities. */
	private const ENTITY_FLAGS = ENT_QUOTES | ENT_HTML5;

	/** What joins the separate facts of one table cell on its row's line in the text part. */
	private const TEXT_SEPARATOR = ' · ';

	/** Brand link in every footer. */
	private const BRAND_URL = 'https://durabl.net/';

	/** The design's gap above each intro paragraph, in pixels; a definition's `intro_gap` picks one of `INTRO_GAPS`. */
	private const INTRO_GAP = 12;

	/** The intro gaps the designs draw: 12px, and 16px in the account emails whose intro runs to three paragraphs. */
	private const INTRO_GAPS = array( 12, 16 );

	/** Severity → badge and dot colour, and the badge's text colour. */
	private const SEVERITIES = array(
		'critical' => array(
			'background' => '#EE0A47',
			'color'      => '#FFFFFF',
		),
		'high'     => array(
			'background' => '#FF6A2D',
			'color'      => '#FFFFFF',
		),
		'medium'   => array(
			'background' => '#FFD700',
			'color'      => '#242528',
		),
		'low'      => array(
			'background' => '#1B5FFF',
			'color'      => '#FFFFFF',
		),
	);

	/** Pill tone → background and text colour of a status pill. */
	private const PILLS = array(
		'critical' => array(
			'background' => '#FDF0F0',
			'color'      => '#D61E1E',
		),
		'neutral'  => array(
			'background' => '#F8F8F9',
			'color'      => '#3E3F42',
		),
	);

	/** Status icon → its image under `assets/email/`. */
	private const ICONS = array(
		'check' => 'status-check.png',
	);

	/**
	 * Trend direction → arrow image and text colour of a KPI change. The change is shown
	 * without a sign, as the design draws it: the arrow carries the direction, and its alt
	 * text (also the plain-text part's `data-text`) is the sign, so images off and the text
	 * part still tell a rise from a fall.
	 */
	private const TRENDS = array(
		'up'   => array(
			'icon'  => 'arrow-up-right.png',
			'color' => '#009E4F',
			'alt'   => '+',
		),
		'down' => array(
			'icon'  => 'arrow-down-right.png',
			'color' => '#D61E1E',
			'alt'   => '−',
		),
	);

	/** The same, for a figure where lower is better (a response time): a fall is green. */
	private const TRENDS_LOWER_IS_BETTER = array(
		'up'   => array(
			'icon'  => 'arrow-up-right-red.png',
			'color' => '#D61E1E',
			'alt'   => '+',
		),
		'down' => array(
			'icon'  => 'arrow-down-right-green.png',
			'color' => '#009E4F',
			'alt'   => '−',
		),
	);

	/**
	 * Render a named template: an account email, an alert, a report email or a
	 * `document` page.
	 *
	 * An email links its static images from the image host ({@see EmailAssets::url()}) in every
	 * render. When `$data['graphics']` maps a slot the template declares to a valid image from
	 * {@see EmailGraphics}, it is rendered twice: `body` and `text` without the drawn images and
	 * without a `cid:` reference (S5), and `inline_body` with them, each image it references once
	 * in `attachments`. A graphics error leaves the email without drawn images (S2).
	 * A `document` page is rendered once and links its header from the plugin.
	 *
	 * @param array<string,mixed> $data
	 * @return Rendered
	 */
	public function render( string $template, array $data ): array {
		if ( ! isset( self::TEMPLATES[ $template ] ) ) {
			throw new \InvalidArgumentException( 'Unknown email template.' );
		}

		$graphics = $data['graphics'] ?? null;
		unset( $data['graphics'] );

		$path       = $this->directory() . '/' . self::TEMPLATES[ $template ];
		$definition = include $path . '.php';
		if ( ! empty( $definition['document'] ) ) {
			return $this->build( $path, $definition, $data, array() );
		}

		return $this->with_images(
			function ( array $images ) use ( $path, $definition, $data ): array {
				return $this->build( $path, $definition, $data, $images );
			},
			self::declared_images( $definition, $graphics )
		);
	}

	/**
	 * The email rendered by `$build`, with its drawn images when there are any (S5): `body` and
	 * `text` from a render without them, so neither holds a `src="cid:` reference; and, from a
	 * second render with them, `inline_body` with each image it references once in
	 * `attachments`. The static images are links in both renders ({@see self::asset()}), never
	 * attachments. A failing second render leaves the email without drawn images (S2).
	 *
	 * @param callable(array<string, Image>): Rendered $build  Renders the email with the images given.
	 * @param array<string, Image>                     $images Valid images by declared slot.
	 * @return Rendered
	 */
	private function with_images( callable $build, array $images ): array {
		$rendered = $build( array() );
		if ( array() === $images ) {
			return $rendered;
		}

		try {
			$inline_body = $build( $images )['body'];
		} catch ( \Throwable $throwable ) {
			return $rendered;
		}

		$attachments = array();
		foreach ( $images as $image ) {
			if ( false !== strpos( $inline_body, self::CID_REFERENCE . $image['cid'] . '"' ) ) {
				$attachments[] = array(
					'content'  => $image['content'],
					'filename' => $image['filename'],
					'type'     => $image['type'],
					'cid'      => $image['cid'],
				);
			}
		}
		if ( array() === $attachments || false !== strpos( $rendered['body'], self::CID_REFERENCE ) ) {
			return $rendered;
		}

		$rendered['inline_body'] = $inline_body;
		$rendered['attachments'] = $attachments;

		return $rendered;
	}

	/**
	 * The images of `$graphics` for the slots the definition declares — its `graphics` keys
	 * and its KPIs' `sparkline` slots — each checked again with {@see EmailGraphics::is_image()};
	 * an invalid one is left out.
	 *
	 * @param array<string,mixed> $definition
	 * @param mixed               $graphics
	 * @return array<string, Image>
	 */
	private static function declared_images( array $definition, $graphics ): array {
		if ( ! is_array( $graphics ) ) {
			return array();
		}

		$slots = array_keys( (array) ( $definition['graphics'] ?? array() ) );
		foreach ( (array) ( $definition['kpis'] ?? array() ) as $kpi ) {
			if ( is_array( $kpi ) && isset( $kpi['sparkline'] ) && is_string( $kpi['sparkline'] ) && EmailGraphics::is_sparkline_slot( $kpi['sparkline'] ) ) {
				$slots[] = $kpi['sparkline'];
			}
		}

		$images = array();
		foreach ( $slots as $slot ) {
			$slot = (string) $slot;
			if ( isset( $graphics[ $slot ] ) && EmailGraphics::is_image( $slot, $graphics[ $slot ] ) ) {
				$images[ $slot ] = $graphics[ $slot ];
			}
		}

		return $images;
	}

	/**
	 * Render the email of a notification event ({@see EventCatalogue}).
	 *
	 * Events in `EVENT_TEMPLATES` use their file-based design through an adapter.
	 * Otherwise an event with a template of its own — `resources/email/event/<slug>/<slug>.php` and `.html`,
	 * the same trio as an account email, `<slug>` being the event id with dots and underscores
	 * turned into hyphens (`login.sign_in` → `login-sign-in`) — is rendered from it, with the
	 * event's `data` in `$data`. A template is dropped in without touching code. Every catalogue
	 * event has a template, so an event with none is a programming error.
	 *
	 * `$graphics` are the images the sender built beside the event (`Report\ReportGraphics`), by
	 * slot. An event template takes only images it declares, each checked with
	 * {@see EmailGraphics::is_image()}.
	 *
	 * `$test` marks a test send; it changes nothing in the email, which carries no test banner.
	 *
	 * @param array<string,mixed> $data     The event's data ({@see EventCatalogue::data_contract()}).
	 * @param array<mixed>        $graphics Images by slot from {@see EmailGraphics}, never from the event's data.
	 * @return Rendered
	 */
	public function render_event( string $event_id, array $data, bool $test = false, array $graphics = array(), bool $unsubscribe = false ): array {
		if ( ! EventCatalogue::exists( $event_id ) && ! EventCatalogue::is_service_event( $event_id ) ) {
			throw new \InvalidArgumentException( 'Unknown notification event.' );
		}

		// Event data may come from the panel: it never supplies an image, and it is not a
		// field to print either.
		unset( $data['graphics'] );

		if ( isset( self::EVENT_TEMPLATES[ $event_id ] ) ) {
			list( $key, $adapter ) = self::EVENT_TEMPLATES[ $event_id ];
			$template              = $adapter::template( $adapter::facts( $data ) );
			$template['graphics']  = $graphics;
			$unsubscribe_url       = $unsubscribe ? ReportLinks::unsubscribe() : '';
			if ( '' !== $unsubscribe_url ) {
				$template['footer_reason']   = '';
				$template['unsubscribe_url'] = $unsubscribe_url;
			}

			return $this->render( $key, $template );
		}

		$slug = self::event_slug( $event_id );
		$path = $this->directory() . '/event/' . $slug . '/' . $slug;
		if ( is_file( $path . '.php' ) && is_file( $path . '.html' ) ) {
			$definition = include $path . '.php';

			return $this->with_images(
				function ( array $images ) use ( $path, $definition, $data ): array {
					return $this->build( $path, $definition, $data, $images );
				},
				array()
			);
		}

		throw new \LogicException( 'The notification event has no email template.' );
	}

	/**
	 * Whether the event is rendered from a file-based design of its own through an adapter.
	 */
	public static function has_event_template( string $event_id ): bool {
		return isset( self::EVENT_TEMPLATES[ $event_id ] );
	}

	/**
	 * The template directory name of an event: its id with dots and underscores as hyphens.
	 */
	public static function event_slug( string $event_id ): string {
		return str_replace( array( '.', '_' ), '-', $event_id );
	}

	/**
	 * Turn a template definition and its `.html` body into the finished email: with `$images`
	 * empty, the email without the images drawn from data; its static images are links either way.
	 *
	 * @param string               $path       The template's path without extension.
	 * @param array<string,mixed>  $definition What the template's `.php` returned.
	 * @param array<string,mixed>  $data
	 * @param array<string, Image> $images     Valid images by declared slot.
	 * @return Rendered
	 */
	private function build( string $path, array $definition, array $data, array $images ): array {
		$values = array_merge( $data, $definition['data'] ?? array() );

		// The slots are the renderer's alone: whatever the caller passed under a slot's
		// name is overwritten, with an empty string when there is no image.
		foreach ( EmailGraphics::SLOTS as $slot ) {
			$values[ $slot ] = '';
		}
		foreach ( (array) ( $definition['graphics'] ?? array() ) as $slot => $graphic ) {
			if ( EmailGraphics::MAP_SLOT === $slot && isset( $images[ $slot ] ) ) {
				$values[ $slot ] = $this->render_file(
					$this->directory() . '/components/map.html',
					array(
						'cid'    => $images[ $slot ]['cid'],
						'width'  => $images[ $slot ]['width'],
						'height' => $images[ $slot ]['height'],
						'radius' => EmailGraphics::FOCUS_MAP_HEIGHT === $images[ $slot ]['height'] ? EmailGraphics::FOCUS_MAP_RADIUS : EmailGraphics::MAP_RADIUS,
						'alt'    => (string) ( $graphic['alt'] ?? '' ),
					)
				);
			}
		}

		if ( isset( $definition['paragraphs'] ) ) {
			$values['paragraphs'] = $this->paragraphs( $definition['paragraphs'] );
		}
		if ( isset( $definition['kpis'] ) ) {
			$values['kpis'] = $this->kpis( $definition['kpis'], $images );
		}
		foreach ( $definition['tables'] ?? array() as $key => $table ) {
			$values[ $key ] = $this->table( $table );
		}
		foreach ( $definition['charts'] ?? array() as $key => $chart ) {
			$values[ $key ] = $this->bar_chart( $chart );
		}
		foreach ( $definition['calendars'] ?? array() as $key => $calendar ) {
			$values[ $key ] = $this->calendar( $calendar );
		}
		if ( isset( $definition['button'] ) ) {
			$values['button'] = $this->button( (array) $definition['button'] );
		}

		$subject     = (string) $definition['subject'];
		$heading     = (string) $definition['heading'];
		$content     = $this->render_file( $path . '.html', $values );
		$footer_text = $this->footer_text( (string) ( $definition['footer_reason'] ?? '' ) );
		$parts       = array(
			'intro'           => (string) ( $definition['intro'] ?? '' ),
			'intro_strong'    => (string) ( $definition['intro_strong'] ?? '' ),
			'intro_after'     => (string) ( $definition['intro_after'] ?? '' ),
			'intro_more'      => (string) ( $definition['intro_more'] ?? '' ),
			'intro_last'      => (string) ( $definition['intro_last'] ?? '' ),
			'intro_gap'       => (int) ( $definition['intro_gap'] ?? self::INTRO_GAP ),
			'manage_url'      => (string) ( $values['manage_url'] ?? '' ),
			'unsubscribe_url' => (string) ( $values['unsubscribe_url'] ?? '' ),
		);

		if ( ! empty( $definition['document'] ) ) {
			// A document to download, not an email: its own wide page, no email footer.
			// A browser shows it, so its styles stay in the head.
			$template_css = $this->extract_styles( $content );
			$header_image = EmailAssets::local_url( EmailAssets::DOCUMENT_HEADER );

			return array(
				'subject' => $subject,
				'body'    => $this->render_file(
					$this->directory() . '/document.html',
					array(
						'language'        => get_bloginfo( 'language' ),
						'subject'         => $subject,
						'heading'         => (string) $definition['heading'],
						'meta'            => (string) ( $definition['meta'] ?? '' ),
						'intro'           => (string) ( $definition['intro'] ?? '' ),
						'content'         => $content,
						'template_css'    => $template_css,
						'header_image'    => $header_image,
						'no_header_image' => '' === $header_image,
					)
				),
				'is_html' => true,
			);
		}

		$template_css = '';
		$content      = $this->inline_styles( $content, $template_css );

		return array(
			'subject' => $subject,
			'body'    => $this->layout( $subject, $heading, $content, $footer_text, $template_css, $parts ),
			'is_html' => true,
			'text'    => $this->layout_text( $heading, self::html_to_text( $content ), $footer_text, $parts ),
		);
	}

	/**
	 * The footer's sentence, closed with a period: the template's whole "You are receiving this … because …" sentence.
	 * It names no recipient address, so one rendering serves every recipient.
	 */
	private function footer_text( string $footer_reason ): string {
		return Sentences::close( $footer_reason );
	}

	/**
	 * The values both layouts show around the message itself: the optional intro
	 * line and the footer — the reason line, "Manage notifications · Unsubscribe from
	 * all emails" when both links are set (a report sent to the installation's recipients,
	 * carries the Manage link alone) and the brand line. A test send carries no
	 * banner: the test email's own text says it is a test.
	 *
	 * @param array{intro?:string,intro_strong?:string,intro_after?:string,intro_more?:string,intro_last?:string,intro_gap?:int,manage_url?:string,unsubscribe_url?:string} $parts Optional layout parts.
	 * @return array<string,string|bool>
	 */
	private function chrome( string $footer_text, array $parts ): array {
		$manage_url      = (string) ( $parts['manage_url'] ?? '' );
		$unsubscribe_url = '' !== $manage_url ? (string) ( $parts['unsubscribe_url'] ?? '' ) : '';

		$intro_gap = $parts['intro_gap'] ?? self::INTRO_GAP;

		// The intro is one sentence cut around its bold part, and ends with a period as the email texts write it.
		$intro        = (string) ( $parts['intro'] ?? '' );
		$intro_strong = (string) ( $parts['intro_strong'] ?? '' );
		$intro_after  = (string) ( $parts['intro_after'] ?? '' );
		if ( '' !== trim( $intro_after ) ) {
			$intro_after = self::close_end( $intro_after );
		} elseif ( '' !== trim( $intro_strong ) ) {
			$intro_after = self::close_end( $intro_strong ) === rtrim( $intro_strong ) ? '' : '.';
		} else {
			$intro = self::close_end( $intro );
		}

		return array(
			'intro'             => $intro,
			'intro_strong'      => $intro_strong,
			'intro_after'       => $intro_after,
			'intro_more'        => self::close_end( (string) ( $parts['intro_more'] ?? '' ) ),
			'intro_last'        => self::close_end( (string) ( $parts['intro_last'] ?? '' ) ),
			'intro_gap'         => (string) ( in_array( $intro_gap, self::INTRO_GAPS, true ) ? $intro_gap : self::INTRO_GAP ),
			'footer_text'       => $footer_text,
			'manage_both'       => '' !== $manage_url && '' !== $unsubscribe_url,
			'manage_only'       => '' !== $manage_url && '' === $unsubscribe_url,
			'manage_url'        => $manage_url,
			'manage_label'      => __( 'Manage notifications', 'durabl' ),
			'unsubscribe_url'   => $unsubscribe_url,
			'unsubscribe_label' => __( 'Unsubscribe from all emails', 'durabl' ),
			'year'              => gmdate( 'Y' ),
			'brand_url'         => self::BRAND_URL,
			'brand_host'        => 'durabl.net',
		);
	}

	/**
	 * `$text` closed with a period ({@see Sentences::close()}), keeping its leading space: the end of an intro may
	 * be the part after its bold words.
	 */
	private static function close_end( string $text ): string {
		$end = rtrim( $text );
		if ( '' === trim( $end ) ) {
			return $end;
		}

		return substr( $end, 0, strlen( $end ) - strlen( ltrim( $end ) ) ) . Sentences::close( $end );
	}

	/**
	 * Wrap rendered content in the shared layout: the header (the logo over the globe
	 * background), heading, optional intro line, and the footer.
	 *
	 * @param array{intro?:string,intro_strong?:string,intro_after?:string,intro_more?:string,intro_last?:string,intro_gap?:int,manage_url?:string,unsubscribe_url?:string} $parts Optional layout parts.
	 */
	private function layout( string $subject, string $heading, string $content, string $footer_text = '', string $template_css = '', array $parts = array() ): string {
		$logo_url = $this->asset( 'logo.png' );

		return $this->render_file(
			$this->directory() . '/layout.html',
			array(
				'language'        => get_bloginfo( 'language' ),
				'subject'         => $subject,
				'heading'         => $heading,
				'content'         => $content,
				'has_content'     => '' !== trim( $content ),
				'template_css'    => $template_css,
				'logo_url'        => $logo_url,
				'header_bg_url'   => self::css_url( $this->asset( 'header-background.png' ) ),
				'no_header_image' => '' === $logo_url,
			) + $this->chrome( $footer_text, $parts )
		);
	}

	/**
	 * `$url` when it can stand inside a CSS `url('…')` of a `style` attribute, else ''. `esc_url()` keeps
	 * parentheses and turns a quote into an entity the HTML parser decodes again before the CSS is read, so
	 * a URL with a quote, a parenthesis, a backslash or white space is refused instead of printed.
	 */
	private static function css_url( string $url ): string {
		return 1 === preg_match( '#^https?://[^\s\'"()\\\\<>]+$#', $url ) ? $url : '';
	}

	/**
	 * The plain-text counterpart of {@see self::layout()}.
	 *
	 * @param array{intro?:string,intro_strong?:string,intro_after?:string,intro_more?:string,intro_last?:string,intro_gap?:int,manage_url?:string,unsubscribe_url?:string} $parts Optional layout parts.
	 */
	private function layout_text( string $heading, string $content, string $footer_text = '', array $parts = array() ): string {
		$text = $this->render_file(
			$this->directory() . '/layout.txt',
			array(
				'heading' => $heading,
				'content' => $content,
			) + $this->chrome( $footer_text, $parts ),
			false
		);

		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", $text ) ) . "\n";
	}

	/**
	 * Plain text of HTML the templates produce.
	 *
	 * The supported model:
	 * - paragraphs, headings and tables are blocks, and a `div` or `li` outside a data cell ends a line;
	 * - a row of a data table (cells from `components/table-cell.html`, marked `data-text-cell`) is one line: its
	 *   cells that hold text, joined by a colon, empty cells left out. Inside a cell nothing starts a line: a
	 *   `<br>` becomes its `data-text` (a space without one) and a block that follows another block of the cell
	 *   (a stacked cell's second line) is joined with {@see self::TEXT_SEPARATOR};
	 * - an element that carries `data-text` stands for that text alone, with everything inside it: an image whose
	 *   meaning the text needs (a KPI's trend sign) names it, and `data-text=""` leaves a decoration or a chart out;
	 * - a link is its label and URL, and a button (a link whose class names a `button`) ends its line.
	 */
	public static function html_to_text( string $html ): string {
		$text = (string) preg_replace( '#<style\b[^>]*>.*?</style>#si', '', $html );
		$text = self::collapse_whitespace( $text );
		$text = self::replace_described( $text );
		// A line break written as an entity is whitespace like any other, never a line of its own in the
		// text part. The entities are decoded with the one flag set of the final decode below, so an
		// entity this step leaves alone (`&#13;` is not decoded under HTML5 rules) stays text there too.
		$text = (string) preg_replace_callback(
			'/&(?:#[0-9]+|#x[0-9a-f]+|[a-z]+);/i',
			static function ( array $matches ): string {
				$decoded = html_entity_decode( $matches[0], self::ENTITY_FLAGS, 'UTF-8' );

				return 1 === preg_match( '/^[\s\x{85}\x{2028}\x{2029}]$/u', $decoded ) ? ' ' : $matches[0];
			},
			$text
		);
		// An image whose meaning the text needs (a KPI's trend sign) names it in `data-text`.
		$text = (string) preg_replace( '#<img\b[^>]*\bdata-text=(["\'])(.*?)\1[^>]*>#i', '$2', $text );
		$text = (string) preg_replace_callback(
			'#<a\b[^>]*\bhref=(["\'])(.*?)\1[^>]*>(.*?)</a>#si',
			static function ( array $matches ): string {
				$url   = html_entity_decode( $matches[2], ENT_QUOTES, 'UTF-8' );
				$label = trim( strip_tags( $matches[3] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Markup the renderer built itself; style blocks are removed above.
				if ( '' === $url ) {
					return $label;
				}

				$link = '' === $label || html_entity_decode( $label, ENT_QUOTES, 'UTF-8' ) === $url ? $url : $label . ': ' . $url;

				return 1 === preg_match( '#^<a\b[^>]*\sclass=(["\'])[^"\']*button#i', $matches[0] ) ? $link . '<br>' : $link;
			},
			$text
		);
		$text = (string) preg_replace_callback(
			'#<td\b[^>]*\bdata-text-cell\b[^>]*>(.*?)</td>#si',
			static function ( array $matches ): string {
				$cell = (string) preg_replace( '#<br\b[^>]*\bdata-text=(["\'])(.*?)\1[^>]*>#i', '$2', $matches[1] );
				$cell = (string) preg_replace( '#<br\b[^>]*>#i', ' ', $cell );
				$cell = (string) preg_replace( '#</(?:div|p)>\s*(?=<(?:div|p)\b)#i', self::TEXT_SEPARATOR, $cell );
				$cell = strip_tags( $cell ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- As above.

				// A stacked cell's empty second line leaves a separator with nothing beside it.
				$parts = array();
				foreach ( explode( '·', $cell ) as $part ) {
					$part = (string) preg_replace( '/^(?:\s|&nbsp;|&#160;)+|(?:\s|&nbsp;|&#160;)+$/', '', $part );
					if ( '' !== $part ) {
						$parts[] = $part;
					}
				}

				return array() === $parts ? '' : '<td>' . implode( self::TEXT_SEPARATOR, $parts ) . '</td>';
			},
			$text
		);
		$text = (string) preg_replace( '#</td>\s*<td\b[^>]*>#i', ': ', $text );
		$text = (string) preg_replace( '#<br\s*/?>#i', "\n", $text );
		$text = (string) preg_replace( '#</(?:p|table|h[1-6])>#i', "\n\n", $text );
		$text = (string) preg_replace( '#</(?:tr|div|li)>#i', "\n", $text );
		$text = html_entity_decode( strip_tags( $text ), self::ENTITY_FLAGS, 'UTF-8' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- As above.

		$lines = array_map(
			static function ( string $line ): string {
				$line = (string) preg_replace( '/[ \t]+/', ' ', $line );

				// Spacer cells (&nbsp;) and cells with no text (an icon) leave blanks and separators at the start of a row.
				return (string) preg_replace( '/^(?:\s|\xC2\xA0|:)+|(?:\s|\xC2\xA0)+$/', '', $line );
			},
			explode( "\n", $text )
		);

		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $lines ) ) );
	}

	/**
	 * Every element that carries `data-text`, with everything inside it, as that text. An element that does not
	 * close is left as it is, with the rest of the markup.
	 */
	private static function replace_described( string $html ): string {
		$offset = 0;
		while ( 1 === preg_match( '#<(div|span|p|table)\b[^>]*\sdata-text=(["\'])(.*?)\2[^>]*>#i', $html, $open, PREG_OFFSET_CAPTURE, $offset ) ) {
			$tag   = strtolower( $open[1][0] );
			$start = $open[0][1];
			$end   = $start + strlen( $open[0][0] );
			$depth = 1;
			while ( $depth > 0 && 1 === preg_match( '#<(/?)' . $tag . '\b[^>]*>#i', $html, $next, PREG_OFFSET_CAPTURE, $end ) ) {
				$depth += '/' === $next[1][0] ? -1 : 1;
				$end    = (int) $next[0][1] + strlen( $next[0][0] );
			}
			if ( $depth > 0 ) {
				break;
			}
			$html   = substr( $html, 0, $start ) . $open[3][0] . substr( $html, $end );
			$offset = $start + strlen( $open[3][0] );
		}

		return $html;
	}

	/**
	 * Every whitespace run, vertical whitespace outside ASCII included (U+0085, U+2028, U+2029), as one space.
	 */
	private static function collapse_whitespace( string $text ): string {
		$collapsed = preg_replace( '/[\s\x{85}\x{2028}\x{2029}]+/u', ' ', $text );

		// Not UTF-8: collapse the ASCII whitespace alone.
		return null === $collapsed ? (string) preg_replace( '/\s+/', ' ', $text ) : $collapsed;
	}

	/**
	 * A value as the text it stands for, on one line.
	 *
	 * The supported model: a value put into a template is text, never markup. Its entities are decoded
	 * once, with {@see self::ENTITY_FLAGS}, and what that decoding leaves (`&#13;`, `&amp;#10;` after its
	 * one decode) is literal text. Every vertical whitespace character the value then holds — `\r`, `\n`,
	 * `\v`, `\f`, U+0085, U+2028 and U+2029, raw or decoded from an entity — becomes a space, so a value
	 * never starts a line in the HTML part or in the text/plain part. A template's own line breaks are
	 * markup (`cell-line-break.html`, `<br>`), never a character of a value.
	 */
	private static function plain_text( string $value ): string {
		$value  = html_entity_decode( $value, self::ENTITY_FLAGS, 'UTF-8' );
		$single = preg_replace( '/[\r\n\v\f\x{85}\x{2028}\x{2029}]/u', ' ', $value );

		// Not UTF-8: replace the ASCII line breaks alone.
		return null === $single ? str_replace( array( "\r", "\n", "\v", "\f" ), ' ', $value ) : $single;
	}

	/**
	 * A value escaped for HTML text: {@see self::plain_text()}, then every `&` it still holds encoded,
	 * so no text of a value is read back as an entity.
	 */
	private static function escape_text( string $value ): string {
		return esc_html( str_replace( '&', '&amp;', self::plain_text( $value ) ) );
	}

	/**
	 * Escaped text with every email address in it broken for auto-linkers: Gmail and other
	 * mail programs turn `name@example.com` into a blue `mailto:` link. A zero-width
	 * non-joiner after the `@` and before each dot of the domain keeps the address as it
	 * reads, but no longer one the mail program recognizes. A masked address
	 * (`j***@e***.com`) is broken the same way.
	 */
	private static function no_autolink( string $escaped ): string {
		return (string) preg_replace_callback(
			'/(?<=[^\s@;])@([^\s@<&]+\.[^\s@<&]*[^\s@<&.,;:!?)])/u',
			static function ( array $matches ): string {
				return '@&zwnj;' . str_replace( '.', '&zwnj;.', $matches[1] );
			},
			$escaped
		);
	}

	/**
	 * Escaped text with every `@` and every dot broken for auto-linkers, for a value that is a
	 * login, a name or a host (`help@evil.example`, `verify.example.com`) and so is not always
	 * recognizable as an address. A zero-width non-joiner follows each `@` and precedes each dot,
	 * so the text reads as it is but no mail program turns it into a link.
	 */
	private static function no_autolink_name( string $escaped ): string {
		return str_replace( array( '@', '.' ), array( '@&zwnj;', '&zwnj;.' ), $escaped );
	}

	/**
	 * Render plain-text paragraphs with safe clickable links. A paragraph is one line of text
	 * ({@see self::plain_text()}).
	 *
	 * @param string[] $paragraphs
	 */
	private function paragraphs( array $paragraphs ): string {
		$rendered = '';

		foreach ( $paragraphs as $paragraph ) {
			$text      = wp_kses(
				make_clickable( self::escape_text( $paragraph ) ),
				array(
					'a' => array(
						'href' => true,
						'rel'  => true,
					),
				)
			);
			$rendered .= $this->render_file(
				$this->directory() . '/components/paragraph.html',
				array( 'text' => $text )
			);
		}

		return $rendered;
	}

	/**
	 * Render KPI cards, three to a row.
	 *
	 * A card's `sparkline` names its slot; the image comes from `$images` alone.
	 *
	 * @param array<int,array{label:string,value:string,change?:string,trend?:string,lower_is_better?:bool,sparkline?:string,caption?:string}> $kpis
	 * @param array<string, Image> $images Valid images by declared slot.
	 */
	private function kpis( array $kpis, array $images ): string {
		$cells = array();

		foreach ( $kpis as $kpi ) {
			if ( isset( $kpi['caption'] ) ) {
				// A stat card: label, value and a grey caption; no trend or sparkline.
				$cells[] = $this->render_file(
					$this->directory() . '/components/kpi-stat.html',
					array(
						'label'   => $kpi['label'],
						'value'   => $kpi['value'],
						'caption' => $kpi['caption'],
					)
				);
				continue;
			}

			$trends        = empty( $kpi['lower_is_better'] ) ? self::TRENDS : self::TRENDS_LOWER_IS_BETTER;
			$trend         = $trends[ $kpi['trend'] ?? '' ] ?? null;
			$slot          = (string) ( $kpi['sparkline'] ?? '' );
			$sparkline_cid = EmailGraphics::is_sparkline_slot( $slot ) && isset( $images[ $slot ] ) ? $images[ $slot ]['cid'] : '';
			$trend_url     = null !== $trend ? $this->asset( $trend['icon'] ) : '';
			$cells[]       = $this->render_file(
				$this->directory() . '/components/kpi.html',
				array(
					'label'         => $kpi['label'],
					'value'         => $kpi['value'],
					'change'        => $kpi['change'] ?? '',
					'trend_url'     => $trend_url,
					'trend_color'   => null !== $trend ? $trend['color'] : '#242528',
					'trend_alt'     => null !== $trend ? $trend['alt'] : '',
					// Without the arrow its sign is the text: the change itself is shown without one.
					'trend_sign'    => null !== $trend && '' === $trend_url ? $trend['alt'] : '',
					'sparkline_cid' => $sparkline_cid,
				)
			);
		}

		if ( array() === $cells ) {
			return '';
		}

		$gap  = $this->read( $this->directory() . '/components/kpi-gap.html' );
		$rows = array();
		foreach ( array_chunk( $cells, self::KPIS_PER_ROW ) as $row ) {
			$rows[] = $this->render_file(
				$this->directory() . '/components/kpi-row.html',
				array( 'cells' => implode( $gap, $row ) )
			);
		}

		return $this->render_file(
			$this->directory() . '/components/kpis.html',
			array( 'rows' => implode( $this->read( $this->directory() . '/components/kpi-row-gap.html' ), $rows ) )
		);
	}

	/**
	 * Render a bar chart as HTML tables, so it is drawn from the data and needs
	 * no image. Groups are spread edge to edge (spacer cells share the free
	 * width); each bar's height is its value against the chart's largest value,
	 * scaled to `max_height` px; `axis` labels run edge to edge under the bars. Bars are
	 * `bar_width` px wide (default 16): a long period narrows them to stay in the card. An
	 * empty string when there are no groups.
	 *
	 * @param array{max_height:int,series:string[],groups:array<int,array{label?:string,values:array<int,array{value:float|int,label?:string}>}>,axis?:string[],bar_width?:int} $chart
	 */
	private function bar_chart( array $chart ): string {
		if ( array() === $chart['groups'] ) {
			return '';
		}

		$max = 0;
		foreach ( $chart['groups'] as $group ) {
			foreach ( $group['values'] as $bar ) {
				$max = max( $max, (float) $bar['value'] );
			}
		}

		$spacer = $this->read( $this->directory() . '/components/chart-spacer.html' );
		$groups = array();
		foreach ( $chart['groups'] as $group ) {
			$bars = '';
			foreach ( array_values( $group['values'] ) as $index => $bar ) {
				$series = $chart['series'][ $index ] ?? 'accent';
				$bars  .= $this->render_file(
					$this->directory() . '/components/bar.html',
					array(
						'label'  => $bar['label'] ?? '',
						'width'  => (int) ( $chart['bar_width'] ?? 16 ),
						'height' => $max > 0 ? (int) round( (float) $bar['value'] / $max * (int) $chart['max_height'] ) : 0,
						'color'  => self::SERIES[ $series ] ?? self::SERIES['accent'],
					)
				);
			}
			$groups[] = $this->render_file(
				$this->directory() . '/components/bar-group.html',
				array(
					'bars'    => $bars,
					'label'   => $group['label'] ?? '',
					'columns' => count( $group['values'] ),
				)
			);
		}

		// Axis labels run edge to edge in a second row, as the design draws them: the first starts
		// at the first bar's left edge, the last ends at the last bar's right edge, and equal gaps
		// share the width between them (00:00, 03:00, … 21:00 under 24 hours).
		$axis = '';
		if ( ! empty( $chart['axis'] ) ) {
			$labels = array_values( $chart['axis'] );
			$last   = count( $labels ) - 1;
			$cells  = array();
			foreach ( $labels as $index => $label ) {
				$cells[] = $this->render_file(
					$this->directory() . '/components/chart-axis-label.html',
					array(
						'label' => (string) $label,
						'align' => 0 === $index && $last > 0 ? 'left' : ( $last === $index && $last > 0 ? 'right' : 'center' ),
					)
				);
			}
			$axis = $this->render_file(
				$this->directory() . '/components/chart-axis.html',
				array(
					'columns' => (string) ( 2 * count( $groups ) - 1 ),
					'labels'  => implode( $spacer, $cells ),
				)
			);
		}

		return $this->render_file(
			$this->directory() . '/components/bar-chart.html',
			array(
				'groups' => implode( $spacer, $groups ),
				'axis'   => $axis,
			)
		);
	}

	/**
	 * Render a calendar of days: one grid per series, side by side, a column per weekday (Monday
	 * first) and a row per week, each day a 24px square shaded by its value; an empty string when
	 * there are no days. `offset` is the weekday of the first day (0 Monday … 6 Sunday), so blank
	 * squares come before it. A grid's five shades rank its days: the lowest fifth gets the
	 * lightest, the highest fifth the darkest, and equal values the same shade. The grids are
	 * left out of the text part, which reads `lines` instead, one per day; each day's square carries
	 * its line as its `aria-label`, since the values are not otherwise in the visible markup.
	 *
	 * @param array{offset?:int,weekdays:array<int,string>,lines?:array<int,string>,grids:array<int,array{label:string,tone?:string,values:array<int,int>,titles?:array<int,string>}>} $calendar
	 */
	private function calendar( array $calendar ): string {
		$days = 0;
		foreach ( $calendar['grids'] ?? array() as $grid ) {
			$days = max( $days, count( $grid['values'] ) );
		}
		if ( 0 === $days ) {
			return '';
		}

		$offset = max( 0, min( 6, (int) ( $calendar['offset'] ?? 0 ) ) );
		$weeks  = (int) ceil( ( $offset + $days ) / 7 );
		$spacer = $this->read( $this->directory() . '/components/chart-spacer.html' );
		$gap    = $this->read( $this->directory() . '/components/calendar-row-gap.html' );

		$letters = array();
		foreach ( array_slice( array_values( $calendar['weekdays'] ), 0, 7 ) as $letter ) {
			$letters[] = $this->render_file( $this->directory() . '/components/calendar-weekday.html', array( 'letter' => (string) $letter ) );
		}

		// The screen-reader label of a day is the text part's line for it, so both read the same words.
		$lines = array_values( $calendar['lines'] ?? array() );
		$grids = array();
		foreach ( $calendar['grids'] as $grid ) {
			$shades = self::CALENDAR_SHADES[ $grid['tone'] ?? 'accent' ] ?? self::CALENDAR_SHADES['accent'];
			$levels = self::calendar_levels( array_values( $grid['values'] ), count( $shades ) );
			$titles = array_values( $grid['titles'] ?? array() );
			$rows   = array( $this->render_file( $this->directory() . '/components/calendar-row.html', array( 'cells' => implode( $spacer, $letters ) ) ) );
			for ( $week = 0; $week < $weeks; $week++ ) {
				$cells = array();
				for ( $column = 0; $column < 7; $column++ ) {
					$day     = $week * 7 + $column - $offset;
					$known   = $day >= 0 && isset( $levels[ $day ] );
					$cells[] = $this->render_file(
						$this->directory() . '/components/calendar-day.html',
						array(
							'color' => $known ? ( $shades[ $levels[ $day ] ] ?? '' ) : '',
							'title' => $known ? (string) ( $titles[ $day ] ?? '' ) : '',
							'aria'  => $known ? (string) ( $lines[ $day ] ?? '' ) : '',
						)
					);
				}
				$rows[] = $gap . $this->render_file( $this->directory() . '/components/calendar-row.html', array( 'cells' => implode( $spacer, $cells ) ) );
			}
			$grids[] = $this->render_file(
				$this->directory() . '/components/calendar-grid.html',
				array(
					'label' => (string) $grid['label'],
					'rows'  => implode( '', $rows ),
				)
			);
		}

		$lines = '';
		foreach ( $calendar['lines'] ?? array() as $line ) {
			$lines .= $this->render_file( $this->directory() . '/components/calendar-line.html', array( 'line' => (string) $line ) );
		}

		return $this->render_file(
			$this->directory() . '/components/calendar.html',
			array(
				'grids' => implode( $this->read( $this->directory() . '/components/calendar-gap.html' ), $grids ),
				'lines' => $lines,
			)
		);
	}

	/**
	 * The shade of each value, 0 … `$shades - 1`, by its rank: `floor( rank * shades / count )`,
	 * the rank of a value being the place of the first equal one in ascending order.
	 *
	 * @param array<int,int> $values
	 * @return array<int,int>
	 */
	private static function calendar_levels( array $values, int $shades ): array {
		$sorted = $values;
		sort( $sorted );
		$rank = array();
		foreach ( $sorted as $index => $value ) {
			if ( ! isset( $rank[ $value ] ) ) {
				$rank[ $value ] = $index;
			}
		}
		$count  = count( $values );
		$levels = array();
		foreach ( $values as $day => $value ) {
			$levels[ $day ] = min( $shades - 1, (int) floor( $rank[ $value ] * $shades / $count ) );
		}

		return $levels;
	}

	/**
	 * Render a data table; an empty string when it has no rows, so the
	 * template's `{{#if}}` drops the whole section.
	 *
	 * A column takes its `width` from the design (px; `nowrap` keeps it on one line) or shares
	 * the rest of the table's inner `width` (default {@see self::TABLE_WIDTH})
	 * equally with the other columns; `head_align` centres every head label. A
	 * cell is a string, or an array with
	 * `text` and one of `flag` (ISO country code, or `other`), `lines` (text with
	 * forced line breaks), `secondary` (a second, muted line; a `regular` column
	 * sets the first at weight 400), `from`/`to` (a version change), `badge` (a
	 * severity: the text on a coloured badge) or `dots` (severity + text pairs,
	 * each after a coloured dot).
	 *
	 * @param array{head?:bool,width?:int,head_align?:string,columns:array<int,array{label:string,align?:string,width?:int|float,muted?:bool,tone?:string,truncate?:bool,small?:bool,nowrap?:bool,regular?:bool}>,rows:array<int,array<int,string|array{text?:string,flag?:string,lines?:array<int,string>,secondary?:string,from?:string,to?:string,valign?:string,badge?:string,tone?:string,avatar?:string,background?:string,color?:string,pill?:string,icon?:string,dots?:array<int,array{severity:string,text:string}>}>>} $table
	 */
	private function table( array $table ): string {
		if ( array() === $table['rows'] ) {
			return '';
		}

		$columns = $table['columns'];
		$last    = count( $columns ) - 1;
		$fixed   = 0;
		$shared  = 0;
		foreach ( $columns as $column ) {
			if ( isset( $column['width'] ) ) {
				$fixed += (int) $column['width'];
			} else {
				++$shared;
			}
		}
		$share  = (int) floor( max( 0, (int) ( $table['width'] ?? self::TABLE_WIDTH ) - $fixed ) / max( 1, $shared ) );
		$widths = array();
		foreach ( $columns as $index => $column ) {
			// A cell's CSS width excludes its 16px padding on each side.
			$outer            = isset( $column['width'] ) ? (int) $column['width'] : $share;
			$widths[ $index ] = 'width:' . max( 0, $outer - 2 * self::CELL_PADDING ) . 'px;';
		}

		$head = '';
		foreach ( ( $table['head'] ?? true ) ? $columns : array() as $index => $column ) {
			$radius = '';
			if ( 0 === $index ) {
				$radius .= 'border-top-left-radius:15px;';
			}
			if ( $last === $index ) {
				$radius .= 'border-top-right-radius:15px;';
			}
			$head .= $this->render_file(
				$this->directory() . '/components/table-head-cell.html',
				array(
					'label'  => $column['label'],
					'align'  => self::align( isset( $table['head_align'] ) ? array( 'align' => $table['head_align'] ) : $column ),
					'color'  => ! empty( $column['muted'] ) ? '#3E3F42' : '#242528',
					'width'  => $widths[ $index ],
					'radius' => $radius,
				)
			);
		}

		$rows      = '';
		$last_row  = count( $table['rows'] ) - 1;
		$row_index = 0;
		foreach ( $table['rows'] as $row ) {
			$cells = '';
			foreach ( array_values( $row ) as $index => $cell ) {
				$cell   = is_array( $cell ) ? $cell : array( 'text' => (string) $cell );
				$column = $columns[ $index ] ?? array();
				$cells .= $this->render_file(
					$this->directory() . '/components/table-cell.html',
					array(
						'content' => $this->cell( $cell, $column, (int) ( isset( $column['width'] ) ? $column['width'] : $share ) - 2 * self::CELL_PADDING ),
						'color'   => self::cell_color( $cell, $column ),
						'align'   => self::align( $column ),
						'valign'  => isset( $cell['valign'] ) && 'top' === $cell['valign'] ? 'top' : 'middle',
						'width'   => $widths[ $index ] ?? '',
						'border'  => $row_index < $last_row ? 'border-bottom:1px solid #F8F8F9;' : '',
						'nowrap'  => ! empty( $column['nowrap'] ) ? 'white-space:nowrap;' : '',
					)
				);
			}
			$rows .= $this->render_file( $this->directory() . '/components/table-row.html', array( 'cells' => $cells ) );
			++$row_index;
		}

		return $this->render_file(
			$this->directory() . '/components/table.html',
			array(
				'head' => $head,
				'rows' => $rows,
			)
		);
	}

	/**
	 * Render one table cell's content from its own component.
	 *
	 * A `truncate` column keeps its text on one line and ends it with an ellipsis
	 * at the column's content width; a `small` column sets text beside a flag
	 * at 15px.
	 *
	 * @param array{text?:string,flag?:string,lines?:array<int,string>,secondary?:string,from?:string,to?:string,valign?:string,badge?:string,tone?:string,avatar?:string,background?:string,color?:string,pill?:string,icon?:string,dots?:array<int,array{severity:string,text:string}>} $cell
	 * @param array{truncate?:bool,small?:bool,regular?:bool} $column
	 * @param int                                   $content_width Column width less the cell padding, px.
	 */
	private function cell( array $cell, array $column = array(), int $content_width = 0 ): string {
		$text = (string) ( $cell['text'] ?? '' );

		if ( isset( $cell['lines'] ) && ! empty( $column['truncate'] ) && $content_width > 0 ) {
			// A `truncate` column stacks the lines, each on one line ending in an ellipsis: the first at weight 500,
			// the rest regular and muted.
			$lines = '';
			foreach ( array_values( (array) $cell['lines'] ) as $index => $line ) {
				$lines .= trim(
					$this->render_file(
						$this->directory() . '/components/cell-line.html',
						array(
							'text'       => $line,
							'line_style' => 0 === $index ? 'font-weight:500;color:#242528;' : 'margin:2px 0 0 0;color:#3E3F42;',
							'max_width'  => (string) $content_width,
						)
					)
				);
			}

			return $lines;
		}

		if ( isset( $cell['lines'] ) ) {
			// A forced line break the design draws inside one cell. In the text part the cell stays on its row's
			// line: a label's lines read as one phrase ("Last successful backup"), a value's lines as separate facts.
			$lines = array();
			foreach ( (array) $cell['lines'] as $line ) {
				$lines[] = trim( $this->render_file( $this->directory() . '/components/cell-text.html', array( 'text' => $line ) ) );
			}
			$label = isset( $column['tone'] ) && 'label' === $column['tone'];
			$break = trim( $this->render_file( $this->directory() . '/components/cell-line-break.html', array( 'separator' => $label ? ' ' : self::TEXT_SEPARATOR ) ) );

			return implode( $break, $lines );
		}

		if ( isset( $cell['badge'] ) ) {
			$severity = self::SEVERITIES[ strtolower( (string) $cell['badge'] ) ] ?? self::SEVERITIES['low'];

			return $this->render_file(
				$this->directory() . '/components/cell-badge.html',
				array(
					'text'       => $text,
					'background' => $severity['background'],
					'color'      => $severity['color'],
				)
			);
		}

		if ( isset( $cell['avatar'] ) ) {
			// Initials on a round colour swatch, then the name.
			return trim(
				$this->render_file(
					$this->directory() . '/components/cell-avatar.html',
					array(
						'text'       => $text,
						'initials'   => (string) $cell['avatar'],
						'background' => self::hex( (string) ( $cell['background'] ?? '' ), '#242528' ),
						'color'      => self::hex( (string) ( $cell['color'] ?? '' ), '#FFFFFF' ),
					)
				)
			);
		}

		if ( isset( $cell['pill'] ) ) {
			$pill = self::PILLS[ (string) $cell['pill'] ] ?? self::PILLS['neutral'];

			return trim(
				$this->render_file(
					$this->directory() . '/components/cell-pill.html',
					array(
						'text'       => $text,
						'background' => $pill['background'],
						'color'      => $pill['color'],
					)
				)
			);
		}

		if ( isset( $cell['icon'] ) && is_string( $cell['icon'] ) && isset( self::ICONS[ $cell['icon'] ] ) ) {
			// The text is the icon's alt text, and stands in its place without the icon.
			$icon = $this->asset( self::ICONS[ $cell['icon'] ] );

			return trim(
				$this->render_file(
					$this->directory() . '/components/cell-icon.html',
					array(
						'text'    => $text,
						'icon'    => $icon,
						'no_icon' => '' === $icon,
					)
				)
			);
		}

		if ( isset( $cell['dots'] ) ) {
			// One coloured dot per severity, 16px apart.
			$items = '';
			$dots  = (array) $cell['dots'];
			$last  = count( $dots ) - 1;
			foreach ( array_values( $dots ) as $index => $dot ) {
				$severity = self::SEVERITIES[ strtolower( (string) $dot['severity'] ) ] ?? self::SEVERITIES['low'];
				$items   .= trim(
					$this->render_file(
						$this->directory() . '/components/cell-dot.html',
						array(
							'text'       => (string) $dot['text'],
							'background' => $severity['background'],
							'gap'        => $last === $index ? '0' : '16',
						)
					)
				);
			}

			return trim( $this->render_file( $this->directory() . '/components/cell-dots.html', array( 'items' => $items ) ) );
		}

		$truncate = ! empty( $column['truncate'] ) && $content_width > 0;
		if ( isset( $cell['secondary'] ) ) {
			return $this->render_file(
				$this->directory() . '/components/cell-stacked.html',
				array(
					'text'       => $text,
					'secondary'  => $cell['secondary'],
					'weight'     => ! empty( $column['regular'] ) ? '400' : '500',
					// A `truncate` column ends both lines with an ellipsis at its content width.
					'text_style' => $truncate ? 'max-width:' . $content_width . 'px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;' : '',
					'max_width'  => (string) $content_width,
				)
			);
		}
		if ( isset( $cell['from'], $cell['to'] ) ) {
			$arrow = $this->asset( 'arrow-right.png' );

			return $this->render_file(
				$this->directory() . '/components/cell-version.html',
				array(
					'from'     => $cell['from'],
					'to'       => $cell['to'],
					'arrow'    => $arrow,
					'no_arrow' => '' === $arrow,
				)
			);
		}

		// An ISO country code, or `other` for the globe icon of a remainder row. Only a code with a
		// flag PNG gets the flag's layout; any other code is plain text.
		$flag = isset( $cell['flag'] ) && is_string( $cell['flag'] ) && 1 === preg_match( '/^(?:[a-z]{2}|other)$/D', strtolower( $cell['flag'] ) )
			? 'flag-' . strtolower( $cell['flag'] ) . '.png'
			: '';
		if ( '' !== $flag && in_array( $flag, EmailAssets::names(), true ) ) {
			$style = ! empty( $column['small'] ) ? 'font-size:15px;' : '';
			if ( $truncate ) {
				// The flag and its 12px gap take 34px of the column.
				$style .= 'max-width:' . max( 0, $content_width - 34 ) . 'px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;';
			}

			// A country never ends in an ellipsis: where the column would cut its name (an
			// estimate at 0.6em a byte) its ISO code is shown everywhere, elsewhere on a phone only
			// (`components/cell-flag.html`).
			$short = ReportFormat::short_country( (string) ( $cell['flag'] ?? '' ), $text );
			$em    = ! empty( $column['small'] ) ? 15 : 16;
			if ( $truncate && '' !== $short && strlen( $text ) * $em * 0.6 > $content_width - 34 ) {
				$text  = $short;
				$short = '';
			}

			return $this->render_file(
				$this->directory() . '/components/cell-flag.html',
				array(
					'text'       => $text,
					'flag'       => $this->asset( $flag ),
					'text_style' => $style,
					'short'      => $short,
					'full_class' => '' !== $short ? ' durabl-email-country-full' : '',
				)
			);
		}
		if ( $truncate ) {
			return $this->render_file(
				$this->directory() . '/components/cell-truncate.html',
				array(
					'text'      => $text,
					'max_width' => $content_width,
				)
			);
		}

		return trim( $this->render_file( $this->directory() . '/components/cell-text.html', array( 'text' => $text ) ) );
	}

	/**
	 * A single primary button, from a definition's `button`: `url` (from `$data`; an empty one
	 * renders nothing, so no email carries an empty link), `label`, and `width` — `full`, the
	 * button filling the card's 550px content width (`components/button-full.html`), or `auto`
	 * (the default), as wide as its label plus 18px on each side (17px padding, 1px border) and aligned right
	 * (`components/button-right.html`). Both are 44px high.
	 *
	 * @param array{url?:string,label?:string,width?:string} $button
	 */
	private function button( array $button ): string {
		$url = (string) ( $button['url'] ?? '' );
		if ( '' === $url ) {
			return '';
		}

		return trim(
			$this->render_file(
				$this->directory() . '/components/' . ( 'full' === ( $button['width'] ?? '' ) ? 'button-full.html' : 'button-right.html' ),
				array(
					'url'   => $url,
					'label' => (string) ( $button['label'] ?? '' ),
				)
			)
		);
	}

	/**
	 * Text colour of a cell: red for a cell whose `tone` is `critical`, grey in a
	 * `label` column, else the default text colour.
	 *
	 * @param array{tone?:string} $cell
	 * @param array{tone?:string} $column
	 */
	private static function cell_color( array $cell, array $column ): string {
		if ( isset( $cell['tone'] ) && 'critical' === $cell['tone'] ) {
			return '#D61E1E';
		}

		return isset( $column['tone'] ) && 'label' === $column['tone'] ? '#6A6B6D' : '#242528';
	}

	/**
	 * Text alignment of a column: right or center when the column asks for it,
	 * else left.
	 *
	 * @param array{align?:string} $column
	 */
	private static function align( array $column ): string {
		return isset( $column['align'] ) && in_array( $column['align'], array( 'right', 'center' ), true ) ? $column['align'] : 'left';
	}

	/**
	 * A `#RRGGBB` colour from template data, or the fallback for anything else —
	 * the value lands in a style attribute.
	 */
	private static function hex( string $color, string $fallback ): string {
		return 1 === preg_match( '/^#[0-9A-Fa-f]{6}$/D', $color ) ? $color : $fallback;
	}

	/**
	 * The image host's URL a template's `src` links one static email image by ({@see EmailAssets::url()}),
	 * the same in every render; an empty string for a name that is not one of the images (a flag without
	 * a PNG), so the template leaves the image out.
	 */
	private function asset( string $file ): string {
		return EmailAssets::url( $file );
	}

	/**
	 * Take a template's style blocks out of it and answer their rules.
	 *
	 * @param string $content Rendered template content; style blocks are removed from it.
	 */
	private function extract_styles( string &$content ): string {
		$styles  = '';
		$content = (string) preg_replace_callback(
			'/<style(?:\s[^>]*)?>(.*?)<\/style>/si',
			static function ( array $matches ) use ( &$styles ): string {
				$styles .= $matches[1];
				return '';
			},
			$content
		);

		return $styles;
	}

	/**
	 * Move a template's style rules onto the elements they select, so the message
	 * keeps its look in clients that drop the `<style>` element of the head.
	 *
	 * A rule selects by one class, or by a comma-separated list of single classes;
	 * any other selector is refused rather than dropped. `@media` blocks cannot be
	 * inlined and go to the head.
	 *
	 * @param string $content  Rendered template content; its style blocks are removed.
	 * @param string $head_css Set to the rules that stay in the head.
	 */
	private function inline_styles( string $content, string &$head_css ): string {
		$css      = (string) preg_replace( '#/\*.*?\*/#s', '', $this->extract_styles( $content ) );
		$head_css = '';
		$css      = (string) preg_replace_callback(
			'/@media[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/s',
			static function ( array $matches ) use ( &$head_css ): string {
				$head_css .= $matches[0] . "\n";
				return '';
			},
			$css
		);

		$rules = array();
		preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$classes = array();
			foreach ( explode( ',', $match[1] ) as $selector ) {
				if ( 1 !== preg_match( '/^\.([A-Za-z0-9_-]+)$/D', trim( $selector ), $selected ) ) {
					throw new \RuntimeException( 'Unsupported email template selector.' );
				}
				$classes[] = $selected[1];
			}

			$declarations = array();
			foreach ( explode( ';', $match[2] ) as $declaration ) {
				$parts = explode( ':', $declaration, 2 );
				if ( 2 === count( $parts ) && '' !== trim( $parts[0] ) ) {
					$declarations[] = trim( $parts[0] ) . ':' . trim( (string) preg_replace( '/\s+/', ' ', $parts[1] ) ) . ';';
				}
			}
			foreach ( $classes as $name ) {
				$rules[] = array( $name, implode( '', $declarations ) );
			}
		}

		if ( array() === $rules ) {
			return $content;
		}

		return (string) preg_replace_callback(
			'/<([a-z][a-z0-9]*)(\s[^>]*?)?(\s*\/?)>/i',
			static function ( array $matches ) use ( $rules ): string {
				$attributes = $matches[2];
				if ( 1 !== preg_match( '/\sclass="([^"]*)"/i', $attributes, $class ) ) {
					return $matches[0];
				}

				$classes = preg_split( '/\s+/', trim( $class[1] ) );
				$style   = '';
				foreach ( $rules as $rule ) {
					if ( in_array( $rule[0], (array) $classes, true ) ) {
						$style .= $rule[1];
					}
				}
				if ( '' === $style ) {
					return $matches[0];
				}

				if ( 1 === preg_match( '/\sstyle="([^"]*)"/i', $attributes, $existing ) ) {
					$attributes = str_replace( $existing[0], ' style="' . esc_attr( $style ) . $existing[1] . '"', $attributes );
				} else {
					$attributes .= ' style="' . esc_attr( $style ) . '"';
				}

				return '<' . $matches[1] . $attributes . $matches[3] . '>';
			},
			$content
		);
	}

	/**
	 * Render one template file with substitutions and optional blocks: escaped
	 * for HTML, or verbatim for a plain-text file. `{{key:nolink}}` is escaped text
	 * in which no email address is turned into a link by the mail program
	 * ({@see self::no_autolink()}); in a plain-text file it is the plain value.
	 * `{{key:nolinkname}}` does the same for a name or host ({@see self::no_autolink_name()}).
	 *
	 * @param array<string,mixed> $data
	 */
	private function render_file( string $path, array $data, bool $html = true ): string {
		$template = $this->read( $path );
		$template = (string) preg_replace_callback(
			'/\{\{#if\s+([a-z0-9_]+)\s*\}\}(.*?)\{\{\/if\}\}/si',
			static function ( array $matches ) use ( $data ): string {
				return ! empty( $data[ $matches[1] ] ) ? $matches[2] : '';
			},
			$template
		);

		return (string) preg_replace_callback(
			'/\{\{\s*([a-z0-9_]+)(?::(html|url|nolink|nolinkname))?\s*\}\}/i',
			static function ( array $matches ) use ( $data, $html ): string {
				$key = $matches[1];
				if ( ! isset( $data[ $key ] ) || ! is_scalar( $data[ $key ] ) ) {
					return '';
				}

				$value = (string) $data[ $key ];
				$mode  = $matches[2] ?? '';
				if ( 'url' === $mode ) {
					return $html ? esc_url( $value ) : esc_url_raw( $value );
				}
				if ( 'html' === $mode ) {
					return $value;
				}
				if ( 'nolink' === $mode && $html ) {
					return self::no_autolink( self::escape_text( $value ) );
				}
				if ( 'nolinkname' === $mode && $html ) {
					return self::no_autolink_name( self::escape_text( $value ) );
				}

				return $html ? self::escape_text( $value ) : self::plain_text( $value );
			},
			$template
		);
	}

	/** Read a local template file. */
	private function read( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin resource, not a remote URL.
		$content = file_get_contents( $path );
		if ( false === $content ) {
			throw new \RuntimeException( 'Email template could not be read.' );
		}

		return $content;
	}

	/**
	 * The directory of the email templates; a test points it at a copy.
	 */
	protected function directory(): string {
		return dirname( __DIR__, 2 ) . '/resources/email';
	}
}
