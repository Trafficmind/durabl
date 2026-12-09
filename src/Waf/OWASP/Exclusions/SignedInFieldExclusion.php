<?php
namespace Durabl\Plugin\Waf\OWASP\Exclusions;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * What WordPress sends on behalf of a signed-in user, left out of the CRS rules that score its
 * ordinary content. Derived from the OWASP CRS WordPress Rule Exclusions Plugin (Apache-2.0); see
 * ../LICENSE.
 *
 * The gate is a valid session ({@see WafExemptions::signed_in_user()}): every row here is
 * something WordPress itself built for that user, so nothing is relaxed for a visitor.
 *
 * **Session cookies.** A session cookie's value is `user|expiration|token|hmac`, and three or
 * more `|` set off 942421 (PL4), so every signed-in request scored on its own cookies. A cookie
 * is skipped only as the exact name and value WordPress validated under that cookie's own scheme
 * for the signed-in user: a valid `logged_in` cookie vouches for its own value alone, so an
 * invalid `SECURE_AUTH_COOKIE` beside it, one of another user, or a second member under the same
 * name is scored. The interface settings cookies outlive the session and are left out by their
 * shape instead ({@see UserSettingsCookieExclusion}).
 *
 * **Referer fields.** wp-admin forms and links carry the page to return to (`_wp_http_referer`,
 * `referredby`, …), a URL of the site itself with its own query. WordPress reads them from
 * `$_REQUEST` (`wp_get_referer()`), so every copy is skipped, and only while every copy is a
 * path of the site or an http(s) URL on one of its hosts, written as a browser sends a URL: one
 * foreign value, a scheme-relative `//host`, any other scheme, or markup, a quote or a space in
 * the value keeps the field scored in full. These rows hold on every wp-admin screen, whatever
 * its capability: every screen carries the fields, and the guard is the value's shape, not the
 * screen.
 *
 * **The profile form** (`action=update` posted to a user-edit screen): the website, biography and
 * names, read from the body (`edit_user()`), skip the lists for their kind. WordPress refuses a
 * caller who may not edit that user before it reads a field.
 *
 * **List screen search** (a `GET` of a core wp-admin list screen): `s` from the query, for the
 * site search's rules ({@see FieldRuleLists::QUERY}), only for a user who holds the screen's
 * capabilities ({@see self::LIST_SCREENS}), so a subscriber's request to a screen WordPress
 * refuses them skips nothing. It needs no evidence that a page of the site built the request:
 * the list is the one a visitor's `s` skips on the front controller, so a link followed from
 * another site skips nothing a visitor's request does not.
 *
 * **Object ids.** The argument name `id` (an admin page's item) is a command name to 932350, and
 * a bulk action on users sends `users[]`, whose brackets the character-set rules count: each name
 * is skipped as a name on the screens that send it.
 */
final class SignedInFieldExclusion {

	/** Each session cookie's constant, by the scheme WordPress validates it under. */
	private const SESSION_COOKIES = array(
		'logged_in'   => 'LOGGED_IN_COOKIE',
		'secure_auth' => 'SECURE_AUTH_COOKIE',
		'auth'        => 'AUTH_COOKIE',
	);

	/** The rules the session cookies' format sets off. */
	private const SESSION_COOKIE_RULES = array( 942421 );

	/** The return address of every wp-admin form, a URL of the site with its query. */
	private const REFERER_FIELDS = array(
		'_wp_http_referer'          => array( 920230, 920273, 931130, 932200, 932235, 932236, 932370, 942120, 942130, 942200, 942260, 942430, 942431, 942432, 942440 ),
		'wp_http_referer'           => array( 920230, 920273, 931130, 932200, 932235, 932236, 932370, 942120, 942130, 942200, 942260, 942430, 942431, 942432, 942440 ),
		// The page a post or user screen was opened from, and the referer the edit screen keeps.
		'_wp_original_http_referer' => array( 920273, 931130, 932235, 932236, 942120, 942430, 942431, 942432 ),
		'referredby'                => array( 920273, 931130, 932235, 932236, 942120, 942430, 942431, 942432 ),
	);

	/**
	 * A URL as a browser sends it and WordPress echoes it back (`wp_referer_field()` writes the
	 * request URI, the other fields carry the `Referer` header): printable ASCII, without what a
	 * browser percent-encodes in an http(s) URL (whitespace, `"`, `<`, `>`, `` ` ``, `{`, `}`,
	 * letters outside ASCII; `'` in the query, and a wp-admin path holds none) or turns into `/`
	 * (`\`). What the field skips is then a URL's own syntax; an attack sent raw keeps the field
	 * scored in full, and one sent encoded reaches WordPress as inert text.
	 */
	private const URL_AS_SENT = '#^[!\#$%&()*+,\-./0-9:;=?@A-Z\[\]^_a-z|~]+$#D';

	/** The profile form's fields, read from the body by `edit_user()`, and its submit button. */
	private const PROFILE_FIELDS = array(
		'email'        => array( RequestRoute::SOURCE_BODY, array( 920273 ) ),
		'submit'       => array( RequestRoute::SOURCE_BODY, array( 920273 ) ),
		'url'          => array( RequestRoute::SOURCE_BODY, FieldRuleLists::URL ),
		'description'  => array( RequestRoute::SOURCE_BODY, FieldRuleLists::PROSE ),
		'first_name'   => array( RequestRoute::SOURCE_BODY, FieldRuleLists::PERSON ),
		'last_name'    => array( RequestRoute::SOURCE_BODY, FieldRuleLists::PERSON ),
		'nickname'     => array( RequestRoute::SOURCE_BODY, FieldRuleLists::PERSON ),
		'display_name' => array( RequestRoute::SOURCE_BODY, FieldRuleLists::PERSON ),
	);

	/**
	 * The screens whose links name the object they act on `id`, relative to the admin URL
	 * ({@see RequestRoute::is_admin_script()}).
	 */
	private const ID_SCREENS = array( 'admin.php', 'admin-ajax.php', 'edit.php', 'users.php' );

	/** The argument name of those screens, read from `$_REQUEST` or either source by the screen's handler. */
	private const ID_NAMES = array(
		'id' => array( RequestRoute::SOURCE_BOTH, array( 932350 ) ),
	);

	private const USERS_SCREEN = 'users.php';

	/** The users list's bulk action selection (`$_REQUEST['users']`). */
	private const USERS_NAMES = array(
		'users[]' => array( RequestRoute::SOURCE_BOTH, array( 920273, 921220, 942432 ) ),
	);

	/**
	 * The rules a profile's urlencoded body sets off: a letter outside ASCII (920272), and from
	 * level 4 the encoding itself (`%`, `+`) of any ordinary form (920273). Each field is still read.
	 */
	private const PROFILE_BODY_RULES = array( 920272, 920273 );

	/**
	 * The core wp-admin screens with a search box, relative to the admin URL
	 * ({@see RequestRoute::is_admin_script()}), each with the capabilities the screen refuses
	 * a caller without (every one of them is required). The
	 * posts and terms lists take their post type's or taxonomy's capability, which is not
	 * registered yet at `plugins_loaded`: the row requires the one of the core types and of
	 * every type that keeps the default capability type (`edit_posts`, `manage_categories`),
	 * and `edit_pages` too on the pages list ({@see self::PAGES_LIST_CAPS}).
	 */
	private const LIST_SCREENS = array(
		'edit.php'                 => array( 'edit_posts' ),
		'upload.php'               => array( 'upload_files' ),
		'edit-comments.php'        => array( 'edit_posts' ),
		'edit-tags.php'            => array( 'manage_categories' ),
		'users.php'                => array( 'list_users' ),
		'plugins.php'              => array( 'activate_plugins' ),
		'link-manager.php'         => array( 'manage_links' ),
		'export-personal-data.php' => array( 'export_others_personal_data' ),
		'erase-personal-data.php'  => array( 'erase_others_personal_data', 'delete_users' ),
	);

	/**
	 * The network admin's screens with a search box, relative to the network admin URL
	 * ({@see RequestRoute::is_network_admin_script()}), each with the capabilities it requires.
	 */
	private const NETWORK_LIST_SCREENS = array(
		'sites.php'       => array( 'manage_sites' ),
		'users.php'       => array( 'manage_network_users' ),
		'themes.php'      => array( 'manage_network_themes' ),
		'plugins.php'     => array( 'manage_network_plugins', 'activate_plugins' ),
		'site-users.php'  => array( 'manage_sites' ),
		'site-themes.php' => array( 'manage_sites' ),
	);

	/** The posts list's script, and what its pages list (`post_type=page` in any copy) requires besides. */
	private const POSTS_LIST = 'edit.php';

	private const PAGES_LIST_CAPS = array( 'edit_pages' );

	/**
	 * A list screen's search term, from the query (`upload.php` reads `$_REQUEST`, so a body copy
	 * withdraws the row).
	 */
	private const LIST_SEARCH_FIELDS = array(
		's' => array( RequestRoute::SOURCE_QUERY, FieldRuleLists::QUERY ),
	);

	/** @var Request */
	private $request;

	/** @var RuleExclusionSet|null */
	private $resolved;

	/** @var RuleExclusionSet|null */
	private $session_cookies;

	public function __construct( Request $request ) {
		$this->request = $request;
	}

	/**
	 * What rule `$rule_id` leaves out of this request.
	 *
	 * @return array{fields: list<string>, names: list<string>, members: array<string, list<array{0: string, 1: string|null}>>}
	 */
	public function for_rule( int $rule_id ): array {
		if ( 0 === WafExemptions::signed_in_user() ) {
			return RuleExclusionSet::none();
		}

		if ( null === $this->resolved ) {
			$this->resolved = $this->resolve();
		}
		$excluded = $this->resolved->for_rule( $rule_id );

		if ( in_array( $rule_id, self::SESSION_COOKIE_RULES, true ) ) {
			// Validated only once a rule that needs it runs: at PL4 alone.
			if ( null === $this->session_cookies ) {
				$this->session_cookies = $this->resolve_session_cookies();
			}
			$excluded = RuleExclusionSet::merge( $excluded, $this->session_cookies->for_rule( $rule_id ) );
		}

		return $excluded;
	}

	/** The rows whose route the request meets, for a signed-in user. */
	private function resolve(): RuleExclusionSet {
		$set = new RuleExclusionSet();

		if ( $this->is_admin_screen() ) {
			foreach ( self::REFERER_FIELDS as $name => $rule_ids ) {
				if ( $this->every_copy_is_own_url( $name ) ) {
					$set->field( $name, $rule_ids );
				}
			}
		}

		$path = $this->request->get_path();
		if ( $this->is_one_of( $path, self::ID_SCREENS ) ) {
			$set->names_read( $this->request, self::ID_NAMES );
		}
		if ( RequestRoute::is_admin_script( $path, self::USERS_SCREEN ) ) {
			$set->names_read( $this->request, self::USERS_NAMES );
		}

		$method = $this->request->get_method();
		if ( 'POST' === $method && RequestRoute::is_profile_update( $this->request ) ) {
			$set->fields_read( $this->request, self::PROFILE_FIELDS )->form_body( $this->request, self::PROFILE_BODY_RULES );
		} elseif ( 'GET' === $method && $this->may_search_list( $path ) ) {
			$set->fields_read( $this->request, self::LIST_SEARCH_FIELDS );
		}

		return $set;
	}

	/**
	 * Whether the path is a list screen ({@see self::LIST_SCREENS}, {@see self::NETWORK_LIST_SCREENS})
	 * and the signed-in user holds every capability the screen requires before it reads the search.
	 */
	private function may_search_list( string $path ): bool {
		$caps = $this->list_screen_caps( $path );
		if ( null === $caps ) {
			return false;
		}

		$user = WafExemptions::signed_in_user();
		foreach ( $caps as $capability ) {
			if ( ! user_can( $user, $capability ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The capabilities the list screen at the path requires, or null when the path is no list screen.
	 *
	 * @return list<string>|null
	 */
	private function list_screen_caps( string $path ): ?array {
		foreach ( self::LIST_SCREENS as $script => $caps ) {
			if ( RequestRoute::is_admin_script( $path, $script ) ) {
				return self::POSTS_LIST === $script && $this->lists_pages()
					? array_merge( $caps, self::PAGES_LIST_CAPS )
					: $caps;
			}
		}

		foreach ( self::NETWORK_LIST_SCREENS as $script => $caps ) {
			if ( RequestRoute::is_network_admin_script( $path, $script ) ) {
				return $caps;
			}
		}

		return null;
	}

	/**
	 * Whether the path is one of the admin scripts ({@see RequestRoute::is_admin_script()}).
	 *
	 * @param string[] $scripts Relative to the admin URL.
	 */
	private function is_one_of( string $path, array $scripts ): bool {
		foreach ( $scripts as $script ) {
			if ( RequestRoute::is_admin_script( $path, $script ) ) {
				return true;
			}
		}

		return false;
	}

	/** Whether any copy of `post_type` the request carries names the pages list. */
	private function lists_pages(): bool {
		foreach ( $this->request->args()->args() as $item ) {
			if ( 'post_type' === $item['name'] && 'page' === $item['value'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the path lies under a dashboard WordPress addresses for this request: this site's
	 * admin URL, and on a network the network and user dashboards'.
	 */
	private function is_admin_screen(): bool {
		return RequestRoute::is_under_dashboard( $this->request->get_path() );
	}

	/**
	 * Whether the request carries `$name`, and every copy of it the rules read is a path of
	 * this site (one leading `/`) or an http(s) URL on one of its hosts.
	 */
	private function every_copy_is_own_url( string $name ): bool {
		$sent = false;
		foreach ( $this->request->args()->args() as $item ) {
			if ( $name !== $item['name'] ) {
				continue;
			}
			if ( ! $this->is_own_url( $item['value'] ) ) {
				return false;
			}
			$sent = true;
		}

		return $sent;
	}

	/**
	 * A path of this site (one `/`, not `//` or `/\\`, which browsers read as another host), or
	 * an http(s) URL whose authority is a bare host and port of this site: no user part and no
	 * backslash, on which PHP and browsers disagree about the host. Either way written as a
	 * browser sends a URL ({@see self::URL_AS_SENT}), so markup, quotes or spaces after the
	 * leading `/` keep the field scored.
	 */
	private function is_own_url( string $url ): bool {
		if ( 1 !== preg_match( self::URL_AS_SENT, $url ) ) {
			return false;
		}

		if ( 1 === preg_match( '#^/(?![/\\\\])#', $url ) ) {
			return true;
		}

		return 1 === preg_match( '#^https?://[^/\\\\@?\#]+(?:[/?\#]|$)#i', $url ) && WafExemptions::names_own_host( $this->request, $url );
	}

	/**
	 * Every session cookie WordPress accepts under its own scheme for the signed-in user.
	 * `logged_in` is the one {@see WafExemptions::signed_in_user()} already validated.
	 */
	private function resolve_session_cookies(): RuleExclusionSet {
		$set  = new RuleExclusionSet();
		$user = WafExemptions::signed_in_user();
		if ( 0 === $user ) {
			return $set;
		}

		foreach ( self::SESSION_COOKIES as $scheme => $constant ) {
			if ( ! defined( $constant ) ) {
				continue;
			}

			$name = (string) constant( $constant );
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared byte for byte with what WordPress validates, never stored or printed.
			$value = $_COOKIE[ $name ] ?? null;
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}

			$owner = 'logged_in' === $scheme ? $user : wp_validate_auth_cookie( $value, $scheme );
			if ( $user === $owner ) {
				$set->cookie( $name, $value, self::SESSION_COOKIE_RULES );
			}
		}

		return $set;
	}
}
