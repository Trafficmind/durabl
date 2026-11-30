<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Model\ScanIssue;

defined( 'ABSPATH' ) || exit;

/**
 * The closed list of notification events: their groups, defaults, parameters and the
 * `data` fields each one carries.
 *
 * - **Closed.** An id outside this list is never stored, dispatched or put on the wire;
 *   the panel keeps the same list and answers 400 for another id.
 * - **The `data` contract is shared.** The fields {@see self::data_contract()} names are what
 *   the Trafficmind panel and the template author build the email from. Renaming or
 *   removing one needs the template author's agreement and a matching panel change; adding
 *   an optional one does not. Producers fill them from facts only: no secret, no markup, no
 *   finding detail.
 * - **Values live elsewhere.** What an administrator chose is {@see EventSettings}; this class
 *   holds only what is true of the event itself.
 */
final class EventCatalogue {

	public const GROUP_SCANNER  = 'scanner';
	public const GROUP_FIREWALL = 'firewall';
	public const GROUP_LOGIN    = 'login';
	public const GROUP_SITE     = 'site';
	public const GROUP_REPORTS  = 'reports';

	public const GROUPS = array(
		self::GROUP_SCANNER,
		self::GROUP_FIREWALL,
		self::GROUP_LOGIN,
		self::GROUP_SITE,
		self::GROUP_REPORTS,
	);

	public const SCAN_NEW_ISSUES         = 'scan.new_issues';
	public const SCAN_CORE_FILES         = 'scan.core_files';
	public const SCAN_FAILED             = 'scan.failed';
	public const SCAN_IP_BLOCKLISTED     = 'scan.ip_blocklisted';
	public const FIREWALL_DISABLED       = 'firewall.disabled';
	public const FIREWALL_ATTACK_LIMIT   = 'firewall.attack_threshold';
	public const FIREWALL_IP_BLOCKED     = 'firewall.ip_blocked';
	public const LOGIN_SIGN_IN           = 'login.sign_in';
	public const LOGIN_IP_LOCKED_OUT     = 'login.ip_locked_out';
	public const LOGIN_TWO_FACTOR        = 'login.two_factor_failed';
	public const LOGIN_PASSWORD_BREACH   = 'login.password_compromised';
	public const LOGIN_NEW_ADMIN         = 'login.new_admin';
	public const LOGIN_PASSWORD_RESET    = 'login.password_reset';
	public const SITE_SSL_EXPIRING       = 'site.ssl_expiring';
	public const SITE_BACKUP_FAILED      = 'site.backup_failed';
	public const SITE_PLUGIN_DEACTIVATED = 'site.plugin_deactivated';
	public const SITE_PLUGIN_UPDATED     = 'site.plugin_updated';
	public const REPORT_FIREWALL         = 'report.firewall';
	public const REPORT_TRAFFIC          = 'report.traffic';

	/**
	 * The hourly summary of batched events the alert limit held back. A service email: no switch, no
	 * group, never limited ({@see self::is_service_event()}).
	 */
	public const DIGEST_BATCHED = 'digest.batched';

	public const DEVICE_NEW = 'new';
	public const DEVICE_ANY = 'any';

	public const FREQUENCY_DAILY   = 'daily';
	public const FREQUENCY_WEEKLY  = 'weekly';
	public const FREQUENCY_MONTHLY = 'monthly';

	public const FREQUENCIES = array(
		self::FREQUENCY_DAILY,
		self::FREQUENCY_WEEKLY,
		self::FREQUENCY_MONTHLY,
	);

	public const SEVERITIES = array(
		ScanIssue::SEVERITY_LOW,
		ScanIssue::SEVERITY_MEDIUM,
		ScanIssue::SEVERITY_HIGH,
		ScanIssue::SEVERITY_CRITICAL,
	);

	public const ATTACKS_MIN = 1;
	public const ATTACKS_MAX = 100000;
	public const MINUTES_MIN = 1;
	public const MINUTES_MAX = 1440;

