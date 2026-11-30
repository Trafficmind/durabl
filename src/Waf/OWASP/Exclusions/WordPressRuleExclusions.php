<?php
namespace Durabl\Plugin\Waf\OWASP\Exclusions;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * Request arguments WordPress fills with rich content, excluded from the CRS checks.
 * The excluded arguments follow the OWASP CRS WordPress Rule Exclusions Plugin
 * (Apache-2.0); see ../LICENSE.
 *
 * An exclusion applies only to a signed-in user — a `logged_in` cookie that
 * `wp_validate_auth_cookie()` accepts — who holds the capability the screen behind it
 * requires, on a request a page of the site built ({@see WafExemptions::is_first_party_request()}).
 * `unfiltered_html` is not required: the block editor's own markup (`<!-- wp:… -->`, an
 * `<img>`, a `style`) scores on the XSS rules, so without it no author or contributor could
 * save a post, and for a user who lacks it WordPress filters the saved content itself
 * (kses), as the CRS WordPress plugin assumes. The path and the `action`
 * argument are the client's to choose, so on their own
 * they turned the XSS rules off for any anonymous request that named an editor route;
 * the presence of a cookie is not enough either, since its name is the client's too, and
 * a valid one also rides on a link another site hands the editor.
 */
class WordPressRuleExclusions {

	/**
	 * REST endpoints that accept rich content authored in the block editor.
	 */
	private const REST_CONTENT_ARGS = array(
		'content',
		'json.content',
		'content.raw',
		'json.content.raw',
	);

	private const REST_CONTENT_ROUTE_REGEX = '/wp/v[0-9]+/(navigation|pages|posts|blocks|widgets|widget-types|categories|tags|template-parts|templates)(?:/|$)';

	private const REST_BATCH_ROUTE_REGEX = '/batch/v1/?$';

	/** The admin screens behind the non-REST exclusions, relative to the site URL. */
	private const ADMIN_POST    = '/wp-admin/post.php';
	private const ADMIN_COMMENT = '/wp-admin/comment.php';
	private const ADMIN_AJAX    = '/wp-admin/admin-ajax.php';

	/**
	 * The rules a header exclusion applies to, and the header each leaves out. CRS lists
	 * `x-http-method-override` among the restricted headers (920450), and WordPress's own
	 * `api-fetch` sends every PUT, PATCH and DELETE of the block editor as a POST carrying it.
	 */
	private const HEADER_RULES = array( 920450 => self::METHOD_OVERRIDE_HEADER );

	private const METHOD_OVERRIDE_HEADER = 'x-http-method-override';

	/** The methods `api-fetch` sends through the override. */
	private const OVERRIDDEN_METHODS = array( 'PUT', 'PATCH', 'DELETE' );

	/** @var Request */
	private $request;

	/**
	 * Whether the method override is the block editor's, resolved on first use.
	 *
	 * @var bool|null
	 */
	private $editor_method_override;

	public function __construct( Request $request ) {
		$this->request = $request;
	}

	/**
	 * Resolve request arguments excluded from CRS checks for editor content.
	 *
	 * @return string[]
	 */
	public function editor_content_excluded_args(): array {
		$excluded = $this->excluded_args_by_route();

		if ( array() === $excluded['args'] || ! WafExemptions::is_first_party_request( $this->request ) ) {
			return array();
		}

		$user_id = WafExemptions::signed_in_user();
		if ( 0 === $user_id ) {
			return array();
		}

		foreach ( $excluded['caps'] as $capability ) {
			if ( user_can( $user_id, $capability ) ) {
				return $excluded['args'];
			}
		}

		return array();
	}

	/**
	 * The lowercase header names rule `$rule_id` leaves out: the method override the block
	 * editor sends, for that rule only and only on the editor's own request — a signed-in
	 * user's REST request that a page of the site built
	 * ({@see WafExemptions::is_first_party_request()}; `api-fetch` sends the override on REST
	 * requests only),
	 * every occurrence of the header naming PUT, PATCH or DELETE. The header item alone is left
	 * out; anyone else's override, another value or a request from elsewhere is scored as CRS
	 * scores it.
	 *
	 * @return list<string>
	 */
	public function excluded_headers( int $rule_id ): array {
		if ( ! isset( self::HEADER_RULES[ $rule_id ] ) ) {
			return array();
		}

		if ( null === $this->editor_method_override ) {
			$this->editor_method_override = $this->is_editor_method_override();
		}

		return $this->editor_method_override ? array( self::HEADER_RULES[ $rule_id ] ) : array();
	}

	private function is_editor_method_override(): bool {
		$values = array();
		foreach ( $this->request->args()->headers() as $header ) {
			if ( self::METHOD_OVERRIDE_HEADER === strtolower( $header['name'] ) ) {
				$values[] = strtoupper( trim( $header['value'] ) );
			}
		}

		return array() !== $values
			&& array() === array_diff( $values, self::OVERRIDDEN_METHODS )
			&& ! in_array( WafExemptions::rest_route( $this->request ), array( null, '' ), true )
			&& WafExemptions::is_first_party_request( $this->request )
			&& 0 !== WafExemptions::signed_in_user();
	}

