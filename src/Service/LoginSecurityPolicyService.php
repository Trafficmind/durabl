<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\LoginSecurity\GeneralPolicy;
use Durabl\Plugin\LoginSecurity\IntegrationPolicy;
use Durabl\Plugin\LoginSecurity\MethodPolicy;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\LoginSecurity\RelyingPartyResolver;
use Durabl\Plugin\LoginSecurity\WebAuthn\WebOrigin;
use Durabl\Plugin\LoginSecurity\XmlrpcPolicy;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\TwoFactor\TwoFactorPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security → Settings' two method cards: what each sign-in method offers, to
 * which roles, and the options beside it.
 *
 * **Reads report the state, writes change only what they were given.** `enabled` is the
 * installation switch and is answered here but never written here — it has its own route
 * ({@see \Durabl\Plugin\Api\LoginSecuritySettingsController}) because the login
 * form, two firewalled gates and both personal tabs read it, and one option wants one
 * writer. Everything else on a card is saved together, because it is one form.
 *
 * **Neither method locks the other's role policy.** A role required to use passkeys
 * used to have its 2FA policy locked, on the reasoning that a passkey already is the
 * factor 2FA would add. That reasoning does not survive the sign-in gate: a passkey
 * requirement is reported but never enforced at sign-in
 * ({@see \Durabl\Plugin\LoginSecurity\MethodRequirement::enforceable()}), so the
 * lock blocked the one change — requiring 2FA — that puts an enforced factor on that
 * role. Requiring both does enforce one: a passkey meets the requirement only for an
 * account whose password sign-in is off
 * ({@see \Durabl\Plugin\LoginSecurity\MethodRequirement::for_user()}), so a member
 * who registers a passkey and keeps signing in with a password still owes a second
 * factor. `locked_by` stays in the answer's shape and is always `null`.
 */
class LoginSecurityPolicyService {

	/** @var PasskeyRepository */
	private $passkeys;
	/** @var RelyingPartyResolver */
	private $relying_party;
	/** @var PublicSuffixListService */
	private $suffixes;

	public function __construct(
		PasskeyRepository $passkeys,
		RelyingPartyResolver $relying_party,
		PublicSuffixListService $suffixes
	) {
		$this->passkeys      = $passkeys;
		$this->relying_party = $relying_party;
		$this->suffixes      = $suffixes;
	}

	/**
	 * The passkeys card's answer.
	 *
	 * Two relying parties, because with a Public Suffix List they legitimately differ:
	 * `automatic_rp_id` is what this blog runs under without an override (the override
	 * field's placeholder), `effective_rp_id` what it runs under now. A stored override
	 * the browser would refuse is reported (`rp_id_override_warning`), not dropped: the
	 * read keeps honouring it while it covers the host, so a list update never moves it.
	 *
	 * @return array<string, mixed>
	 */
	public function passkeys(): array {
		return array_merge(
			$this->method( PasskeyPolicy::OPTION_ROLES, PasskeyPolicy::passkeys_enabled() ),
			array(
				'has_passkeys'           => $this->passkeys->has_any(),
				'automatic_rp_id'        => $this->relying_party->automatic(),
				'effective_rp_id'        => $this->relying_party->effective(),
				'rp_id_override'         => PasskeyPolicy::rp_id_override(),
				'rp_id_override_warning' => $this->relying_party->override_problem( PasskeyPolicy::rp_id_override() ),
				'allowed_hostnames'      => PasskeyPolicy::allowed_hostnames(),
				'sign_count_mode'        => PasskeyPolicy::sign_count_mode(),
				'public_suffix_list'     => $this->suffixes->summary(),
			)
		);
	}

	/**
	 * The two-factor card's answer.
	 *
	 * @return array<string, mixed>
	 */
	public function two_factor(): array {
		return array_merge(
			$this->method( TwoFactorPolicy::OPTION_ROLES, TwoFactorPolicy::two_factor_enabled() ),
			array(
				'remember_device'     => TwoFactorPolicy::remember_device(),
				'xmlrpc_requires_2fa' => TwoFactorPolicy::xmlrpc_requires_2fa(),
				'xmlrpc_disabled'     => self::xmlrpc_disabled(),
			)
		);
	}

