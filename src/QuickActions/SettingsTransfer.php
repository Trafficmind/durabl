<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Export and import of the plugin's settings as one JSON document.
 *
 * Only the fields listed in `GROUPS` travel. Secrets (keys, tokens) and what is bound to
 * this site (hostnames, the relying party, IP lists, recipients, server paths) are never
 * exported; on import they are taken from this site, so the write a group needs is
 * complete. A document carries the parts it was asked for (`PARTS`): the settings
 * groups, WAF policy included; the blocking rules; the blocked addresses. The rules and
 * addresses sit in its `waf` object ({@see WafTransfer}), which an import only adds to.
 *
 * Every read and write goes through the plugin's own REST routes (`rest_do_request()`),
 * so an import is validated, authorised and has the same side effects as saving the
 * same screen. Each group is written on its own: one refused group does not stop the rest.
 *
 * @phpstan-import-type WafPlan from WafTransfer
 */
class SettingsTransfer {

	public const FORMAT  = 'durabl-settings';
	public const VERSION = 2;

	public const KEY_EXPORT = 'export_settings';
	public const KEY_IMPORT = 'import_settings';

	/** The largest document an import accepts, in bytes of JSON. */
	public const MAX_BYTES = 1048576;

	/** Failures an import's journal entry names; the rest are only counted. */
	private const JOURNAL_FAILED = 20;

	/** Characters of a journaled failure's text: a rule's name comes from the file. */
	private const JOURNAL_TEXT = 200;

	private const IMPORT_LOCK = 'settings_import';

	public const PART_BLOCKED_IPS = 'blocked_ips';
	public const PART_RULES       = 'rules';
	public const PART_SETTINGS    = 'settings';

	/** What a document can carry, in display order. */
	public const PARTS = array( self::PART_BLOCKED_IPS, self::PART_RULES, self::PART_SETTINGS );

	/** The `waf` sections each rule part is made of; `settings` is the groups below. */
	private const PART_SECTIONS = array(
		self::PART_BLOCKED_IPS => array( 'access_rules' ),
		self::PART_RULES       => array( 'custom_rules', 'rate_limits', WafTransfer::BLOCKED_CRAWLERS ),
	);

	/**
	 * Group => its route, the fields that travel, the fields taken from this site on
	 * import, fixed values sent beside them, whether it exists only on a network and
	 * whether it is part of the WAF.
	 */
	private const GROUPS = array(
		'login_limit'        => array(
			'path'   => '/login-limit',
			'fields' => array( 'enabled', 'max_attempts', 'max_resets', 'count_window_minutes', 'lockout_minutes', 'lock_invalid_usernames', 'blocked_usernames', 'mask_login_errors', 'prevent_user_enumeration', 'reserve_admin_username', 'disable_application_passwords', 'block_missing_headers', 'check_passwords_on_update', 'block_compromised_passwords', 'enforce_strong_passwords', 'block_message', 'always_show_login_security' ),
			// Sharing failed sign-ins and checking passwords at sign-in each send data
			// to the platform, so both are this site's decision.
			'keep'   => array( 'share_login_failures', 'check_compromised_on_login' ),
		),
		'login_methods'      => array(
			'path'   => '/login-security/settings',
			'fields' => array( 'passkeys_enabled', 'two_factor_enabled' ),
		),
		'passkeys'           => array(
			'path'   => '/login-security/settings/passkeys',
			'fields' => array( 'roles', 'sign_count_mode' ),
			'keep'   => array( 'rp_id_override', 'allowed_hostnames' ),
		),
		'two_factor'         => array(
			'path'   => '/login-security/settings/two-factor',
			'fields' => array( 'roles', 'remember_device', 'xmlrpc_requires_2fa' ),
		),
		'login_general'      => array(
			'path'   => '/login-security/settings/general',
			'fields' => array( 'grace_period_days', 'xmlrpc_auth_disabled', 'last_login_column', 'new_device_alert' ),
			'keep'   => array( 'allowlist' ),
		),
		'login_integrations' => array(
			'path'   => '/login-security/settings/integrations',
			'fields' => array( 'woocommerce', 'account_menus', 'stacked_layout', 'shortcodes' ),
		),
		'recaptcha'          => array(
			'path'   => '/login-security/settings/recaptcha',
			'fields' => array( 'threshold', 'test_mode' ),
			// The keys belong to this site's domain; a null secret keeps the stored one.
			'keep'   => array( 'enabled', 'site_key' ),
			'fixed'  => array(
				'secret_key'      => null,
				'key_check_token' => null,
			),
		),
		'live_traffic'       => array(
			'path'   => '/live-traffic-settings',
			'fields' => array( 'logging_mode', 'max_rows', 'max_age_days', 'anonymize_ip', 'exclude_personal_data', 'log_admin_requests', 'ignore_local_cron', 'ignore_publishers' ),
		),
		'scan_settings'      => array(
			'path'   => '/scanner/settings',
			'fields' => array( 'intent', 'schedule', 'performance', 'advanced' ),
		),
		'upload_validation'  => array(
			'path'   => '/scanner/upload-validation',
			'fields' => array( 'enabled' ),
		),
		'notifications'      => array(
			'path'   => '/notification-settings',
			'fields' => array( 'send_through_wordpress', 'allow_fallback', 'alert_limit', 'groups', 'events' ),
			'keep'   => array( 'recipients' ),
		),
		'subsite_access'     => array(
			'path'    => '/subsite-access',
			'fields'  => array( 'access' ),
			'network' => true,
		),
		'owasp'              => array(
			'path'   => '/owasp-settings',
			'fields' => array( 'mode', 'paranoia_level', 'anomaly_threshold' ),
			'waf'    => true,
		),
		'challenge'          => array(
			'path'   => '/challenge-settings',
			'fields' => array( 'enabled' ),
			'waf'    => true,
		),
	);

