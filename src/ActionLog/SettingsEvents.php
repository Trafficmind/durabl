<?php

namespace Durabl\Plugin\ActionLog;

use Durabl\Plugin\Model\ActionLogEvent;
use Durabl\Plugin\Service\ActionLogParams;
use Durabl\Plugin\Service\ActionLogsService;
use Durabl\Plugin\Waf\FirewallOverride;

defined( 'ABSPATH' ) || exit;

/**
 * Site settings and firewall events: WordPress settings and network settings an
 * administrator changes, and every change saved through Durabl's own screens.
 *
 * WordPress settings are a fixed list: options are also how plugins keep caches and
 * state, and recording every write would bury the changes someone made.
 *
 * Durabl's changes are taken from its REST routes rather than from each setting: every
 * screen saves through one, so a write that succeeded is the change, and its parameters
 * are already in the record.
 *
 * It also owns the texts of three events other classes record: clearing the Live Traffic
 * log ({@see \Durabl\Plugin\Service\LiveTrafficLogService}), the reset of the Durabl
 * settings ({@see \Durabl\Plugin\Service\SettingsResetService}) and the firewall switch
 * of `wp durabl firewall` ({@see \Durabl\Plugin\Cli\FirewallCommand}).
 */
final class SettingsEvents {

	public const OPTION_CHANGED          = 'option_changed';
	public const NETWORK_OPTION_CHANGED  = 'network_option_changed';
	public const DURABL_SETTINGS_CHANGED = 'durabl_settings_changed';
	public const FIREWALL_CHANGED        = 'firewall_changed';
	public const LIVE_TRAFFIC_CLEARED    = 'live_traffic_cleared';
	public const DURABL_SETTINGS_RESET   = 'durabl_settings_reset';
	public const FIREWALL_SWITCHED_OFF   = 'firewall_switched_off';
	public const FIREWALL_SWITCHED_ON    = 'firewall_switched_on';

	/** WordPress settings worth a record: Settings → General, Writing, Reading, Discussion, Media, Permalinks. */
	private const OPTIONS = array(
		'blogname',
		'blogdescription',
		'siteurl',
		'home',
		'admin_email',
		'users_can_register',
		'default_role',
		'WPLANG',
		'timezone_string',
		'gmt_offset',
		'date_format',
		'time_format',
		'start_of_week',
		'default_category',
		'default_post_format',
		'show_on_front',
		'page_on_front',
		'page_for_posts',
		'posts_per_page',
		'posts_per_rss',
		'rss_use_excerpt',
		'blog_public',
		'default_pingback_flag',
		'default_ping_status',
		'default_comment_status',
		'require_name_email',
		'comment_registration',
		'close_comments_for_old_posts',
		'thread_comments',
		'comment_moderation',
		'comment_previously_approved',
		'comments_notify',
		'moderation_notify',
		'show_avatars',
		'uploads_use_yearmonth_folders',
		'permalink_structure',
		'category_base',
		'tag_base',
		'wp_page_for_privacy_policy',
	);

	/** Network settings worth a record: Network Admin → Settings. */
	private const NETWORK_OPTIONS = array(
		'site_name',
		'admin_email',
		'registration',
		'registrationnotification',
		'add_new_users',
		'menu_items',
		'upload_space_check_disabled',
		'blog_upload_space',
		'upload_filetypes',
		'fileupload_maxk',
		'illegal_names',
		'limited_email_domains',
		'banned_email_domains',
		'WPLANG',
	);