	/**
	 * Save the passkeys card.
	 *
	 * @param array<string, mixed> $input Already validated by the route.
	 * @return array<string, mixed>|\WP_Error The stored answer.
	 */
	public function save_passkeys( array $input ) {
		$override  = WebOrigin::normalize_host( (string) ( $input['rp_id_override'] ?? '' ) );
		$hostnames = self::hostnames( $input['allowed_hostnames'] ?? array() );

		$refusal = $this->check_relying_party( $override, $hostnames );

		if ( null !== $refusal ) {
			return $refusal;
		}

		$moved = PasskeyPolicy::rp_id_override() !== $override;

		// Every setter runs, and the verdict is the `AND` of what they all answered — not
		// a short circuit. One form means one stored state: stopping at the first failure
		// would leave the keys before it written and the ones after it not, and answer
		// 500 over a card that is now half of each.
		$saved = MethodPolicy::store( PasskeyPolicy::OPTION_ROLES, (array) ( $input['roles'] ?? array() ) );
		$saved = PasskeyPolicy::set_rp_id_override( $override ) && $saved;
		$saved = PasskeyPolicy::set_allowed_hostnames( $hostnames ) && $saved;
		$saved = PasskeyPolicy::set_sign_count_mode( (string) ( $input['sign_count_mode'] ?? PasskeyPolicy::SIGN_COUNT_REJECT_LOWER ) ) && $saved;

		if ( $saved && $moved ) {
			// Every credential on file was registered under the old relying party and
			// the browser will not offer it under the new one, so an account that had
			// turned its password off has just lost both ways in. The choice goes; the
			// credentials stay, and moving the setting back restores them.
			PasskeyPolicy::forget_password_auth_preferences();
		}

		return $saved ? $this->passkeys() : self::not_saved();
	}

	/**
	 * The browser's own refusals, made here because the browser's refusal reaches no server.
	 *
	 * An override must still cover **this** blog's host and must not be a public suffix
	 * (`co.uk` covers `blog.example.co.uk` and is still refused), or every ceremony run
	 * from the screen the operator is on fails silently. Each hostname must sit under the
	 * relying party in force — the override, or the automatic one without it — for the
	 * same reason.
	 *
	 * @param string[] $hostnames
	 */
	private function check_relying_party( string $override, array $hostnames ): ?\WP_Error {
		$problem = $this->relying_party->override_problem( $override );

		if ( RelyingPartyResolver::OVERRIDE_NOT_COVERING === $problem ) {
			return ApiError::validation(
				'passkey_rp_id_not_covering',
				sprintf(
					/* translators: 1: the relying-party ID entered; 2: this site's host. */
					__( '%1$s cannot be used here: a relying party must be this site\'s host (%2$s) or a domain it sits under', 'durabl' ),
					$override,
					PasskeyPolicy::site_host()
				),
				array( 'params' => array( 'rp_id_override' => $override ) )
			);
		}

		if ( RelyingPartyResolver::OVERRIDE_PUBLIC_SUFFIX === $problem ) {
			return ApiError::validation(
				'passkey_rp_id_public_suffix',
				sprintf(
					/* translators: 1: the relying-party ID entered; 2: the automatic relying-party ID. */
					__( '%1$s is a public suffix shared by unrelated sites, and browsers refuse it as a passkey domain. Use a domain this site owns, such as %2$s.', 'durabl' ),
					$override,
					$this->relying_party->automatic()
				),
				array( 'params' => array( 'rp_id_override' => $override ) )
			);
		}

		$rp_id   = '' !== $override ? $override : $this->relying_party->automatic();
		$outside = array_values(
			array_filter(
				$hostnames,
				static function ( string $host ) use ( $rp_id ): bool {
					return $host !== $rp_id
						&& substr( $host, -strlen( $rp_id ) - 1 ) !== '.' . $rp_id;
				}
			)
		);

		if ( array() !== $outside ) {
			return ApiError::validation(
				'passkey_hostname_outside_rp',
				sprintf(
					/* translators: 1: the hostnames refused; 2: the relying-party ID. */
					__( 'These are not under %2$s, so no browser would run a ceremony on them: %1$s', 'durabl' ),
					implode( ', ', $outside ),
					$rp_id
				),
				array( 'params' => array( 'allowed_hostnames' => implode( ', ', $outside ) ) )
			);
		}

		return null;
	}

