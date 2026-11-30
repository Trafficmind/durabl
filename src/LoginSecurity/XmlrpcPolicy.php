<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Hardening\HardeningSettings;
use Durabl\Plugin\TwoFactor\TwoFactorPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * The one answer to what XML-RPC allows, built from its three nested controls:
 * Site hardening's `disable_xmlrpc` (every method) ⊃ Login Security's
 * `xmlrpc_auth_disabled` (the sign-in methods, pingbacks kept) ⊃ 2FA's
 * `xmlrpc_requires_2fa` (a password sign-in of an account holding a factor).
 *
 * {@see self::state()} is what screens and tasks report: the outermost control that is
 * on decides, and the inner ones keep their stored values for when it goes off.
 * Enforcement reads the predicates instead — each control is enforced from its own
 * stored switch whatever the outer ones say, since an outer control only ever removes
 * more, so a method a third-party plugin keeps alive still meets the inner checks.
 */
final class XmlrpcPolicy {

	/** Site hardening turns every XML-RPC method off. */
	public const STATE_OFF = 'off';

	/** XML-RPC answers, but refuses every sign-in. */
	public const STATE_SIGN_IN_BLOCKED = 'sign_in_blocked';

	/** A sign-in is refused for an account holding a second factor. */
	public const STATE_TWO_FACTOR_REQUIRED = 'two_factor_required';

	/** A password alone signs in through XML-RPC. */
	public const STATE_OPEN = 'open';

	public static function state(): string {
		if ( self::methods_disabled() ) {
			return self::STATE_OFF;
		}

		if ( self::sign_in_refused() ) {
			return self::STATE_SIGN_IN_BLOCKED;
		}

		return self::second_factor_required() ? self::STATE_TWO_FACTOR_REQUIRED : self::STATE_OPEN;
	}

	/** Site hardening's switch, enforced by {@see \Durabl\Plugin\Hardening\SiteHardening}. */
	public static function methods_disabled(): bool {
		return HardeningSettings::enabled( HardeningSettings::DISABLE_XMLRPC );
	}

	/** The stored sign-in block, enforced through core's `xmlrpc_enabled` filter. */
	public static function sign_in_refused(): bool {
		return GeneralPolicy::xmlrpc_auth_disabled();
	}

	/** The stored 2FA switch, enforced by {@see \Durabl\Plugin\TwoFactor\LoginChallenge}. */
	public static function second_factor_required(): bool {
		return TwoFactorPolicy::xmlrpc_requires_2fa();
	}
}
