<?php
namespace Durabl\Plugin\Waf\OWASP\Exclusions;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * The fields of WordPress's own anonymous forms, each left out of the CRS rules that score its
 * ordinary content. Derived from the OWASP CRS WordPress Rule Exclusions Plugin (Apache-2.0); see
 * ../LICENSE.
 *
 * These forms are anonymous by nature, so the gate is the route alone, as in the CRS plugin. What
 * keeps that safe is how narrow every row is:
 *
 * - **Rule by rule.** A field skips only the rules listed for it, and a rule is listed only after
 *   an ordinary request of WordPress's own sent that field with ordinary content and the rule
 *   scored it. Nothing is skipped by tag or by group, so a rule a new CRS release adds is scored.
 * - **The exact route.** The script under this site's URL (the sign-in form also under the
 *   network's), or the custom sign-in address; never a suffix, so PATH_INFO (`/wp-login.php/x`)
 *   reaches no exclusion.
 * - **The exact name as sent.** `log[]`, `log[x]`, `.log` and `json.log` are other arguments and
 *   stay scored.
 * - **The copy WordPress reads.** A field WordPress reads from the body only is skipped only while
 *   the query does not carry it by either reading and the body copy is not past PHP's input
 *   limits ({@see RequestRoute::sent_in_query()}, {@see RequestRoute::cut_short()}); a field read
 *   from the query only, the other way round. A field read from both is skipped in both.
 */
final class PublicFormExclusion {

	/**
	 * The sign-in form (`wp-login.php`, the custom sign-in address) and the forms the same script
	 * serves: lost password, reset and registration. Field => [ source WordPress reads it from,
	 * rule ids ]. The CRS plugin's sign-in field is `user_login`; the sign-in form sends `log`.
	 */
	private const SIGN_IN_FIELDS = array(
		// A deep link back into the site; core validates it (`wp_validate_redirect()`).
		'redirect_to' => array( RequestRoute::SOURCE_BOTH, array( 920230, 920273, 931130, 932190, 942431, 942432 ) ),
		'log'         => array( RequestRoute::SOURCE_BODY, array( 920273 ) ),
		'user_login'  => array( RequestRoute::SOURCE_BODY, array( 920273 ) ),
		'user_email'  => array( RequestRoute::SOURCE_BODY, array( 920273 ) ),
		// The button label: "Log In", "Get New Password" ("get" is a command name).
		'wp-submit'   => array( RequestRoute::SOURCE_BODY, array( 920273, 932236 ) ),
		// The reset link from the email carries the account name or email address.
		'login'       => array( RequestRoute::SOURCE_QUERY, array( 920273 ) ),
	);

	/**
	 * The comment form (`wp-comments-post.php`), which WordPress reads from the body alone
	 * (`wp_handle_comment_submission( wp_unslash( $_POST ) )`).
	 */
	private const COMMENT_FIELDS = array(
		'comment' => array( RequestRoute::SOURCE_BODY, FieldRuleLists::PROSE ),
		'author'  => array( RequestRoute::SOURCE_BODY, FieldRuleLists::PERSON ),
		'email'   => array( RequestRoute::SOURCE_BODY, array( 920273 ) ),
		'url'     => array( RequestRoute::SOURCE_BODY, FieldRuleLists::URL ),
		// The button label "Post Comment" ("post" is a command name).
		'submit'  => array( RequestRoute::SOURCE_BODY, array( 920273, 932236 ) ),
	);

	/** Argument names of the comment form scored as names: the cookie consent checkbox. */
	private const COMMENT_NAMES = array(
		'wp-comment-cookies-consent' => array( RequestRoute::SOURCE_BODY, array( 942432 ) ),
	);

	private const COMMENT_SCRIPT = 'wp-comments-post.php';

	/**
	 * The site search, read from the query by the front controller (`WP::parse_request()` reads
	 * the body first, so a body copy withdraws the row).
	 */
	private const SEARCH_FIELDS = array(
		's' => array( RequestRoute::SOURCE_QUERY, FieldRuleLists::QUERY ),
	);

