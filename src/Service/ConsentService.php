<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

class ConsentService {

	/**
	 * **Network-scoped** ({@see NetworkOptions}): legal consent is given by the
	 * account that owns the installation, not separately by each blog — and the
	 * data it unlocks (GeoIP/ASN databases, log sharing) is installation-wide.
	 * A grant or revocation on any blog therefore fires
	 * {@see self::CONSENT_GRANTED_HOOK} / {@see self::CONSENT_REVOKED_HOOK} once,
	 * network-wide; the listeners ({@see \Durabl\Plugin\Installer\GeoIpDatabaseInstaller},
	 * {@see \Durabl\Plugin\Installer\AsnDatabaseInstaller},
	 * {@see \Durabl\Plugin\Installer\IpBlacklistInstaller}) only book/clear a
	 * download job against the shared filesystem and drop network-wide tables, so
	 * none assumes a per-blog scope.
	 */
	public const OPTION_CONSENTS      = DURABL_PREFIX . 'consents';
	public const CONSENT_GRANTED_HOOK = DURABL_PREFIX . 'consent_granted';
	public const CONSENT_REVOKED_HOOK = DURABL_PREFIX . 'consent_revoked';

	public const AGREEMENT_FILE_AUDIT  = 'file_audit';
	public const AGREEMENT_GEO_IP      = 'geo_ip';
	public const AGREEMENT_LOG_SHARING = 'log_sharing';
	/**
	 * The vulnerability lookup's manifest — core/PHP versions plus every
	 * installed plugin and theme slug and version. The one scan payload that
	 * describes the site's **installed software** rather than the service being
	 * consumed, and the daily scan is on by default, so without a grant it left
	 * a freshly activated site before its owner had registered anything: the
	 * case guideline 7's SaaS exception ("installing, activating, *registering*,
	 * and configuring") does not cover. Read by
	 * {@see \Durabl\Plugin\Scanner\Checks\KnownVulnerabilitiesCheck}.
	 *
	 * Unlike the other three this gate is **not** about credentials or a
	 * subscription — the check is meant to work on an unconnected site once the
	 * grant exists, so nothing here may start asking for a token.
	 *
	 * It also covers the official-checksum lookups on a site **without an account**
	 * (component slug and version, and the restricted key for a vendor plugin's
	 * release): {@see \Durabl\Plugin\Scanner\FileHash\ChecksumsFetcher} asks the
	 * platform only while the site is connected or this consent is granted, and
	 * otherwise uses WordPress.org alone.
	 */
	public const AGREEMENT_VULNERABILITY_SCAN = 'vulnerability_scan';

	/**
	 * The visitor data-collection consent: whether visitors' browsers measure and
	 * report page-load timing / Core Web Vitals (the RUM beacon and `metric_logs`).
	 * The summarised visit counts in the `traffic_*` aggregates are kept either way.
	 *
	 * A consent by product decision, and it is listed here so it carries the same
	 * trail, the same transition hook and the same default-off as the other four —
	 * but it is the one whose **value does not live in this option**. It stays in
	 * {@see WebAnalyticsService::OPTION_METRIC_STATUS}, for two reasons neither of
	 * the others has: {@see \Durabl\Plugin\Service\MetricLogService::collection_active()}
	 * reads it on every front-end request of every blog, and once a zone is bound the
	 * panel owns the answer and this row is a mirror of it. So this class owns the
	 * *record* — granted_at / granted_by / source — while {@see WebAnalyticsService}
	 * owns the flag and reports every change here ({@see self::record()}).
	 */
	public const AGREEMENT_METRIC_STATUS = 'metric_status';

	/**
	 * The IP reputation layer: downloading the IP blacklist snapshot pair and sending
	 * a visitor's IP address for confirmation when the local snapshot lists it as a
	 * candidate. Default off, and **not** implied by an account connection: the
	 * download, the confirmation and the enforcement of the block rows the layer
	 * wrote all stop while it is withdrawn. Read by
	 * {@see \Durabl\Plugin\Waf\IpBlacklist\IpBlacklistFirewall::is_enabled()},
	 * {@see \Durabl\Plugin\Waf\IpBlacklist\IpBlacklistFirewall::enforces_generated_rules()}
	 * and {@see \Durabl\Plugin\Installer\IpBlacklistInstaller}.
	 */
	public const AGREEMENT_IP_BLACKLIST = 'ip_blacklist';

	/**
	 * The scanner's domain reputation and spam checks: the site's address and the
	 * server's outbound IP address looked up on spam, malware and abuse blacklists.
	 * Read by
	 * {@see \Durabl\Plugin\Scanner\Checks\SpamvertisingCheck} and
	 * {@see \Durabl\Plugin\Scanner\Checks\SpamCheck}.
	 */
	public const AGREEMENT_SITE_REPUTATION = 'site_reputation';

