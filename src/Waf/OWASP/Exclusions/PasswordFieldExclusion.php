<?php
namespace Durabl\Plugin\Waf\OWASP\Exclusions;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * The password fields of WordPress's own forms, left out of every CRS rule.
 *
 * A password is any string its owner chose. WordPress hashes it and never puts it in SQL or
 * HTML, so a rule that fires on it is a false alarm that locks the owner out, whatever the
 * rule. The fields and the forms follow rules 9507100, 9507101, 9507520 and 9507540 of the
 * OWASP CRS WordPress Rule Exclusions Plugin v1.2.0 (Apache-2.0; its rules carry version
 * 1.1.0, see ../LICENSE), adapted in these ways:
 *
 * - **Every rule, not a list of ids.** The exclusion is part of the request, not of the
 *   rule data, so a rule a later CRS release adds is covered without regenerating anything.
 * - **The raw body too.** A urlencoded body is also read whole as `REQUEST_BODY` (the character-set
 *   rules 920272 and 920273 among others), so the values of these fields are blanked there
 *   ({@see \Durabl\Plugin\Waf\OWASP\Engine\RequestVariables::leave_out_body_fields()}).
 * - **The name `pwd` too.** `pwd` is also a Unix command, and at level 3 rule 932350 flags
 *   the argument name alone, so every sign-in would be refused whatever the password.
 * - **A narrower request.** A POST whose password sits in the body only, to the exact path of
 *   the form (the custom sign-in address included). The handler WordPress runs must fit the
 *   field: on the sign-in form the one `wp-login.php` picks ({@see RequestRoute::login_action()}), the
 *   sign-in for `pwd` and `resetpass` or `rp` for a new password; `update` or `createuser` on
 *   the dashboard screens. A password field in the query string withdraws the exclusion whole,
 *   since a plugin that reads `$_REQUEST` would see it. What PHP filled and what the rules read
 *   must agree on these fields: the query counts as `$_GET` holds it and as `ARGS_GET` reads
 *   it (the raw query string), and a field the rules read from the body (`ARGS_POST`) that
 *   `$_POST` lacks withdraws the exclusion too. PHP stops filling `$_GET` and `$_POST` at
 *   `max_input_vars` while the rules read on, so a field past that cut is scored, never skipped.
 * - **The multisite screens.** On a network the profile form is also served by the network
 *   and user dashboards (`network_admin_url()`, `user_admin_url()`).
 * - **The paths WordPress builds.** Each form is matched at the address WordPress itself
 *   builds for it, so a subdirectory install, a network's sites and a wp-admin or sign-in
 *   page moved by a filter are covered ({@see RequestRoute} has the model).
 * - **A signed-in user on the screens of the dashboard** (profile, user edit, new user): a
 *   valid `logged_in` cookie, {@see WafExemptions::signed_in_user()}. Signing in and
 *   resetting a password are anonymous by nature, so they ask for nothing.
 *
 * Only these exact names are left out. `pwd[x]`, `json.pwd`, another case or another field
 * are inspected in full, and so is every other argument of the same request.
 */
class PasswordFieldExclusion {

	/** The sign-in field. */
	private const SIGN_IN_FIELD = 'pwd';

	/** The new-password fields of the reset, profile and new-user forms. */
	private const NEW_PASSWORD_FIELDS = array( 'pass1', 'pass1-text', 'pass2' );

	/** The new-user screen of this site's dashboard ({@see RequestRoute::is_admin_script()}). */
	private const NEW_USER_SCREEN = 'user-new.php';

	private const NEW_USER_ACTION = 'createuser';

	/** @var Request */
	private $request;

	/**
	 * What the request leaves out, resolved on first use.
	 *
	 * @var array{args: list<string>, names: list<string>}|null
	 */
	private $resolved;

	public function __construct( Request $request ) {
		$this->request = $request;
	}

	/**
	 * The argument names whose values every rule leaves out.
	 *
	 * @return list<string>
	 */
	public function excluded_args(): array {
		return $this->resolve()['args'];
	}

	/**
	 * The argument names every rule leaves out as names.
	 *
	 * @return list<string>
	 */
	public function excluded_names(): array {
		return $this->resolve()['names'];
	}

	/**
	 * What this request leaves out, resolved once.
	 *
	 * @return array{args: list<string>, names: list<string>}
	 */
	private function resolve(): array {
		if ( null === $this->resolved ) {
			$this->resolved = $this->exclusion();
		}

		return $this->resolved;
	}

	/**
	 * What this request leaves out: nothing unless it is one of the forms in the class description.
	 *
	 * @return array{args: list<string>, names: list<string>}
	 */
	private function exclusion(): array {
		$none = array(
			'args'  => array(),
			'names' => array(),
		);

		if ( 'POST' !== $this->request->get_method() ) {
			return $none;
		}

		$fields = array_merge( array( self::SIGN_IN_FIELD ), self::NEW_PASSWORD_FIELDS );
		$sent   = false;
		foreach ( $fields as $field ) {
			if ( RequestRoute::sent_in_query( $this->request, $field )
				|| RequestRoute::cut_short( $this->request, $field, RequestRoute::SOURCE_BODY ) ) {
				return $none;
			}
			$sent = $sent || null !== $this->request->get_body_arg( $field );
		}
		if ( ! $sent ) {
			return $none;
		}

		$path = $this->request->get_path();

		if ( RequestRoute::is_login_form( $this->request ) ) {
			$action   = RequestRoute::login_action( $this->request );
			$signs_in = RequestRoute::LOGIN_ACTION === $action;
			$args     = $signs_in ? array( self::SIGN_IN_FIELD ) : array();
			if ( in_array( $action, RequestRoute::RESET_ACTIONS, true ) ) {
				$args = array_merge( $args, self::NEW_PASSWORD_FIELDS );
			}

			return array() === $args
				? $none
				: array(
					'args'  => $args,
					'names' => $signs_in ? array( self::SIGN_IN_FIELD ) : array(),
				);
		}

		if ( RequestRoute::is_profile_update( $this->request )
			|| ( self::NEW_USER_ACTION === RequestRoute::action( $this->request ) && RequestRoute::is_admin_script( $path, self::NEW_USER_SCREEN ) ) ) {
			return 0 !== WafExemptions::signed_in_user()
				? array(
					'args'  => self::NEW_PASSWORD_FIELDS,
					'names' => array(),
				)
				: $none;
		}

		return $none;
	}
}