	/** @var ActionJournal */
	private $journal;

	/** @var RestRoutes */
	private $routes;

	/** @var WafTransfer */
	private $waf;

	public function __construct( ActionJournal $journal, RestRoutes $routes, WafTransfer $waf ) {
		$this->journal = $journal;
		$this->routes  = $routes;
		$this->waf     = $waf;
	}

	/**
	 * The document for the chosen parts of this site's settings. A group that cannot be
	 * read is left out and named in `skipped`. Allow rules never travel.
	 *
	 * @param string[] $parts Of {@see self::PARTS}.
	 * @return array<string, mixed>
	 */
	public function export( array $parts = self::PARTS ): array {
		$parts                      = self::parts( $parts );
		list( $settings, $skipped ) = in_array( self::PART_SETTINGS, $parts, true ) ? $this->read_groups( true ) : array( array(), array() );

		$document = array(
			'format'         => self::FORMAT,
			'version'        => self::VERSION,
			'plugin_version' => DURABL_PLUGIN_VERSION,
			'exported_at'    => gmdate( 'c' ),
			'parts'          => $parts,
			'settings'       => $settings,
		);

		$report   = array(
			'parts'  => $parts,
			'groups' => array_keys( $settings ),
		);
		$sections = self::sections( $parts );
		if ( array() !== $sections ) {
			$rules           = $this->waf->export( false, $sections );
			$document['waf'] = $rules['waf'];
			$skipped         = array_merge( $skipped, $rules['skipped'] );
			$report['rules'] = array_map( 'count', $rules['waf'] );
			if ( array() !== $rules['truncated'] ) {
				$report['truncated'] = $rules['truncated'];
			}
		}

		$this->journal->record(
			self::KEY_EXPORT,
			array() === $skipped && empty( $report['truncated'] ) ? ActionJournal::STATUS_SUCCESS : ActionJournal::STATUS_PARTIAL,
			$report + array( 'skipped' => $skipped )
		);

		return $document;
	}

	/**
	 * This site's settings as a file carries them, for the diagnostics report. Without
	 * the WAF: on a bound site its routes ask the panel, and building the report calls
	 * no remote service. Not journaled — the report's download is.
	 *
	 * @return array<string, mixed>
	 */
	public function snapshot(): array {
		return $this->read_groups( false )[0];
	}