	/**
	 * Save the two-factor card.
	 *
	 * @param array<string, mixed> $input Already validated by the route.
	 * @return array<string, mixed>|\WP_Error The stored answer.
	 */
	public function save_two_factor( array $input ) {
		$saved = MethodPolicy::store( TwoFactorPolicy::OPTION_ROLES, (array) ( $input['roles'] ?? array() ) );
		$saved = TwoFactorPolicy::set_remember_device( (bool) ( $input['remember_device'] ?? false ) ) && $saved;
		$saved = TwoFactorPolicy::set_xmlrpc_requires_2fa( (bool) ( $input['xmlrpc_requires_2fa'] ?? true ) ) && $saved;

		return $saved ? $this->two_factor() : self::not_saved();
	}

	/**
	 * The General card's answer.
	 *
	 * `required_roles` is derived from what is **stored**, never from what either method
	 * card is editing: the reminder it drives emails real accounts, so it must describe
	 * the policy in force rather than a draft nobody has saved. A method switched off
	 * requires nothing of anyone, so its list is empty — the same rule
	 * {@see LoginSecurityReminderService::send()} applies, which would otherwise refuse
	 * every role this list offered for it.
	 *
	 * @return array<string, mixed>
	 */
	public function general(): array {
		return array(
			'available'            => true,
			'grace_period_days'    => GeneralPolicy::grace_days(),
			'allowlist'            => GeneralPolicy::allowlist(),
			'xmlrpc_auth_disabled' => GeneralPolicy::xmlrpc_auth_disabled(),
			'xmlrpc_disabled'      => self::xmlrpc_disabled(),
			'last_login_column'    => GeneralPolicy::last_login_column(),
			'new_device_alert'     => GeneralPolicy::new_device_alert(),
			'required_roles'       => array(
				'passkeys'   => PasskeyPolicy::passkeys_enabled()
					? MethodPolicy::roles_with( PasskeyPolicy::OPTION_ROLES, MethodPolicy::REQUIRED )
					: array(),
				'two_factor' => TwoFactorPolicy::two_factor_enabled()
					? MethodPolicy::roles_with( TwoFactorPolicy::OPTION_ROLES, MethodPolicy::REQUIRED )
					: array(),
			),
			'role_titles'          => self::role_titles(),
		);
	}

	/**
	 * Save the General card.
	 *
	 * The allowlist is the one field a save can be refused for, and it is refused **by
	 * line**: an entry that is neither an address nor a range is handed back by name, so
	 * the operator can see which of twenty lines is wrong. Dropping it quietly would
	 * answer with a shorter list than they typed and no word about what went.
	 *
	 * @param array<string, mixed> $input Already validated by the route.
	 * @return array<string, mixed>|\WP_Error The stored answer.
	 */
	public function save_general( array $input ) {
		$allowlist = array_map( 'strval', (array) ( $input['allowlist'] ?? array() ) );
		$invalid   = GeneralPolicy::invalid_allowlist_entries( $allowlist );

		if ( array() !== $invalid ) {
			return ApiError::validation(
				'login_security_allowlist_invalid',
				sprintf(
					/* translators: %s: comma-separated list of the entries that are not an IP address or range. */
					__( 'These are not an IP address or range: %s', 'durabl' ),
					implode( ', ', $invalid )
				),
				array( 'params' => array( 'allowlist' => implode( ', ', $invalid ) ) )
			);
		}

		$saved = GeneralPolicy::set_grace_days( (int) ( $input['grace_period_days'] ?? GeneralPolicy::DEFAULT_GRACE_DAYS ) );
		$saved = GeneralPolicy::set_allowlist( $allowlist ) && $saved;
		$saved = GeneralPolicy::set_xmlrpc_auth_disabled( (bool) ( $input['xmlrpc_auth_disabled'] ?? false ) ) && $saved;
		$saved = GeneralPolicy::set_last_login_column( (bool) ( $input['last_login_column'] ?? true ) ) && $saved;
		// Optional on the wire: a client that does not send it keeps the stored choice.
		if ( isset( $input['new_device_alert'] ) ) {
			$saved = GeneralPolicy::set_new_device_alert( (bool) $input['new_device_alert'] ) && $saved;
		}

		return $saved ? $this->general() : self::not_saved();
	}