	/** Durabl routes whose writes are not settings: polling, telemetry, steps of a running job. */
	private const SKIPPED_ROUTES = array(
		'#^/client-logs#',
		'#^/rum-beacon#',
		'#^/license/sync#',
		'#^/scanner/runs/\d+/advance#',
		'#^/domain-settings/assignment#',
		'#^/network-sites/check#',
		'#^/waf/export$#',
		'#^/ssl/labs#',
		// Starting a benchmark is a job; adding or removing a tracked URL is recorded.
		'#^/performance$#',
		// Recorded by ActionLogsService::update_settings(), even when the log is turned off.
		'#^/tools/audit-log/settings#',
		// Recorded by QuickActions\ActionJournal, with how the run ended; a preview changes nothing.
		'#^/quick-actions/#',
		'#^/settings-transfer/#',
		'#^/diagnostics#',
		// Recorded by SiteReportService through ActionJournal, without the description or the address.
		'#^/tools/site-info/(report|support)#',
		// Recorded by AuthEvents, with what changed.
		'#^/two-factor#',
		'#^/login-security/passkeys#',
		'#^/login-security/shop/#',
		'#^/login-security/users/#',
		'#^/login-security/sessions(?:/|$)#',
		// Recorded by LiveTrafficLogService, with how many entries went.
		'#^/live-traffic-settings/entries#',
		// Recorded by SettingsResetService, with whether every part was reset.
		'#^/settings/reset#',
		// A screen's state for one login session, not a setting.
		'#^/vpn/promo-banner/#',
		// Site Information's checks: they read this server and change nothing.
		'#^/tools/(time-check|connectivity-check|connection-test)$#',
	);

	/** Durabl routes filed under Firewall rather than Site settings. */
	private const FIREWALL_ROUTES = '#^/(custom-rules|waf-access-rules|rate-limits|owasp-rules|owasp-settings|challenge-settings|waf/|login-limit|ai-crawlers/status|ai-bot-detection/(settings|actions|blacklist))#';

	/** @var callable(): ActionLogsService */
	private static $log;

	/**
	 * Hook the events; `$log` resolves the action log when one fires.
	 *
	 * @param callable(): ActionLogsService $log
	 */
	public static function register_hooks( callable $log ): void {
		self::$log = $log;

		add_action( 'updated_option', array( self::class, 'on_option_updated' ), 10, 3 );
		add_action( 'update_site_option', array( self::class, 'on_network_option_updated' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'on_rest_response' ), 10, 3 );
	}

	/**
	 * `updated_option`: fired only when the value changed.
	 *
	 * @param string $option
	 * @param mixed  $old_value
	 * @param mixed  $value
	 */
	public static function on_option_updated( $option, $old_value = null, $value = null ): void {
		if ( func_num_args() >= 3 && in_array( $option, self::OPTIONS, true ) ) {
			self::add( ActionLogsService::CATEGORY_SETTINGS, self::OPTION_CHANGED, $option, self::change( $old_value, $value ) + ActionLogsService::site() );
		}
	}

	/**
	 * `update_site_option`: a network setting changed. On a single site WordPress keeps
	 * these as plain options, and `updated_option` has already recorded the change.
	 *
	 * @param string $option
	 * @param mixed  $value
	 * @param mixed  $old_value
	 */
	public static function on_network_option_updated( $option, $value = null, $old_value = null ): void {
		if ( func_num_args() >= 3 && is_multisite() && in_array( $option, self::NETWORK_OPTIONS, true ) ) {
			self::add( ActionLogsService::CATEGORY_SETTINGS, self::NETWORK_OPTION_CHANGED, $option, self::change( $old_value, $value ) );
		}
	}

	/**
	 * `rest_request_after_callbacks`: a Durabl write that succeeded. Returns the response untouched.
	 *
	 * @param mixed                 $response
	 * @param mixed                 $handler
	 * @param \WP_REST_Request|null $request
	 * @return mixed
	 */
	public static function on_rest_response( $response, $handler = null, $request = null ) {
		if ( ! $request instanceof \WP_REST_Request || is_wp_error( $response ) ) {
			return $response;
		}
		if ( $response instanceof \WP_REST_Response && $response->get_status() >= 400 ) {
			return $response;
		}

		$method = strtoupper( $request->get_method() );
		$prefix = '/durabl/v1';
		$route  = (string) $request->get_route();
		if ( 'GET' === $method || 'HEAD' === $method || 0 !== strpos( $route, $prefix . '/' ) ) {
			return $response;
		}

		// The route starts with the prefix and a slash, so the rest is never empty.
		$path = substr( $route, strlen( $prefix ) );
		if ( false === $path ) {
			return $response;
		}
		foreach ( self::SKIPPED_ROUTES as $pattern ) {
			if ( 1 === preg_match( $pattern, $path ) ) {
				return $response;
			}
		}

		$firewall = 1 === preg_match( self::FIREWALL_ROUTES, $path );
		self::add(
			$firewall ? ActionLogsService::CATEGORY_FIREWALL : ActionLogsService::CATEGORY_SETTINGS,
			$firewall ? self::FIREWALL_CHANGED : self::DURABL_SETTINGS_CHANGED,
			$path,
			array( 'method' => $method )
		);

		return $response;
	}

