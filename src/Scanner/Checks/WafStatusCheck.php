<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Service\FirewallStatusService;
use Durabl\Plugin\Service\OWASPSettingsService;
use Durabl\Plugin\Service\WafEnforcementService;
use Durabl\Plugin\Tools\Sentences;
use Durabl\Plugin\Waf\FirewallOverride;

defined( 'ABSPATH' ) || exit;

/**
 * Reports on the overall protection posture of the WAF.
 *
 * Durabl has no single "WAF on/off" switch — protection is spread across
 * several independent layers, most of them rule-driven. So rather than flagging
 * any one layer being off (e.g. OWASP defaults to "off" on a fresh install,
 * which would nag every new site), this check looks at the aggregate:
 *
 *  - HIGH   — the emergency switch ({@see FirewallOverride}) keeps every local
 *             layer from running, whatever each one is set to. Behind the edge it
 *             takes only the missing header check off this server, so it raises
 *             nothing there.
 *  - HIGH   — every inspecting/limiting layer is inert at once: OWASP "off",
 *             Under Attack Mode off, and zero active Access / Custom /
 *             Rate-limit rules. The site is effectively unprotected.
 *  - MEDIUM — OWASP is in "log" mode: attacks are recorded but never blocked.
 *
 * IP blacklist readiness is surfaced in the finding's `data` for transparency
 * but deliberately stays OUT of the HIGH gate: it blocks only known-bad listed
 * IPs, not the general request inspection/limiting this finding is about, so a
 * running blacklist must not silence the "site unprotected" warning. It is the
 * layer's own gate ({@see \Durabl\Plugin\Waf\IpBlacklist\IpBlacklistFirewall::is_enabled()},
 * a connected installation) with a snapshot on disk, never re-derived here.
 *
 * Readiness signals come from {@see FirewallStatusService::readiness()} — the
 * shared source of truth with the dashboard protection score, in both postures.
 *
 * While the edge carries the whole network's protection (`edge_protected`, i.e.
 * {@see \Durabl\Plugin\Service\LocalPipelineSites} counts zero) the local
 * layers are not registered, so their being inert is not a posture and no local
 * verdict is raised. What is checked instead is the edge's own OWASP mode
 * (`edge_owasp_mode`, the very value the dashboard scores there): anything but
 * "block" is the MEDIUM finding, and its remedy is the WAF page, whose switch sets
 * the edge's mode in that state. A mode the panel has not answered for is no
 * verdict and raises nothing — a failed platform call is not a fact about the site.
 * The edge's rule tables are the panel's and are not counted, so there is no HIGH
 * "every layer inert" verdict at the edge. One blog left behind keeps the local
 * finding. While a zone is bound but
 * the local set still enforces (`configured: remote`), the WAF page edits the
 * panel's set, which cannot change this verdict — so the remediation points at
 * finishing the domain setup rather than at the WAF page.
 *
 * Gated by the OPTION_WAF_STATUS general option (resolved by CheckRegistry);
 * no internal option guard is needed because the registry only runs this
 * check when that option is enabled.
 *
 * Once per installation, never per site: every input is the network's — the OWASP
 * mode and Under Attack Mode are network options, and the access/custom/rate-limit
 * rule tables carry no `blog_id` (Migration0010) — so a site walk would only repeat
 * the same verdict once per blog.
 */
class WafStatusCheck extends AbstractCheck {

	/** @var FirewallStatusService */
	private $firewall_status;

	public function __construct( FirewallStatusService $firewall_status ) {
		$this->firewall_status = $firewall_status;
	}

	public function id(): string {
		return ScanSettings::CHECK_WAF_STATUS;
	}

	public function label(): string {
		return __( 'Checking firewall protection status', 'durabl' );
	}

	/**
	 * Runs the check.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		return $this->complete( $this->inspect() );
	}

	/**
	 * The posture of the installation's one firewall.
	 *
	 * @return CheckFinding[]
	 */
	private function inspect(): array {
		$readiness = $this->firewall_status->readiness();

		if ( $readiness['edge_protected'] ) {
			return $this->inspect_edge( $readiness );
		}

		if ( null !== $readiness['firewall_disabled_by'] ) {
			return array(
				$this->high(
					CheckFinding::TYPE_WAF_STATUS,
					__( 'The firewall is switched off', 'durabl' ),
					Sentences::join(
						__( 'The Durabl firewall checks no request: IP and country rules, rate limits, custom rules, the OWASP rules and Under Attack Mode do not apply, whatever they are set to', 'durabl' ),
						FirewallOverride::explanation( (string) $readiness['firewall_disabled_by'] )
					),
					array( 'disabled_by' => $readiness['firewall_disabled_by'] )
				),
			);
		}

		$owasp_mode   = $readiness['owasp_mode'];
		$challenge_on = $readiness['challenge_ready'];
		$access_count = $readiness['access_count'];
		$custom_count = $readiness['custom_count'];
		$rate_count   = $readiness['rate_count'];
		$owasp_off    = OWASPSettingsService::OWASP_MODE_OFF === $owasp_mode;
		$owasp_log    = OWASPSettingsService::OWASP_MODE_LOG === $owasp_mode;
		$any_rules    = ( $access_count + $custom_count + $rate_count ) > 0;

		$delegated = WafEnforcementService::SOURCE_REMOTE === $readiness['configured'];

		$data = array(
			'owasp_mode'        => $owasp_mode,
			'challenge_enabled' => $challenge_on,
			'access_rules'      => $access_count,
			'custom_rules'      => $custom_count,
			'rate_limits'       => $rate_count,
			'ip_blacklist'      => $readiness['ip_blacklist_ready'],
		);

		// Every inspecting/limiting layer is inert at once — the WAF inspects
		// and limits nothing. IP blacklist is intentionally excluded here.
		if ( $owasp_off && ! $challenge_on && ! $any_rules ) {
			return array(
				$this->high(
					CheckFinding::TYPE_WAF_STATUS,
					__( 'The firewall is not protecting this site', 'durabl' ),
					$delegated
						? $this->delegated_description( true, $readiness )
						: __( 'Every Durabl firewall layer is inactive: the OWASP firewall is set to "off", Under Attack Mode is disabled, and there are no active access, custom, or rate-limit rules. Incoming requests are not inspected or limited at all. Enable the OWASP firewall in Durabl → Web Firewall → OWASP (use "log" to evaluate first, "block" once you trust the rules), and/or add access and rate-limit rules.', 'durabl' ),
					$data
				),
			);
		}

		// OWASP evaluates requests but only logs — attacks are recorded, never blocked.
		if ( $owasp_log ) {
			return array(
				$this->medium(
					CheckFinding::TYPE_WAF_STATUS,
					__( 'OWASP firewall is in log-only mode', 'durabl' ),
					$delegated
						? $this->delegated_description( false, $readiness )
						: __( 'The OWASP firewall is set to "log", so matched SQL injection, XSS, RCE, and other attacks are recorded but not blocked. Once you have reviewed the logs and trust the rules, switch it to "block" in Durabl → Web Firewall → OWASP.', 'durabl' ),
					$data
				),
			);
		}

		return array();
	}