	/**
	 * The read parameters of every REST route, from the query of a read: `_fields=id,title`
	 * ("id" is a command name, and so is any comma-separated list), `orderby=id`. The REST
	 * request reads a JSON body first, so a body copy withdraws the row.
	 */
	private const REST_FIELDS = array(
		'_fields'    => array( RequestRoute::SOURCE_QUERY, array( 932236, 932350 ) ),
		// One sort key, never a list: only the id drift of `id` scores it.
		'orderby'    => array( RequestRoute::SOURCE_QUERY, array( 932350 ) ),
		// The route itself under plain permalinks (`?rest_route=/wp/v2/posts`): the very value
		// `WafExemptions::rest_route()` resolved, read from the body or the query.
		'rest_route' => array( RequestRoute::SOURCE_BOTH, array( 920273 ) ),
	);

	/** A collection's search, from the query of a read. */
	private const REST_SEARCH_FIELDS = array(
		'search' => array( RequestRoute::SOURCE_QUERY, FieldRuleLists::QUERY ),
	);

	/**
	 * The collections whose search the block editor sends as typed, and core binds through
	 * `$wpdb->prepare()` and `esc_like()` (`WP_Query`, `WP_Term_Query`, `WP_User_Query`): the
	 * posts, pages and navigation menus, the tag field and the author and parent page pickers.
	 * Templates, template parts and widget types read no `search`.
	 */
	private const REST_SEARCH_ROUTE_REGEX = '#^/wp/v2/(?:posts|pages|navigation|tags|users)$#';

	/** The rules that leave the sign-in form's whole urlencoded body out: its character set. */
	private const SIGN_IN_BODY_RULES = array( 920273 );

	/**
	 * The rules that leave the comment form's whole urlencoded body out: its character sets, the
	 * second for a comment or name with `%` or a letter outside ASCII.
	 */
	private const COMMENT_BODY_RULES = array( 920272, 920273 );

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
		if ( null === $this->resolved ) {
			$this->resolved = $this->resolve();
		}

		return $this->resolved->for_rule( $rule_id );
	}

	private function resolve(): RuleExclusionSet {
		$set = new RuleExclusionSet();

		if ( RequestRoute::is_login_form( $this->request ) ) {
			$set->fields_read( $this->request, self::SIGN_IN_FIELDS );
			$set->form_body( $this->request, self::SIGN_IN_BODY_RULES );
		} elseif ( $this->is_comment_post() ) {
			$set->fields_read( $this->request, self::COMMENT_FIELDS );
			$set->names_read( $this->request, self::COMMENT_NAMES );
			$set->form_body( $this->request, self::COMMENT_BODY_RULES );
		} elseif ( null !== WafExemptions::rest_route( $this->request ) ) {
			$this->add_rest_fields( $set );
		} elseif ( $this->is_site_search() ) {
			$set->fields_read( $this->request, self::SEARCH_FIELDS );
		}

		return $set;
	}

	/**
	 * Whether the request posts to `wp-comments-post.php` where the comment form addresses it,
	 * `site_url( 'wp-comments-post.php' )` ({@see RequestRoute} has the model), never the network's.
	 */
	private function is_comment_post(): bool {
		return 'POST' === $this->request->get_method()
			&& RequestRoute::url_path( site_url( self::COMMENT_SCRIPT ) ) === $this->request->get_path();
	}

	/**
	 * The read parameters of a REST read: the route WordPress dispatches, and the method the REST
	 * server runs after any override, so a `_method=POST` sent with a GET is scored in full.
	 */
	private function add_rest_fields( RuleExclusionSet $set ): void {
		if ( ! in_array( RequestRoute::rest_method( $this->request ), array( 'GET', 'HEAD' ), true ) ) {
			return;
		}

		$set->fields_read( $this->request, self::REST_FIELDS );
		if ( 1 === preg_match( self::REST_SEARCH_ROUTE_REGEX, (string) WafExemptions::rest_route( $this->request ) ) ) {
			$set->fields_read( $this->request, self::REST_SEARCH_FIELDS );
		}
	}

	/**
	 * Whether WordPress's front controller serves a read that is no REST request: the one place
	 * core searches with `s`. Not `wp-login.php`, `xmlrpc.php`, `admin-post.php`, a wp-admin screen or a plugin script
	 * that loads WordPress itself, where `s` reaches whatever reads it there.
	 */
	private function is_site_search(): bool {
		return in_array( $this->request->get_method(), array( 'GET', 'HEAD' ), true ) && WafExemptions::is_front_controller();
	}
}