	/**
	 * Fields every event carries. The dispatcher fills them when a producer leaves them out,
	 * and the panel refuses a `site_url` whose host is not the installation's.
	 */
	public const COMMON_DATA = array(
		'site_name' => 'string: the network\'s site title, plain text',
		'site_url'  => 'string: the network home URL',
	);

	/** The installation states (spec "Site states", {@see SiteState}). */
	public const STATE_S1 = 's1';
	public const STATE_S2 = 's2';
	public const STATE_S3 = 's3';

	public const STATES = array( self::STATE_S1, self::STATE_S2, self::STATE_S3 );

	/**
	 * The loaded contract.
	 *
	 * @var array{events:array<string,array<string,mixed>>,service:array<string,array<string,mixed>>}|null
	 */
	private static $contract;

	/** @var bool|null Test override of {@see self::is_source_tree()}. */
	private static $source_tree;

	/** The consent an event needs ({@see \Durabl\Plugin\Service\ConsentService::AGREEMENT_SITE_REPUTATION}). */
	public const CONSENT_SITE_REPUTATION = 'site_reputation';

	/** The subscription feature an event needs in some states ({@see \Durabl\Plugin\Access\FeaturesState::AI_BOT_DETECTION}). */
	public const FEATURE_AI_BOT_DETECTION = 'ai_bot_detection';

	/**
	 * The loaded contract (`resources/notification/events.php`, generated from `contract/plugin-notification/`): the
	 * closed list of events in display order under `events`, the service emails under `service`.
	 *
	 * @return array{events:array<string,array<string,mixed>>,service:array<string,array<string,mixed>>}
	 */
	private static function contract(): array {
		if ( null === self::$contract ) {
			/** @var array{events:array<string,array<string,mixed>>,service:array<string,array<string,mixed>>} $loaded */
			$loaded         = require dirname( __DIR__, 3 ) . '/resources/notification/events.php';
			self::$contract = $loaded;
		}

		return self::$contract;
	}

	/**
	 * Every event of the contract, the service emails included.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function entries(): array {
		return self::contract()['events'] + self::contract()['service'];
	}

	/**
	 * The listed events (not the service emails), in display order.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function events(): array {
		return self::contract()['events'];
	}

	/**
	 * Every event id, in display order.
	 *
	 * @return string[]
	 */
	public static function ids(): array {
		return array_keys( self::events() );
	}

	public static function exists( string $id ): bool {
		return isset( self::events()[ $id ] );
	}

	/** An email the plugin sends about its own notifications, outside the page's switches. */
	public static function is_service_event( string $id ): bool {
		return self::DIGEST_BATCHED === $id;
	}

	/**
	 * Whether the event may be shown and sent: the contract marks it `released`, or this is the source tree.
	 *
	 * An event whose source, templates and checks are not all done is `"released": false` in
	 * `contract/plugin-notification/`. The development mode — the stand and the tests, a checkout
	 * that has not been through `release.sh` — shows and sends it; a build never does (D11).
	 */
	public static function is_released( string $id ): bool {
		return ! empty( self::entries()[ $id ]['released'] ) || self::is_source_tree();
	}

	/**
	 * Whether the code runs from the source tree. `release.sh` stamps `DURABL_PLUGIN_BUILD` in every build it makes, a
	 * release and a `dev` channel alike, and a tree that has not been through it keeps `source`.
	 */
	public static function is_source_tree(): bool {
		if ( null !== self::$source_tree ) {
			return self::$source_tree;
		}

		return ! defined( 'DURABL_PLUGIN_BUILD' ) || 'source' === DURABL_PLUGIN_BUILD;
	}

	/**
	 * Pretend to be a build (false) or the source tree (true). For tests; null restores the real answer.
	 */
	public static function use_source_tree_for_tests( ?bool $source_tree ): void {
		self::$source_tree = $source_tree;
	}

	/** Whether the alert limit never holds the event back. */
	public static function is_critical( string $id ): bool {
		return ! empty( self::events()[ $id ]['critical'] );
	}

	/**
	 * The installation states the event exists in.
	 *
	 * @return string[]
	 */
	public static function states( string $id ): array {
		return self::entries()[ $id ]['states'] ?? self::STATES;
	}