	/**
	 * The label and description of one of these events, or `[]` for another type.
	 *
	 * @return array{0?: string, 1?: string}
	 */
	public static function texts( ActionLogEvent $event ): array {
		$from = (string) ( $event->data['from'] ?? '' );
		$to   = (string) ( $event->data['to'] ?? '' );

		switch ( $event->type ) {
			case self::OPTION_CHANGED:
				/* translators: 1: setting name, 2: previous value, 3: new value. */
				return array( __( 'Setting changed', 'durabl' ), sprintf( __( 'The setting %1$s was changed from "%2$s" to "%3$s"', 'durabl' ), $event->subject, $from, $to ) );
			case self::NETWORK_OPTION_CHANGED:
				/* translators: 1: setting name, 2: previous value, 3: new value. */
				return array( __( 'Network setting changed', 'durabl' ), sprintf( __( 'The network setting %1$s was changed from "%2$s" to "%3$s"', 'durabl' ), $event->subject, $from, $to ) );
			case self::DURABL_SETTINGS_CHANGED:
				/* translators: 1: HTTP method, 2: Durabl API route. */
				return array( __( 'Durabl settings changed', 'durabl' ), sprintf( __( 'Saved through %1$s %2$s', 'durabl' ), (string) ( $event->data['method'] ?? '' ), $event->subject ) );
			case self::FIREWALL_CHANGED:
				/* translators: 1: HTTP method, 2: Durabl API route. */
				return array( __( 'Firewall changed', 'durabl' ), sprintf( __( 'Saved through %1$s %2$s', 'durabl' ), (string) ( $event->data['method'] ?? '' ), $event->subject ) );
			case self::LIVE_TRAFFIC_CLEARED:
				/* translators: %d: number of log entries deleted. */
				return array( __( 'Live Traffic log cleared', 'durabl' ), sprintf( __( '%d log entries were deleted', 'durabl' ), (int) ( $event->data['rows'] ?? 0 ) ) );
			case self::DURABL_SETTINGS_RESET:
				if ( empty( $event->data['complete'] ) ) {
					return array( __( 'Durabl settings reset', 'durabl' ), __( 'Durabl settings were reset to their defaults, except some that could not be reset', 'durabl' ) );
				}
				return array( __( 'Durabl settings reset', 'durabl' ), __( 'Durabl settings were reset to their defaults', 'durabl' ) );
			case self::FIREWALL_SWITCHED_OFF:
				return array( __( 'Firewall switched off', 'durabl' ), __( 'Every firewall layer was switched off with the WP-CLI command wp durabl firewall disable', 'durabl' ) );
			case self::FIREWALL_SWITCHED_ON:
				if ( ! empty( $event->data['disabled_in_config'] ) ) {
					/* translators: %s: name of the PHP constant. */
					return array( __( 'Firewall still switched off', 'durabl' ), sprintf( __( 'The WP-CLI command wp durabl firewall enable was run, but the firewall stays off while %s is set in wp-config.php', 'durabl' ), FirewallOverride::DISABLE_CONSTANT ) );
				}
				return array( __( 'Firewall switched on', 'durabl' ), __( 'The firewall was switched on again with the WP-CLI command wp durabl firewall enable', 'durabl' ) );
		}

		return array();
	}

	/**
	 * An option's old and new value as short text, email addresses masked.
	 *
	 * @param mixed $old_value
	 * @param mixed $value
	 * @return array{from: string, to: string}
	 */
	private static function change( $old_value, $value ): array {
		return array(
			'from' => self::text( $old_value ),
			'to'   => self::text( $value ),
		);
	}

	/**
	 * A value as the parameters of a request are kept: masked and cut.
	 *
	 * @param mixed $value
	 */
	private static function text( $value ): string {
		return ActionLogParams::mask( is_scalar( $value ) || null === $value ? (string) $value : (string) wp_json_encode( $value ) );
	}

	/**
	 * Record one event.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function add( string $category, string $type, string $subject, array $data ): void {
		if ( null !== self::$log ) {
			( self::$log )()->add( $category, $type, $subject, $data );
		}
	}
}
