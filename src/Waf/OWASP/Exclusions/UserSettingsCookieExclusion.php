<?php
namespace Durabl\Plugin\Waf\OWASP\Exclusions;

use Durabl\Plugin\Http\Request;

defined( 'ABSPATH' ) || exit;

/**
 * The interface settings cookies WordPress keeps for every user who opens wp-admin, left out of
 * the CRS rules their ordinary format sets off. The CRS WordPress Rule Exclusions Plugin has no
 * row for them.
 *
 * WordPress writes `wp-settings-<user id>` and `wp-settings-time-<user id>` itself
 * (`wp_user_settings()`, and `setUserSetting()` in `utils.js`) on `SITECOOKIEPATH` for a year,
 * so the browser sends them on every request to the site. Signing out
 * (`wp_clear_auth_cookie()`) does not remove them, and another user's sign-in adds that user's
 * pair beside them: they arrive signed out and beside any session. Their ordinary content sets
 * off rules at every paranoia level: `urlbutton=file&` (the classic media dialog's "Link To:
 * Media File") is a command name to 932235 from level 1, `galord=ID` one to 932350, and the
 * `=` and `&` of a few settings are a restricted SQL character run to 942420 and 942421. So the
 * gate is the value's shape, not a session:
 *
 * - **The settings cookie** is skipped for {@see self::SETTINGS_RULES} only as a value WordPress
 *   writes: `name=value` pairs joined by `&`, of the letters, digits, `_` and `-` that both
 *   writers keep ({@see self::SETTINGS_VALUE}), under the name `wp-settings-` and a user id.
 *   WordPress reads it only through `preg_replace( '/[^A-Za-z0-9=&_-]/', '' )` and
 *   `parse_str()`, and the shape admits no space, quote, separator or markup, so what a rule
 *   skips is a word, never a command line or an injection. Each cookie under that name is judged
 *   on its own value (a member by exact value), and one with any other byte is scored in full.
 * - **The time cookie**: its name, three hyphens, is a restricted SQL character run to 942421,
 *   so the name is skipped for that rule alone; its value is scored as sent.
 *
 * Supported model: a cookie name of exactly `wp-settings-` or `wp-settings-time-` and a user id
 * as WordPress writes it (decimal, no leading zero); any other name, a name in another case, or a
 * name with a suffix is another cookie and scored. A rule is listed only after an ordinary
 * settings value scored it (`OwaspWordPressFormsTest`).
 */
final class UserSettingsCookieExclusion {

	/** A settings cookie's name: the prefix and a user id as WordPress writes it. */
	private const SETTINGS_NAME = '/^wp-settings-[1-9][0-9]{0,19}$/D';

	/** A time cookie's name. */
	private const SETTINGS_TIME_NAME = '/^wp-settings-time-[1-9][0-9]{0,19}$/D';

	/**
	 * A settings value as WordPress writes it: `name=value` pairs joined by `&`, names and values
	 * of `[A-Za-z0-9_-]` (`setUserSetting()`, `wp_set_all_user_settings()`), or empty.
	 */
	private const SETTINGS_VALUE = '/^(?:[A-Za-z0-9_-]+=[A-Za-z0-9_-]*(?:&[A-Za-z0-9_-]+=[A-Za-z0-9_-]*)*)?$/D';

	/** The rules an ordinary settings value sets off. */
	private const SETTINGS_RULES = array( 932235, 932236, 932350, 942420, 942421 );

	/** The rules the time cookie's name sets off. */
	private const SETTINGS_TIME_NAME_RULES = array( 942421 );

	/** @var Request */
	private $request;

	/** @var RuleExclusionSet|null */
	private $resolved;

	public function __construct( Request $request ) {
		$this->request = $request;
	}

	/**
	 * What rule `$rule_id` leaves out of this request.
	 *
	 * @return array{fields: list<string>, names: list<string>, members: array<string, list<array{0: string, 1: string|null}>>}
	 */
	public function for_rule( int $rule_id ): array {
		if ( ! in_array( $rule_id, self::SETTINGS_RULES, true ) && ! in_array( $rule_id, self::SETTINGS_TIME_NAME_RULES, true ) ) {
			return RuleExclusionSet::none();
		}

		if ( null === $this->resolved ) {
			$this->resolved = $this->resolve();
		}

		return $this->resolved->for_rule( $rule_id );
	}

	/** The settings cookies the request carries in the shape WordPress writes them. */
	private function resolve(): RuleExclusionSet {
		$set = new RuleExclusionSet();

		foreach ( $this->request->args()->cookies() as $cookie ) {
			if ( 1 === preg_match( self::SETTINGS_NAME, $cookie['name'] ) ) {
				if ( 1 === preg_match( self::SETTINGS_VALUE, $cookie['value'] ) ) {
					$set->cookie( $cookie['name'], $cookie['value'], self::SETTINGS_RULES );
				}
			} elseif ( 1 === preg_match( self::SETTINGS_TIME_NAME, $cookie['name'] ) ) {
				$set->cookie_name( $cookie['name'], self::SETTINGS_TIME_NAME_RULES );
			}
		}

		return $set;
	}
}