	/**
	 * The "WooCommerce & custom pages" card: its four settings.
	 *
	 * @return array<string, bool>
	 */
	public function integrations(): array {
		return array(
			'woocommerce'    => IntegrationPolicy::woocommerce(),
			'account_menus'  => IntegrationPolicy::account_menus_chosen(),
			'stacked_layout' => IntegrationPolicy::stacked_layout(),
			'shortcodes'     => IntegrationPolicy::shortcodes(),
		);
	}

	/**
	 * Save supplied integration settings and preserve omitted fields.
	 * The Settings header saves the card's shared draft.
	 *
	 * @param array<string, bool> $changes Validated by the route.
	 * @return array<string, mixed>|\WP_Error The stored answer.
	 */
	public function save_integrations( array $changes ) {
		return IntegrationPolicy::save( $changes ) ? $this->integrations() : self::not_saved();
	}

	/**
	 * Role slug => translated name, for the roles the reminder's select offers.
	 *
	 * @return array<string, string>
	 */
	private static function role_titles(): array {
		$titles = array();

		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$titles[ (string) $slug ] = translate_user_role( $name );
		}

		return $titles;
	}

	/**
	 * One method's shared half, in the shape the frontend's `isMethod()` validates.
	 *
	 * @return array<string, mixed>
	 */
	private function method( string $option, bool $enabled ): array {
		$policies = MethodPolicy::for_roles( $option );
		$rows     = array();

		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$slug = (string) $slug;

			$rows[] = array(
				'role'             => $slug,
				'title'            => translate_user_role( $name ),
				'policy'           => $policies[ $slug ] ?? MethodPolicy::FALLBACK,
				'allowed_policies' => MethodPolicy::POLICIES,
				// No role is locked by the other method — see the class note.
				'locked_by'        => null,
			);
		}

		return array(
			'available'              => true,
			'enabled'                => $enabled,
			// Reported for the wire contract; nothing reads it yet, and the grace period
			// itself is General's.
			'grace_period_supported' => true,
			'roles'                  => $rows,
			'current_user_roles'     => MethodPolicy::roles_of( wp_get_current_user() ),
		);
	}

	/**
	 * The hostname list as it is stored: trimmed, lower-cased, blanks dropped and
	 * repeats kept once — the same normalisation the textarea's own parser does, since
	 * the browser compares an origin's host without case either way.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	private static function hostnames( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$seen = array();

		foreach ( $value as $host ) {
			$host = strtolower( trim( (string) $host ) );

			if ( '' !== $host ) {
				$seen[ $host ] = true;
			}
		}

		return array_keys( $seen );
	}

	private static function not_saved(): \WP_Error {
		return ApiError::internal( 'login_security_policy_not_saved' );
	}

	/**
	 * Whether Site hardening turns XML-RPC off entirely. The XML-RPC sign-in and
	 * two-factor switches stay editable and are enforced on their own.
	 */
	private static function xmlrpc_disabled(): bool {
		return XmlrpcPolicy::STATE_OFF === XmlrpcPolicy::state();
	}
}