	/** The consent the event needs to be sent, or null. */
	public static function consent( string $id ): ?string {
		return self::events()[ $id ]['consent'] ?? null;
	}

	/**
	 * The subscription feature the event needs, and in which states, or null.
	 *
	 * @return array{feature:string,states:string[]}|null
	 */
	public static function subscription( string $id ): ?array {
		return self::events()[ $id ]['subscription'] ?? null;
	}

	/**
	 * Whether the event is about one blog's accounts or requests, so on a network it names the subsite (D14,
	 * {@see EventSubsite}): the sign-in events and an address ban. The rest are the network's.
	 */
	public static function names_subsite( string $id ): bool {
		return ! empty( self::entries()[ $id ]['names_subsite'] );
	}


	/** Whether the event goes into the hourly summary once its limit is spent. */
	public static function is_batched( string $id ): bool {
		return ! empty( self::events()[ $id ]['batch'] );
	}

	/**
	 * The event ids of one group.
	 *
	 * @return string[] In display order.
	 */
	public static function ids_in_group( string $group ): array {
		$ids = array();
		foreach ( self::events() as $id => $event ) {
			if ( $group === $event['group'] ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	public static function group_of( string $id ): string {
		return self::events()[ $id ]['group'] ?? '';
	}

	public static function default_enabled( string $id ): bool {
		return (bool) ( self::events()[ $id ]['enabled'] ?? false );
	}

	/**
	 * A group's master switch on a fresh install: every group starts on, Site included (the spec's defaults).
	 */
	public static function group_default_enabled( string $group ): bool {
		return self::is_group( $group );
	}

	/**
	 * The events that are sourced from the requests the local firewall pipeline sees. Where a domain
	 * is served through the Trafficmind edge that pipeline is not registered, and the panel — the only
	 * one that sees those requests — originates them (`Notifications/CLAUDE.md`). The settings screen
	 * says so next to these two.
	 *
	 * @return string[]
	 */
	public static function edge_evaluated_ids(): array {
		return array( self::FIREWALL_ATTACK_LIMIT, self::FIREWALL_IP_BLOCKED );
	}

	public static function evaluated_at_edge( string $id ): bool {
		return in_array( $id, self::edge_evaluated_ids(), true );
	}

	public static function is_group( string $group ): bool {
		return in_array( $group, self::GROUPS, true );
	}

	/**
	 * The parameters an event takes: name => `{type, default, …bounds}`.
	 *
	 * Types: `enum` (`options`), `int` (`min`, `max`), `role_list` (a list of role slugs),
	 * `enum` also for the device mode and the report frequency.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function param_schema( string $id ): array {
		return self::entries()[ $id ]['params'] ?? array();
	}

	/**
	 * The default of each parameter an event takes.
	 *
	 * @return array<string,mixed> Parameter name => default.
	 */
	public static function param_defaults( string $id ): array {
		$defaults = array();
		foreach ( self::param_schema( $id ) as $name => $schema ) {
			$defaults[ $name ] = $schema['default'];
		}

		return $defaults;
	}

	/**
	 * Reduce arbitrary input to the event's parameters: every declared one, valid, the
	 * default where the input is missing or invalid; anything undeclared dropped.
	 *
	 * @param mixed $params
	 * @return array<string,mixed>
	 */
	public static function normalize_params( string $id, $params ): array {
		$params     = is_array( $params ) ? $params : array();
		$normalized = array();

		foreach ( self::param_schema( $id ) as $name => $schema ) {
			$normalized[ $name ] = array_key_exists( $name, $params )
				? self::normalize_param( $schema, $params[ $name ] )
				: $schema['default'];
		}

		return $normalized;
	}

	/**
	 * Whether a value is acceptable for one parameter as sent (REST validation), as opposed to
	 * {@see self::normalize_params()}, which repairs.
	 *
	 * @param mixed $value
	 */
	public static function is_valid_param( string $id, string $name, $value ): bool {
		$schema = self::param_schema( $id )[ $name ] ?? null;
		if ( null === $schema ) {
			return false;
		}

		switch ( $schema['type'] ) {
			case 'enum':
				return is_string( $value ) && in_array( $value, $schema['options'], true );
			case 'int':
				if ( is_string( $value ) && ctype_digit( $value ) ) {
					$value = (int) $value;
				}
				return is_int( $value ) && $value >= $schema['min'] && $value <= $schema['max'];
			case 'role_list':
				if ( ! is_array( $value ) || count( $value ) > $schema['max'] || array() === $value ) {
					return false;
				}
				$known = self::known_roles();
				foreach ( $value as $role ) {
					if ( ! is_string( $role ) || '' === $role || ( array() !== $known && ! in_array( $role, $known, true ) ) ) {
						return false;
					}
				}
				return true;
		}

		return false;
	}

	/**
	 * Repair one parameter value against its schema.
	 *
	 * @param array<string,mixed> $schema
	 * @param mixed               $value
	 * @return mixed
	 */
	private static function normalize_param( array $schema, $value ) {
		switch ( $schema['type'] ) {
			case 'enum':
				return is_string( $value ) && in_array( $value, $schema['options'], true ) ? $value : $schema['default'];
			case 'int':
				if ( ! is_numeric( $value ) ) {
					return $schema['default'];
				}
				return max( $schema['min'], min( $schema['max'], (int) $value ) );
			case 'role_list':
				return self::normalize_roles( $value, $schema );
		}

		return $schema['default'];
	}

	/**
	 * Role slugs: unique, sanitized, limited to roles that exist where that can be told. An
	 * empty result falls back to the default, so a saved list never leaves the event with
	 * nobody to notify about.
	 *
	 * @param mixed               $value
	 * @param array<string,mixed> $schema
	 * @return string[]
	 */
	private static function normalize_roles( $value, array $schema ): array {
		if ( ! is_array( $value ) ) {
			return $schema['default'];
		}

		$known = self::known_roles();
		$roles = array();
		foreach ( $value as $role ) {
			// What sanitize_key() keeps, without needing WordPress for it.
			$role = (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $role ) );
			if ( '' !== $role && ( array() === $known || in_array( $role, $known, true ) ) ) {
				$roles[ $role ] = $role;
			}
		}

		$roles = array_slice( array_values( $roles ), 0, $schema['max'] );

		return array() === $roles ? $schema['default'] : $roles;
	}

	/**
	 * Role slugs of the site serving the request; empty when WordPress cannot say.
	 *
	 * @return string[]
	 */
	public static function known_roles(): array {
		if ( ! function_exists( 'wp_roles' ) ) {
			return array();
		}

		return array_map( 'strval', array_keys( wp_roles()->role_names ) );
	}

	/**
	 * The roles of the site serving the request as the settings screen offers them: slug and the
	 * translated name core shows for it. Empty when WordPress cannot say.
	 *
	 * @return array<int,array{id:string,label:string}>
	 */
	public static function role_options(): array {
		if ( ! function_exists( 'wp_roles' ) ) {
			return array();
		}

		$options = array();
		foreach ( wp_roles()->role_names as $slug => $name ) {
			$options[] = array(
				'id'    => (string) $slug,
				'label' => translate_user_role( (string) $name ),
			);
		}

		return $options;
	}

	/**
	 * The `data` fields of an event: name => what it is. The common fields and, for an event about one blog,
	 * the subsite ones are included. The types and bounds are the contract's JSON schema
	 * (`contract/plugin-notification/`), which the panel validates against; this is the list of names.
	 *
	 * @return array<string,string>
	 */
	public static function data_contract( string $id ): array {
		return self::entries()[ $id ]['data'] ?? array();
	}

	/**
	 * The byte limits of the event's free-text `data` strings, from the contract's `maxLength`: `field => limit`,
	 * `field => array( '*' => limit )` for a list of strings, `field => array( field => … )` for an object or each
	 * object of a list. Formats (URLs, timestamps) and enums are not in it.
	 *
	 * @return array<string,mixed>
	 */
	public static function cut_limits( string $id ): array {
		return self::entries()[ $id ]['cut'] ?? array();
	}

	/**
	 * The email subject and a one-line intro the generic template uses for an event that has
	 * no template of its own, as `array( subject, intro )`. `{{site_name}}` in the subject is
	 * replaced by the dispatcher's renderer.
	 *
	 * @return array{0:string,1:string}
	 */
	public static function texts( string $id ): array {
		switch ( $id ) {
			case self::SCAN_NEW_ISSUES:
				return array( __( 'Security scan found new issues', 'durabl' ), __( 'A security scan found issues at or above your severity threshold.', 'durabl' ) );
			case self::SCAN_CORE_FILES:
				return array( __( 'WordPress core files changed', 'durabl' ), __( 'Some WordPress core files differ from the official release.', 'durabl' ) );
			case self::SCAN_FAILED:
				return array( __( 'Security scan failed', 'durabl' ), __( 'A scheduled security scan failed or timed out.', 'durabl' ) );
			case self::SCAN_IP_BLOCKLISTED:
				return array( __( 'Server IP address blocklisted', 'durabl' ), __( 'The server IP address is listed on a spam or malware blocklist.', 'durabl' ) );
			case self::FIREWALL_DISABLED:
				return array( __( 'Firewall turned off', 'durabl' ), __( 'The firewall mode was changed to Off.', 'durabl' ) );
			case self::FIREWALL_ATTACK_LIMIT:
				return array( __( 'Attack threshold exceeded', 'durabl' ), __( 'Blocked attacks exceeded the threshold within the time window.', 'durabl' ) );
			case self::FIREWALL_IP_BLOCKED:
				return array( __( 'IP address blocked', 'durabl' ), __( 'A rate limiting rule blocked an IP address.', 'durabl' ) );
			case self::LOGIN_SIGN_IN:
				return array( __( 'User sign-in', 'durabl' ), __( 'A user with a monitored role signed in.', 'durabl' ) );
			case self::LOGIN_IP_LOCKED_OUT:
				return array( __( 'IP address locked out', 'durabl' ), __( 'An IP address reached the failed sign-in limit.', 'durabl' ) );
			case self::LOGIN_TWO_FACTOR:
				return array( __( 'Failed two-factor attempts', 'durabl' ), __( 'Sign-ins to an account were paused after repeated incorrect two-factor codes.', 'durabl' ) );
			case self::LOGIN_PASSWORD_BREACH:
				return array( __( 'Compromised password', 'durabl' ), __( 'A sign-in was blocked because the password was found in a data breach.', 'durabl' ) );
			case self::LOGIN_NEW_ADMIN:
				return array( __( 'New administrator', 'durabl' ), __( 'A user was created with, or granted, the Administrator role.', 'durabl' ) );
			case self::LOGIN_PASSWORD_RESET:
				return array( __( 'Password reset request', 'durabl' ), __( 'A password reset was requested for an existing account.', 'durabl' ) );
			case self::SITE_SSL_EXPIRING:
				return array( __( 'SSL certificate expiring', 'durabl' ), __( 'The SSL certificate expires soon.', 'durabl' ) );
			case self::SITE_BACKUP_FAILED:
				return array( __( 'Backup failed', 'durabl' ), __( 'A scheduled database backup failed.', 'durabl' ) );
			case self::SITE_PLUGIN_DEACTIVATED:
				return array( __( 'Durabl deactivated', 'durabl' ), __( 'The Durabl plugin was deactivated.', 'durabl' ) );
			case self::SITE_PLUGIN_UPDATED:
				return array( __( 'Durabl updated', 'durabl' ), __( 'Durabl was updated.', 'durabl' ) );
			case self::REPORT_FIREWALL:
				return array( __( 'Firewall report', 'durabl' ), __( 'Blocked requests, top rules and top IP addresses.', 'durabl' ) );
			case self::REPORT_TRAFFIC:
				return array( __( 'Traffic report', 'durabl' ), __( 'Requests, visitors and response codes.', 'durabl' ) );
			case self::DIGEST_BATCHED:
				return array( __( 'Alerts over the hourly limit', 'durabl' ), __( 'These alerts went over the hourly limit for their type, so they are sent together.', 'durabl' ) );
		}

		return array( '', '' );
	}
}