	/**
	 * Whether the request is an editor request sent by a signed-in user who holds the
	 * capability of that route: the identity the trusted body-limit tier is for
	 * ({@see \Durabl\Plugin\Http\InspectionLimits}). The route table is the one the
	 * argument exclusions use, plus the two editor routes that exclude no argument (the
	 * REST batch endpoint and the Customizer save). A signed-in user without the capability,
	 * and everyone anonymous, stay in the default tier.
	 */
	public function holds_editor_capability(): bool {
		$caps = $this->editor_route_capabilities();

		if ( array() === $caps ) {
			return false;
		}

		$user_id = WafExemptions::signed_in_user();
		if ( 0 === $user_id ) {
			return false;
		}

		foreach ( $caps as $capability ) {
			if ( user_can( $user_id, $capability ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The capabilities (any one suffices) of the editor route the request addresses.
	 *
	 * @return string[]
	 */
	private function editor_route_capabilities(): array {
		$caps = $this->excluded_args_by_route()['caps'];
		if ( array() !== $caps ) {
			return $caps;
		}

		$path = $this->request->get_path();

		if ( $this->is_admin_script( $path, self::ADMIN_AJAX ) && 'customize_save' === $this->action() ) {
			return array( 'customize' );
		}

		if ( null !== $this->rest_route_groups( self::REST_BATCH_ROUTE_REGEX ) ) {
			return array( 'edit_posts' );
		}

		return array();
	}

	/**
	 * The arguments a route excludes and the capabilities (any one suffices) of the screen
	 * that sends them.
	 *
	 * @return array{args: string[], caps: string[]}
	 */
	private function excluded_args_by_route(): array {
		$path   = $this->request->get_path();
		$action = $this->action();

		if ( $this->is_admin_script( $path, self::ADMIN_POST ) && 1 === preg_match( '/^(?:edit|editpost)$/', $action ) ) {
			return self::excluded( array( 'content' ), 'edit_posts', 'edit_pages' );
		}

		if ( $this->is_admin_script( $path, self::ADMIN_COMMENT ) ) {
			return self::excluded( array( 'content' ), 'moderate_comments' );
		}

		if ( $this->is_admin_script( $path, self::ADMIN_AJAX ) ) {
			return $this->admin_ajax_excluded_args( $action );
		}

		$groups = $this->rest_route_groups( self::REST_CONTENT_ROUTE_REGEX );
		switch ( null === $groups ? '' : $groups[1] ) {
			case 'posts':
			case 'blocks':
				return self::excluded( self::REST_CONTENT_ARGS, 'edit_posts' );
			case 'pages':
				return self::excluded( self::REST_CONTENT_ARGS, 'edit_pages' );
			case 'navigation':
			case 'templates':
			case 'template-parts':
				return self::excluded( self::REST_CONTENT_ARGS, 'edit_theme_options' );
			case 'widgets':
			case 'widget-types':
				return self::excluded( array( 'instance.raw.text', 'json.instance.raw.text' ), 'edit_theme_options' );
			case 'categories':
			case 'tags':
				return self::excluded( array( 'description', 'json.description' ), 'manage_categories' );
		}

		return self::excluded( array() );
	}

	/**
	 * Resolve admin-ajax arguments excluded for rich editor workflows.
	 *
	 * @return array{args: string[], caps: string[]}
	 */
	private function admin_ajax_excluded_args( string $action ): array {
		switch ( $action ) {
			case 'replyto-comment':
				return self::excluded( array( 'content' ), 'moderate_comments' );

			case 'heartbeat':
				return self::excluded(
					array(
						'data.wp_autosave.content',
					),
					'edit_posts',
					'edit_pages'
				);

			case 'send-attachment-to-editor':
				return self::excluded( array( 'html' ), 'upload_files' );

			case 'add-tag':
				return self::excluded( array( 'description' ), 'manage_categories' );

			case 'edit-theme-plugin-file':
				return self::excluded( array( 'newcontent' ), 'edit_themes', 'edit_plugins' );

			case 'save-widget':
			case 'update-widget':
				return self::excluded( array( 'widget-text.*.text' ), 'edit_theme_options' );
		}

		return self::excluded( array() );
	}

	/**
	 * An exclusion: the arguments and the capabilities, any one of which unlocks them.
	 *
	 * @param string[] $args
	 * @param string   ...$caps
	 * @return array{args: string[], caps: string[]}
	 */
	private static function excluded( array $args, string ...$caps ): array {
		return array(
			'args' => $args,
			'caps' => $caps,
		);
	}

	/**
	 * The groups of `$route_regex` over the REST route WordPress dispatches
	 * ({@see WafExemptions::rest_route()}, the one reading of it the WAF has), or null when
	 * the request reaches no such route. A `rest_route` the client sends wins over the path
	 * (`/wp-json/wp/v2/posts?rest_route=/other/v1/x` runs `/other/v1/x`), only the front
	 * controller dispatches (`/wp-login.php/wp-json/wp/v2/posts` reaches another script
	 * through PATH_INFO) and the path form exists only under pretty permalinks.
	 *
	 * @return string[]|null
	 */
	private function rest_route_groups( string $route_regex ): ?array {
		$route = WafExemptions::rest_route( $this->request );

		return null !== $route && 1 === preg_match( '#^' . $route_regex . '#', $route, $groups ) ? $groups : null;
	}

	/** Whether the path is exactly the admin script under this site's URL. */
	private function is_admin_script( string $path, string $script ): bool {
		return self::url_path( site_url() ) . $script === $path;
	}

	/** A URL's path without its trailing slash; `''` for the root. */
	private static function url_path( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );

		return is_string( $path ) ? rtrim( $path, '/' ) : '';
	}

	/**
	 * The `action` WordPress dispatches on: `$_REQUEST` order, the body's over the query's.
	 * When both are present and differ, none — an exclusion keyed on one while WordPress
	 * runs the other would relax the rules for a handler they were not written for.
	 */
	private function action(): string {
		$query = $this->request->get_query_arg( 'action' );
		$body  = $this->request->get_body_arg( 'action' );

		if ( null !== $query && null !== $body && $query !== $body ) {
			return '';
		}

		$action = null !== $body ? $body : $query;

		return is_string( $action ) ? $action : '';
	}
}