	/**
	 * Every group's exportable fields, and the groups that could not be read.
	 *
	 * @return array{0: array<string, mixed>, 1: string[]}
	 */
	private function read_groups( bool $with_waf ): array {
		$settings = array();
		$skipped  = array();

		foreach ( $this->groups( $with_waf ) as $group => $spec ) {
			$current = $this->read( $spec );
			if ( is_wp_error( $current ) ) {
				$skipped[] = $group;
				continue;
			}
			$settings[ $group ] = $this->exportable( $group, $current );
		}

		return array( $settings, $skipped );
	}

	/**
	 * The known parts among `$parts`, in display order.
	 *
	 * @param string[] $parts
	 * @return string[]
	 */
	public static function parts( array $parts ): array {
		return array_values( array_intersect( self::PARTS, $parts ) );
	}

	/**
	 * The `waf` sections the parts are made of.
	 *
	 * @param string[] $parts
	 * @return string[]
	 */
	private static function sections( array $parts ): array {
		$sections = array();
		foreach ( $parts as $part ) {
			$sections = array_merge( $sections, self::PART_SECTIONS[ $part ] ?? array() );
		}

		return $sections;
	}

	/**
	 * What importing the chosen parts of the document would change, without changing anything.
	 *
	 * @param mixed    $document The uploaded document.
	 * @param string[] $parts    Of {@see self::PARTS}: the rest of the document is ignored.
	 * @return array{changes: array<int, array<string, mixed>>, skipped: array<int, array<string, string>>, exported_at: string, plugin_version: string}|\WP_Error
	 */
	public function preview( $document, array $parts = self::PARTS ) {
		$review = $this->review( $document, self::parts( $parts ) );
		if ( ! is_wp_error( $review ) ) {
			unset( $review['waf_plan'] );
		}

		return $review;
	}

	/**
	 * The preview, plus the WAF plan behind it (`waf_plan`, null without rules) so an
	 * import adds rules from the same reads instead of repeating them.
	 *
	 * @param mixed    $document The uploaded document.
	 * @param string[] $parts    The parts to read from it.
	 * @return array{changes: array<int, array{group: string, field: string, current: mixed, incoming: mixed}>, skipped: array<int, array<string, string>>, waf: array{sections: mixed, warnings: mixed}|null, waf_plan: WafPlan|null, exported_at: string, plugin_version: string}|\WP_Error
	 */
	private function review( $document, array $parts ) {
		$settings = $this->settings_of( $document );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}
		if ( ! in_array( self::PART_SETTINGS, $parts, true ) ) {
			$settings = array();
		}

		$waf = $this->waf_of( $document, self::sections( $parts ) );
		if ( array() === $settings && null === $waf ) {
			return ApiError::unprocessable( 'settings_import_nothing', __( 'This file holds none of the parts you chose to import', 'durabl' ) );
		}

		$changes = array();
		$skipped = array();
		$groups  = $this->groups();

		foreach ( $settings as $group => $values ) {
			if ( ! isset( self::GROUPS[ $group ] ) ) {
				$skipped[] = $this->skip( (string) $group, '', 'unknown' );
				continue;
			}
			if ( ! isset( $groups[ $group ] ) ) {
				$skipped[] = $this->skip( $group, '', 'not_applicable' );
				continue;
			}
			if ( ! is_array( $values ) ) {
				$skipped[] = $this->skip( $group, '', 'invalid' );
				continue;
			}

			$current = $this->read( $groups[ $group ] );
			if ( is_wp_error( $current ) ) {
				$skipped[] = $this->skip( $group, '', 'unreadable' );
				continue;
			}
			$current = $this->exportable( $group, $current );

			// The scanner's exclusion paths are this server's, like the rest of `keep`;
			// they sit inside `advanced`, so they are taken out of what a file brings.
			if ( 'scan_settings' === $group && is_array( $values['advanced'] ?? null ) && array_key_exists( 'exclude_patterns', $values['advanced'] ) ) {
				unset( $values['advanced']['exclude_patterns'] );
				$skipped[] = $this->skip( $group, 'advanced.exclude_patterns', 'not_applicable' );
			}

			foreach ( $values as $field => $incoming ) {
				if ( ! array_key_exists( $field, $current ) ) {
					$skipped[] = $this->skip( $group, (string) $field, 'unknown' );
					continue;
				}
				if ( ! $this->same( $current[ $field ], $incoming ) ) {
					$changes[] = array(
						'group'    => $group,
						'field'    => $field,
						'current'  => $current[ $field ],
						'incoming' => $incoming,
					);
				}
			}
		}