	/**
	 * The automatic proxy-detection round trip, which sends this site's callback
	 * address and a one-time nonce. Gates the scanner and the resolver's booking;
	 * an administrator's explicit
	 * detection request needs no consent. Read by
	 * {@see DetectProxyService::run_detection()} and
	 * {@see \Durabl\Plugin\Tools\Ip\IpResolver}.
	 */
	public const AGREEMENT_PROXY_DETECTION = 'proxy_detection';

	/**
	 * The breached-password lookup on a site **without an account**: the first five
	 * characters of a password's SHA-1 hash, sent with the installation's restricted
	 * key, which the lookup registers on first need. A connected site is covered by its
	 * account and never reads this consent, so connecting does not clear it and a
	 * disconnect finds the previous answer in place. Read by
	 * {@see CompromisedPasswordService} and
	 * {@see \Durabl\Plugin\LoginSecurity\CompromisedPasswordSignInGuard}.
	 */
	public const AGREEMENT_BREACHED_PASSWORDS = 'breached_passwords';

	/**
	 * The response-time measurement on a site **without an account**: the site's
	 * hostname and the busiest visitor countries, sent with the installation's
	 * restricted key, which the read registers on first need, after the host
	 * challenge. A connected site is covered by its account and never reads this
	 * consent; connecting does not clear it. Read by {@see SiteLatencyService}.
	 */
	public const AGREEMENT_SITE_LATENCY = 'site_latency';

	/**
	 * Every consent the installation holds — what {@see self::get()} discloses and
	 * what carries a trail.
	 */
	public const AGREEMENTS = array(
		self::AGREEMENT_FILE_AUDIT,
		self::AGREEMENT_GEO_IP,
		self::AGREEMENT_LOG_SHARING,
		self::AGREEMENT_VULNERABILITY_SCAN,
		self::AGREEMENT_METRIC_STATUS,
		self::AGREEMENT_IP_BLACKLIST,
		self::AGREEMENT_SITE_REPUTATION,
		self::AGREEMENT_PROXY_DETECTION,
		self::AGREEMENT_BREACHED_PASSWORDS,
		self::AGREEMENT_SITE_LATENCY,
	);

	/**
	 * The subset {@see self::set()} — and therefore `PUT /consent/{agreement}` — accepts.
	 *
	 * {@see self::AGREEMENT_METRIC_STATUS} is deliberately absent: its value is the
	 * panel's from the moment a zone is bound, so a write has to go upstream and be
	 * mirrored from what the panel stored, which is `PUT /analytics/web/metric-status`'s
	 * job. A second write path here would store a local answer the edge never agreed to.
	 */
	public const WRITABLE_AGREEMENTS = array(
		self::AGREEMENT_FILE_AUDIT,
		self::AGREEMENT_GEO_IP,
		self::AGREEMENT_LOG_SHARING,
		self::AGREEMENT_VULNERABILITY_SCAN,
		self::AGREEMENT_IP_BLACKLIST,
		self::AGREEMENT_SITE_REPUTATION,
		self::AGREEMENT_PROXY_DETECTION,
		self::AGREEMENT_BREACHED_PASSWORDS,
		self::AGREEMENT_SITE_LATENCY,
	);

	/** Trail sources: the administrator on one of the consent screens (Privacy and data, Visitor Sessions, Getting started), or the panel's own answer. */
	public const SOURCE_USER  = 'user';
	public const SOURCE_PANEL = 'panel';

	/**
	 * Every consent with its record.
	 *
	 * @return array<string, array{granted: bool, granted_at: string|null, granted_by: int|null, source: string|null}>
	 */
	public function get(): array {
		return self::normalize( NetworkOptions::get( self::OPTION_CONSENTS, array() ) );
	}

	/**
	 * Grant or revoke one writable consent and answer every consent.
	 *
	 * @return array<string, array{granted: bool, granted_at: string|null, granted_by: int|null, source: string|null}>
	 */
	public function set( string $agreement, bool $granted ): array {
		if ( ! in_array( $agreement, self::WRITABLE_AGREEMENTS, true ) ) {
			return $this->get();
		}

		self::record( $agreement, $granted, self::SOURCE_USER, self::granted( $agreement ) );

		return $this->get();
	}