	/**
	 * The posture while the edge serves every blog: only its OWASP mode is known
	 * here, so a mode that is not "block" is the MEDIUM finding and the remedy is the
	 * WAF page, whose switch reaches the edge in this state.
	 *
	 * @param array{edge_owasp_mode:?string,network:bool} $readiness
	 * @return CheckFinding[]
	 */
	private function inspect_edge( array $readiness ): array {
		$mode = $readiness['edge_owasp_mode'];

		if ( null === $mode || OWASPSettingsService::OWASP_MODE_BLOCK === $mode ) {
			return array();
		}

		$subject = $readiness['network']
			? __( 'Every site in this network is behind the Trafficmind edge, so the edge\'s OWASP firewall inspects their requests', 'durabl' )
			: __( 'This site is behind the Trafficmind edge, so the edge\'s OWASP firewall inspects its requests', 'durabl' );

		if ( OWASPSettingsService::OWASP_MODE_LOG === $mode ) {
			$title = __( 'OWASP firewall is in log-only mode', 'durabl' );
			$state = __( 'It is set to "log", so matched SQL injection, XSS, RCE, and other attacks are recorded but not blocked. Once you have reviewed the logs and trust the rules, switch it to "block" in Durabl → Web Firewall → OWASP — that switch sets the edge\'s mode.', 'durabl' );
		} else {
			$title = __( 'OWASP firewall is off at the Trafficmind edge', 'durabl' );
			$state = __( 'It is set to "off", so requests are not inspected for SQL injection, XSS, RCE, or other attacks. Enable it in Durabl → Web Firewall → OWASP (use "log" to evaluate first, "block" once you trust the rules) — that switch sets the edge\'s mode.', 'durabl' );
		}

		return array(
			$this->medium(
				CheckFinding::TYPE_WAF_STATUS,
				$title,
				Sentences::join( $subject, $state ),
				array(
					'owasp_mode' => $mode,
					'enforced'   => WafEnforcementService::SOURCE_REMOTE,
				)
			),
		);
	}

	/**
	 * The finding's text while the local set enforces but the WAF page edits the
	 * panel's: the local switches are out of reach, and what brings protection is
	 * the domain proxying traffic. On a network the subject is the count of blogs
	 * still filtered locally — the page runs on the main site, which may be the one
	 * the edge serves.
	 *
	 * @param bool                                   $inert     Every layer inactive (HIGH) rather than log-only (MEDIUM).
	 * @param array{local_pipeline_sites:int,network:bool} $readiness
	 */
	private function delegated_description( bool $inert, array $readiness ): string {
		$state = $inert
			? __( 'Every layer of the local firewall is inactive: the OWASP firewall is set to "off", Under Attack Mode is disabled, and there are no active access, custom, or rate-limit rules, so those requests are not inspected or limited at all', 'durabl' )
			: __( 'The local OWASP firewall is set to "log", so matched SQL injection, XSS, RCE, and other attacks on those requests are recorded but not blocked', 'durabl' );

		if ( $readiness['network'] ) {
			$sites   = (int) $readiness['local_pipeline_sites'];
			$subject = sprintf(
				/* translators: %d: number of sites in this network still filtered by the local firewall. */
				_n(
					'%d site in this network is not behind the Trafficmind edge yet, so its requests are filtered by the local firewall',
					'%d sites in this network are not behind the Trafficmind edge yet, so their requests are filtered by the local firewall',
					$sites,
					'durabl'
				),
				$sites
			);
			$remedy = __( 'The rules on the Durabl → Web Firewall page are stored in the Trafficmind cloud and start protecting each site once its domain begins proxying traffic — finish the domain setup in Durabl → Settings → Domain', 'durabl' );
		} else {
			$subject = __( 'Your domain is linked to Trafficmind but traffic is not going through the edge yet, so this site\'s requests are filtered by its local firewall', 'durabl' );
			$remedy  = __( 'The rules on the Durabl → Web Firewall page are stored in the Trafficmind cloud and start protecting the site once your domain begins proxying traffic — finish the domain setup in Durabl → Settings → Domain', 'durabl' );
		}

		return Sentences::join( $subject, $state, $remedy );
	}
}