		$plan = null;
		if ( null !== $waf ) {
			$plan    = $this->waf->plan( $waf );
			$skipped = array_merge( $skipped, $plan['skipped'] );
			$waf     = array(
				'sections' => $plan['sections'],
				'warnings' => $plan['warnings'],
			);
		}

		return array(
			'changes'        => $changes,
			'skipped'        => $skipped,
			'waf'            => $waf,
			'waf_plan'       => $plan,
			'exported_at'    => (string) ( $document['exported_at'] ?? '' ),
			'plugin_version' => (string) ( $document['plugin_version'] ?? '' ),
		);
	}

	/**
	 * Apply the chosen parts of the document, one group per write, and record the run.
	 *
	 * @param mixed    $document The uploaded document.
	 * @param string[] $parts    Of {@see self::PARTS}: the rest of the document is ignored.
	 * @return array{applied: string[], failed: array<int, array<string, string>>, changes: int, skipped: array<int, array<string, string>>}|\WP_Error
	 */
	public function import( $document, array $parts = self::PARTS ) {
		$started = microtime( true );
		$parts   = self::parts( $parts );
		$run     = function () use ( $document, $parts, $started ) {
			return $this->apply( $document, $parts, $started );
		};

		// Two imports at once would each plan from the same reads and add every rule twice.
		$result = NamedLock::with_network( self::IMPORT_LOCK, 0, $run );
		if ( null === $result ) {
			if ( NamedLock::held_network( self::IMPORT_LOCK ) ) {
				return ApiError::precondition( 'settings_import_running', __( 'Another settings import is running. Try again when it has finished.', 'durabl' ) );
			}
			// A database without advisory locks refuses every lock and nobody holds this one.
			$result = $run();
		}

		return $result;
	}

	/**
	 * {@see self::import()} under its lock.
	 *
	 * @param mixed    $document The uploaded document.
	 * @param string[] $parts    The parts to apply.
	 * @return array{applied: string[], failed: array<int, array<string, string>>, changes: int, skipped: array<int, array<string, string>>}|\WP_Error
	 */
	private function apply( $document, array $parts, float $started ) {
		$preview = $this->review( $document, $parts );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		$by_group = array();
		foreach ( $preview['changes'] as $change ) {
			$by_group[ $change['group'] ][ $change['field'] ] = $change['incoming'];
		}

		$applied = array();
		$failed  = array();
		$groups  = $this->groups();

		// A section that could not be read was not imported: that is a failure of this
		// run, not an entry the file had no use for.
		foreach ( $preview['skipped'] as $skip ) {
			if ( 'unreadable' === $skip['reason'] ) {
				$failed[] = array(
					'group'   => $skip['group'],
					'error'   => 'unreadable',
					'message' => __( 'This site could not read its current state, so nothing in this section was imported. Try again.', 'durabl' ),
				);
			}
		}

		foreach ( $by_group as $group => $incoming ) {
			$spec    = $groups[ $group ];
			$current = $this->read( $spec );
			$result  = is_wp_error( $current )
				? $current
				: $this->write( $spec, $this->payload( $group, $spec, $current, $incoming ) );

			if ( is_wp_error( $result ) ) {
				$failed[] = array(
					'group'   => $group,
					'error'   => (string) $result->get_error_code(),
					'message' => $result->get_error_message(),
				);
				continue;
			}
			$applied[] = $group;
		}

		$rules = array(
			'added'     => array(),
			'remaining' => 0,
		);
		if ( null !== $preview['waf_plan'] ) {
			$result  = $this->waf->import( $preview['waf_plan'], $started );
			$failed  = array_merge( $failed, $result['failed'] );
			$rules   = array(
				'added'     => $result['added'],
				'remaining' => $result['remaining'],
			);
			$applied = array_merge( $applied, array_keys( $result['added'] ) );
		}

		if ( array() === $failed && 0 === $rules['remaining'] ) {
			$status = ActionJournal::STATUS_SUCCESS;
		} elseif ( array() === $applied && array() !== $failed ) {
			$status = ActionJournal::STATUS_FAILED;
		} else {
			$status = ActionJournal::STATUS_PARTIAL;
		}

		$report = array(
			'parts'   => $parts,
			'applied' => $applied,
			'failed'  => $failed,
			'changes' => count( $preview['changes'] ),
			'rules'   => $rules,
			'skipped' => $preview['skipped'],
		);

		// The skipped and failed entries are named in the answer only: a file can carry more
		// than the journal's report column holds, and an entry that does not fit is lost whole.
		$this->journal->record(
			self::KEY_IMPORT,
			$status,
			array(
				'skipped'  => count( $preview['skipped'] ),
				'failed'   => array_map( array( $this, 'journal_failure' ), array_slice( $failed, 0, self::JOURNAL_FAILED ) ),
				'failures' => count( $failed ),
			) + $report
		);

		return $report;
	}

	/**
	 * A failure as the journal keeps it, its texts cut to a fixed length.
	 *
	 * @param array<string, string> $failure
	 * @return array<string, string>
	 */
	private function journal_failure( array $failure ): array {
		return array_map(
			static function ( $text ) {
				return mb_substr( (string) $text, 0, self::JOURNAL_TEXT );
			},
			$failure
		);
	}

	/**
	 * The groups this installation has.
	 *
	 * @return array<key-of<self::GROUPS>, array<string, mixed>>
	 */
	private function groups( bool $with_waf = true ): array {
		$network = Scope::network_installation();

		return array_filter(
			self::GROUPS,
			static function ( array $spec ) use ( $network, $with_waf ): bool {
				return ( $network || empty( $spec['network'] ) ) && ( $with_waf || empty( $spec['waf'] ) );
			}
		);
	}

	/**
	 * The `settings` object of a document, or why the document is refused.
	 *
	 * @param mixed $document The uploaded document.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function settings_of( $document ) {
		if ( ! is_array( $document ) || self::FORMAT !== ( $document['format'] ?? '' ) || ! isset( $document['settings'] ) || ! is_array( $document['settings'] ) ) {
			return ApiError::validation( 'settings_import_invalid', __( 'This is not a Durabl settings file', 'durabl' ) );
		}
		// A version is a whole number; anything else is not a file this format wrote.
		if ( isset( $document['version'] ) && ! is_int( $document['version'] ) ) {
			return ApiError::validation( 'settings_import_invalid', __( 'This is not a Durabl settings file', 'durabl' ) );
		}
		if ( (int) ( $document['version'] ?? 0 ) > self::VERSION ) {
			return ApiError::unprocessable( 'settings_import_newer', __( 'This settings file was made by a newer version of Durabl. Update the plugin first.', 'durabl' ) );
		}
		if ( strlen( (string) wp_json_encode( $document ) ) > self::MAX_BYTES ) {
			return ApiError::too_large( 'settings_import_too_large', __( 'This settings file is too large', 'durabl' ) );
		}

		return $document['settings'];
	}

	/**
	 * The document's `waf` object narrowed to `$sections`, or null when it holds none of
	 * them. A section this build does not know stays, so the preview names it as unknown.
	 *
	 * @param array<string, mixed> $document A document {@see self::settings_of()} accepted.
	 * @param string[]             $sections
	 * @return array<string, mixed>|null
	 */
	private function waf_of( array $document, array $sections ): ?array {
		if ( array() === $sections || ! isset( $document['waf'] ) || ! is_array( $document['waf'] ) ) {
			return null;
		}

		$known  = self::sections( self::PARTS );
		$chosen = array();
		$found  = false;
		foreach ( $document['waf'] as $section => $items ) {
			if ( in_array( $section, $sections, true ) ) {
				$chosen[ $section ] = $items;
				$found              = true;
			} elseif ( ! in_array( $section, $known, true ) ) {
				$chosen[ $section ] = $items;
			}
		}

		return $found ? $chosen : null;
	}

	/**
	 * A group's exported fields from a route's answer, in the shape its write takes.
	 *
	 * @param key-of<self::GROUPS> $group   The group.
	 * @param array<string, mixed> $current The route's answer.
	 * @return array<string, mixed>
	 */
	private function exportable( string $group, array $current ): array {
		if ( 'scan_settings' === $group ) {
			$current['intent'] = array();
			foreach ( (array) ( $current['general'] ?? array() ) as $id => $row ) {
				$current['intent'][ $id ] = (bool) ( $row['intent'] ?? $row['enabled'] ?? false );
			}
			// Paths of this server.
			unset( $current['advanced']['exclude_patterns'] );
		}

		if ( isset( $current['roles'] ) && is_array( $current['roles'] ) && array_key_exists( 0, $current['roles'] ) ) {
			$current['roles'] = $this->role_map( $current['roles'] );
		}

		return array_intersect_key( $current, array_flip( self::GROUPS[ $group ]['fields'] ) );
	}

	/**
	 * The complete write for a group: this site's values, the imported ones over them.
	 *
	 * @param array<string, mixed> $spec     The group's definition.
	 * @param array<string, mixed> $current  The route's answer.
	 * @param array<string, mixed> $incoming The imported fields that differ.
	 * @return array<string, mixed>
	 */
	private function payload( string $group, array $spec, array $current, array $incoming ): array {
		if ( 'scan_settings' === $group ) {
			$payload = array_intersect_key( $incoming, array_flip( $spec['fields'] ) );
			if ( isset( $payload['advanced'] ) ) {
				$payload['advanced'] = array_merge( (array) ( $current['advanced'] ?? array() ), (array) $payload['advanced'] );
			}
			if ( isset( $payload['intent'] ) ) {
				$payload['general'] = $payload['intent'];
			}
			return $payload;
		}

		$own = array_intersect_key( $current, array_flip( array_merge( $spec['fields'], $spec['keep'] ?? array() ) ) );
		if ( isset( $own['roles'] ) && is_array( $own['roles'] ) && array_key_exists( 0, $own['roles'] ) ) {
			$own['roles'] = $this->role_map( $own['roles'] );
		}

		return array_merge( $own, $incoming, $spec['fixed'] ?? array() );
	}

	/**
	 * Role rows as the write takes them: role => policy.
	 *
	 * @param array<int, mixed> $rows The read's rows.
	 * @return array<string, string>
	 */
	private function role_map( array $rows ): array {
		$map = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['role'], $row['policy'] ) ) {
				$map[ (string) $row['role'] ] = (string) $row['policy'];
			}
		}
		ksort( $map );

		return $map;
	}

	/**
	 * A group's current state, read through its route.
	 *
	 * @param array<string, mixed> $spec The group's definition.
	 * @return array<string, mixed>|\WP_Error
	 */
	protected function read( array $spec ) {
		return $this->routes->call( 'GET', $spec['path'] );
	}

	/**
	 * Save a group through its route.
	 *
	 * @param array<string, mixed> $spec    The group's definition.
	 * @param array<string, mixed> $payload The complete write.
	 * @return array<string, mixed>|\WP_Error
	 */
	protected function write( array $spec, array $payload ) {
		return $this->routes->call( 'PUT', $spec['path'], $payload );
	}

	/**
	 * Whether two values are the same setting, keys order aside.
	 *
	 * @param mixed $a One value.
	 * @param mixed $b The other.
	 */
	private function same( $a, $b ): bool {
		return wp_json_encode( $this->canonical( $a ) ) === wp_json_encode( $this->canonical( $b ) );
	}

	/**
	 * A value with every associative array sorted by key.
	 *
	 * @param mixed $value The value.
	 * @return mixed
	 */
	private function canonical( $value ) {
		// A browser sends a whole float back as an integer: `1.0` and `1` are one setting.
		if ( is_int( $value ) || is_float( $value ) ) {
			return (float) $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$value = array_map( array( $this, 'canonical' ), $value );
		if ( array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			ksort( $value );
		}

		return $value;
	}

	/**
	 * One skipped entry.
	 *
	 * @return array<string, string>
	 */
	private function skip( string $group, string $field, string $reason ): array {
		return array(
			'group'  => $group,
			'field'  => $field,
			'reason' => $reason,
		);
	}
}