	/**
	 * Write one consent's record and fire the transition hook.
	 *
	 * The single writer behind both kinds of consent. For the ones this class also
	 * stores, {@see self::set()} calls it after nothing else has happened. For
	 * {@see self::AGREEMENT_METRIC_STATUS} the value has already been written to its
	 * own option by {@see WebAnalyticsService::store_metric_status()}, which is why
	 * `$was_granted` is the caller's to supply: it is the only one that can read the
	 * previous value before overwriting it, and the hook must fire *after* the value
	 * is in place so a listener reading the consent sees the new answer.
	 *
	 * `$source` is what makes the mirror auditable: the panel's own answer — a value
	 * changed in the panel and picked up by the hourly heartbeat, an unattended read —
	 * lands with no user behind it, and recording it as an administrator's act would
	 * be a false trail. Nothing is written when the value did not change, so a
	 * heartbeat that agrees with the mirror leaves the record it found.
	 */
	public static function record( string $agreement, bool $granted, string $source, bool $was_granted ): void {
		if ( ! in_array( $agreement, self::AGREEMENTS, true ) || $granted === $was_granted ) {
			return;
		}

		// `normalize()` is the read shape: it answers with a `granted` for every
		// agreement, the mirrored one included, resolved from the option that owns it.
		// That key must not travel into the stored array — see self::entry().
		$consents = self::normalize( NetworkOptions::get( self::OPTION_CONSENTS, array() ) );
		unset( $consents[ self::AGREEMENT_METRIC_STATUS ]['granted'] );

		$consents[ $agreement ] = self::entry( $agreement, $granted, $source );

		// Autoloaded: the consent gates are read on request paths (log shipping, the
		// GeoIP/ASN lookups the WAF and request recorder use).
		NetworkOptions::update( self::OPTION_CONSENTS, $consents, true );

		// Transitions only — a repeated write of the same state fires nothing.
		if ( $granted ) {
			do_action( self::CONSENT_GRANTED_HOOK, $agreement ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		} else {
			do_action( self::CONSENT_REVOKED_HOOK, $agreement ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}
	}

	/**
	 * One stored record. The mirrored consent keeps no `granted` of its own — the flag
	 * is {@see WebAnalyticsService::OPTION_METRIC_STATUS} and a copy here would be a
	 * second answer to the same question, free to disagree with the one the request
	 * path and the panel read.
	 *
	 * @return array<string,mixed>
	 */
	private static function entry( string $agreement, bool $granted, string $source ): array {
		$entry = array(
			'granted_at' => gmdate( 'c' ),
			// The panel's own answer has no user behind it — the heartbeat is unattended,
			// and stamping the administrator who happened to be logged in would invent one.
			'granted_by' => self::SOURCE_PANEL === $source
				? null
				: ( function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 ),
			'source'     => $source,
		);

		if ( self::AGREEMENT_METRIC_STATUS !== $agreement ) {
			$entry['granted'] = $granted;
		}

		return $entry;
	}

	public static function granted( string $agreement ): bool {
		if ( ! in_array( $agreement, self::AGREEMENTS, true ) ) {
			return false;
		}

		if ( self::AGREEMENT_METRIC_STATUS === $agreement ) {
			return self::metric_status_granted();
		}

		$consents = self::normalize( NetworkOptions::get( self::OPTION_CONSENTS, array() ) );
		return $consents[ $agreement ]['granted'];
	}

	/**
	 * The mirrored consent's value, read where it lives — one option, network-scoped,
	 * default off, and the same row {@see \Durabl\Plugin\Service\MetricLogService::collection_active()}
	 * reads on the request path.
	 */
	private static function metric_status_granted(): bool {
		return (bool) NetworkOptions::get( WebAnalyticsService::OPTION_METRIC_STATUS, false );
	}

	public static function create_defaults(): void {
		// Create-only, and un-primes before deciding — activation runs the network
		// copy-up first, so this request arrives holding a primed snapshot.
		NetworkOptions::claim( self::OPTION_CONSENTS, self::defaults(), true );
	}

	/**
	 * Every consent in the read shape, whatever the stored value holds.
	 *
	 * @param mixed $raw
	 * @return array<string, array{granted: bool, granted_at: string|null, granted_by: int|null, source: string|null}>
	 */
	private static function normalize( $raw ): array {
		$raw        = is_array( $raw ) ? $raw : array();
		$normalized = array();

		foreach ( self::AGREEMENTS as $agreement ) {
			$item = isset( $raw[ $agreement ] ) && is_array( $raw[ $agreement ] )
				? $raw[ $agreement ]
				: array();

			$normalized[ $agreement ] = array(
				// The mirrored consent's answer comes from its own option, never from
				// whatever this row happens to hold.
				'granted'    => self::AGREEMENT_METRIC_STATUS === $agreement
					? self::metric_status_granted()
					: ! empty( $item['granted'] ),
				'granted_at' => isset( $item['granted_at'] ) && is_string( $item['granted_at'] )
					? $item['granted_at']
					: null,
				'granted_by' => isset( $item['granted_by'] )
					? (int) $item['granted_by']
					: null,
				'source'     => isset( $item['source'] ) && is_string( $item['source'] )
					? $item['source']
					: null,
			);
		}

		return $normalized;
	}

	/**
	 * The stored value before any consent was answered.
	 *
	 * @return array<string, array{granted?: bool, granted_at: null, granted_by: null, source: null}>
	 */
	private static function defaults(): array {
		$defaults = array();
		foreach ( self::AGREEMENTS as $agreement ) {
			$defaults[ $agreement ] = array(
				'granted'    => false,
				'granted_at' => null,
				'granted_by' => null,
				'source'     => null,
			);

			// No stored value for the mirrored consent — see self::entry().
			if ( self::AGREEMENT_METRIC_STATUS === $agreement ) {
				unset( $defaults[ $agreement ]['granted'] );
			}
		}
		return $defaults;
	}
}
