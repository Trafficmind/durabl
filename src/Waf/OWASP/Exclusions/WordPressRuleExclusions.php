<?php
namespace Durabl\Plugin\Waf\OWASP\Exclusions;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * Request arguments WordPress fills with rich content, left out of the rules ordinary content
 * sets off ({@see FieldRuleLists::CONTENT}): block markup, HTML, code samples and prose set off
 * rules of every kind (941 on the editor's own markup, 942 on "order by" or a `--` separator,
 * 932 on a block's JSON attributes), while WordPress stores the content through prepared
 * statements and filters it (kses) for a user without `unfiltered_html`. Every other rule still
 * reads it, so a whole injection, a command line after a separator, a traversal or PHP code in a
 * shortcode or block attribute is scored as anyone's; command substitution, obfuscated shell, a
 * remote URL and SQL fragments are not, since the listed rules that catch them fire on ordinary
 * content too. The excluded arguments follow the OWASP CRS WordPress Rule
 * Exclusions Plugin (Apache-2.0); see ../LICENSE.
 *
 * An exclusion applies only to a signed-in user — a `logged_in` cookie that
 * `wp_validate_auth_cookie()` accepts — who holds the capability the screen behind it
 * requires, on a request a page of the site built ({@see WafExemptions::is_first_party_request()}).
 * `unfiltered_html` is not required: the block editor's own markup (`<!-- wp:… -->`, an
 * `<img>`, a `style`) scores on the XSS rules, so without it no author or contributor could
 * save a post, and for a user who lacks it WordPress filters the saved content itself
 * (kses), as the CRS WordPress plugin assumes. The path and the `action`
 * argument are the client's to choose, so on their own
 * they would turn the rules off for any anonymous request that named an editor route;
 * the presence of a cookie is not enough either, since its name is the client's too, and
 * a valid one also rides on a link another site hands the editor.
 *
 * The editor's helper fields (a title, an excerpt, a slug, an image's alternative text, a term's
 * name, a caption, a link to preview, the `id` of a block save)
 * are left out of the rules listed for each, under the same gate ({@see self::for_rule()}).
 * They are a table of their own, which {@see self::holds_editor_capability()} does not read:
 * a route that only names a helper field does not lift the request into the trusted tier.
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

	/** The tag collection, where POST creates a tag (the route as dispatched, no trailing slash). */
	private const REST_TAG_COLLECTION = '/wp/v2/tags';

	/**
	 * The admin scripts behind the non-REST exclusions, relative to the admin URL
	 * ({@see RequestRoute::is_admin_script()}).
	 */
	private const ADMIN_POST    = 'post.php';
	private const ADMIN_COMMENT = 'comment.php';
	private const ADMIN_AJAX    = 'admin-ajax.php';
	private const ASYNC_UPLOAD  = 'async-upload.php';

	/** The block editor's link previews: the URL it was handed, and the route under plain permalinks. */
	private const REST_PREVIEW_ROUTE_REGEX = '/(?:wp-block-editor/v1/url-details|oembed/1\.0/proxy)/?$';

	private const PREVIEW_FIELDS = array(
		'url'        => array( RequestRoute::SOURCE_QUERY, array( 920273, 931130, 932190, 942431, 942432 ) ),
		'rest_route' => array( RequestRoute::SOURCE_BOTH, array( 920273, 942432 ) ),
	);

	/**
	 * The rules that leave the classic editor's and the autosave's urlencoded body out, raw and
	 * argument by argument ({@see RuleExclusionSet::form_fields()}): 920272, the byte range rule,
	 * which every field of a translated admin or a site written outside ASCII sets off (the submit
	 * box's labels, a protected post's password, an audio file's ID3 data, a custom field's name,
	 * a custom taxonomy's placeholder) and which catches no attack the other rules miss. The CRS
	 * plugin removes it for the whole request (9507700, 9507710); here the argument names and
	 * every other rule are still read, and only under the helper fields' gate.
	 */
	private const TEXT_FORM_BODY_RULES = array( 920272 );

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
	 * The content arguments this request may leave out, resolved on first use.
	 *
	 * @var string[]|null
	 */
	private $content_args;

	/**
	 * What the editor's helper fields leave out, resolved on first use.
	 *
	 * @var RuleExclusionSet|null
	 */
	private $helper_fields;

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
	 * The editor's content arguments rule `$rule_id` leaves out on this request: none unless the
	 * rule is one ordinary content sets off ({@see FieldRuleLists::CONTENT}).
	 *
	 * @return string[]
	 */
	public function editor_content_excluded_args( int $rule_id ): array {
		if ( ! in_array( $rule_id, FieldRuleLists::CONTENT, true ) ) {
			return array();
		}

		if ( null === $this->content_args ) {
			$excluded           = $this->excluded_args_by_route();
			$this->content_args = array() !== $excluded['args'] && $this->may_edit( $excluded['caps'] ) ? $excluded['args'] : array();
		}

		return $this->content_args;
	}

	/**
	 * What rule `$rule_id` leaves out of the editor's helper fields on this request.
	 *
	 * @return array{fields: list<string>, names: list<string>, members: array<string, list<array{0: string, 1: string|null}>>}
	 */
	public function for_rule( int $rule_id ): array {
		if ( null === $this->helper_fields ) {
			$set   = new RuleExclusionSet();
			$route = $this->helper_fields_by_route();
			if ( null !== $route && $this->may_edit( $route['caps'] ) ) {
				$set->fields_read( $this->request, $route['fields'] )->names_read( $this->request, $route['names'] )->form_body( $this->request, $route['body'] )->form_fields( $this->request, $route['body'] );
			}
			$this->helper_fields = $set;
		}

		return $this->helper_fields->for_rule( $rule_id );
	}

	/**
	 * Whether a request a page of the site built comes from a signed-in user who holds one of
	 * `$caps`.
	 *
	 * @param string[] $caps
	 */
	private function may_edit( array $caps ): bool {
		if ( array() === $caps || ! WafExemptions::is_first_party_request( $this->request ) ) {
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
	 * The editor's helper fields a route sends, each with the source WordPress reads it from and
	 * its rules, the rules its urlencoded body skips (raw and every argument of it), and the
	 * capabilities (any one suffices) of the screen that sends them.
	 *
	 * @return array{fields: array<string, array{0: string, 1: list<int>}>, names: array<string, array{0: string, 1: list<int>}>, body: list<int>, caps: string[]}|null
	 */
	private function helper_fields_by_route(): ?array {
		$path    = $this->request->get_path();
		$action  = $this->action();
		$title   = array( RequestRoute::SOURCE_BODY, FieldRuleLists::TITLE );
		$excerpt = array( RequestRoute::SOURCE_BODY, FieldRuleLists::PROSE );
		$slug    = array( RequestRoute::SOURCE_BODY, FieldRuleLists::SLUG );
		$letters = array( RequestRoute::SOURCE_BODY, FieldRuleLists::LETTERS );
		$tags    = array( RequestRoute::SOURCE_BODY, FieldRuleLists::TAGS );

		if ( $this->is_admin_script( $path, self::ADMIN_POST ) && 1 === preg_match( '/^(?:edit|editpost)$/', $action ) ) {
			// The edit screen also sends the slug box, decoded (`editable_slug`) and sent while
			// hidden, a media item's alternative text, the tag box's names, the submit box's
			// labels and the new category placeholder in the admin's language, and the custom
			// fields' values.
			$fields = array(
				'post_title'               => $title,
				'excerpt'                  => $excerpt,
				'post_name'                => $slug,
				'_wp_attachment_image_alt' => $title,
				'tax_input[post_tag]'      => $tags,
				'newtag[post_tag]'         => $tags,
				'original_publish'         => $letters,
				'save'                     => $letters,
				'publish'                  => $letters,
				'newcategory'              => $letters,
				'metavalue'                => $letters,
			);
			foreach ( $this->custom_field_values() as $name ) {
				$fields[ $name ] = $letters;
			}

			return array( 'body' => self::TEXT_FORM_BODY_RULES ) + self::helper_fields( $fields, array(), 'edit_posts', 'edit_pages' );
		}

		if ( $this->is_admin_script( $path, self::ADMIN_COMMENT ) && 'editedcomment' === $action ) {
			return self::helper_fields(
				array(
					'newcomment_author_url' => array( RequestRoute::SOURCE_BODY, FieldRuleLists::URL ),
					'newcomment_author'     => array( RequestRoute::SOURCE_BODY, FieldRuleLists::PERSON ),
				),
				array(),
				'moderate_comments'
			);
		}

		if ( $this->is_admin_script( $path, self::ASYNC_UPLOAD ) && 'upload-attachment' === $action ) {
			// The uploader's file name; core takes the name from the file itself.
			return self::helper_fields( array( 'name' => array( RequestRoute::SOURCE_BODY, array( 920273, 942432 ) ) ), array(), 'upload_files' );
		}

		if ( $this->is_admin_script( $path, self::ADMIN_AJAX ) ) {
			switch ( $action ) {
				case 'sample-permalink':
					return self::helper_fields( array( 'new_title' => $title ), array(), 'edit_posts', 'edit_pages' );
				case 'heartbeat':
					return array( 'body' => self::TEXT_FORM_BODY_RULES ) + self::helper_fields(
						array(
							'data[wp_autosave][post_title]' => $title,
							'data[wp_autosave][excerpt]'   => $excerpt,
							'data[wp_autosave][post_name]' => $slug,
						),
						array(),
						'edit_posts',
						'edit_pages'
					);
				case 'save-attachment':
					return self::helper_fields(
						array( 'changes[caption]' => array( RequestRoute::SOURCE_BOTH, array( 920272, 920273, 942200, 942460 ) ) ),
						array(),
						'upload_files'
					);
			}

			return null;
		}

		if ( null !== $this->rest_route_groups( self::REST_PREVIEW_ROUTE_REGEX ) ) {
			return self::helper_fields( self::PREVIEW_FIELDS, array(), 'edit_posts' );
		}

		// A block save's title, excerpt and slug, and the post `id` it names, a command name to 932350.
		$content = $this->excluded_args_by_route();
		$groups  = $this->rest_route_groups( self::REST_CONTENT_ROUTE_REGEX );
		$id      = array( 'json.id' => array( RequestRoute::SOURCE_BOTH, array( 932350 ) ) );
		if ( null !== $groups && in_array( $groups[1], array( 'tags', 'categories' ), true ) ) {
			// The name of a term the editor's tag or category field creates. WordPress creates a tag
			// with the taxonomy's `assign_terms` (`edit_posts`) alone, a category only with its
			// `edit_terms`; it updates a term only with `edit_terms` and deletes one only with
			// `delete_terms` (both `manage_categories` for tags and categories).
			$name = array( 'json.name' => array( RequestRoute::SOURCE_BOTH, FieldRuleLists::TITLE ) );

			return $this->creates_tag()
				? self::helper_fields( $name, $id, 'edit_posts', 'manage_categories' )
				: self::helper_fields( $name, $id, 'manage_categories' );
		}

		if ( array() !== $content['args'] && null !== $groups ) {
			return self::helper_fields(
				array(
					'json.title'   => array( RequestRoute::SOURCE_BOTH, FieldRuleLists::TITLE ),
					'json.excerpt' => array( RequestRoute::SOURCE_BOTH, FieldRuleLists::PROSE ),
					'json.slug'    => array( RequestRoute::SOURCE_BOTH, FieldRuleLists::SLUG ),
				),
				$id,
				...$content['caps']
			);
		}

		return null;
	}

	/**
	 * The names of the custom fields' values the edit screen posts, exactly as sent
	 * (`meta[<meta id>][value]`, one per field the post holds).
	 *
	 * @return list<string>
	 */
	private function custom_field_values(): array {
		$names = array();
		foreach ( $this->request->args()->args_post() as $arg ) {
			if ( 1 === preg_match( '/^meta\[[1-9][0-9]*\]\[value\]\z/', $arg['name'] ) ) {
				$names[] = $arg['name'];
			}
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * A route's helper fields, the argument names it leaves out, and the capabilities, any one
	 * of which unlocks them; its urlencoded body is read in full.
	 *
	 * @param array<string, array{0: string, 1: list<int>}> $fields
	 * @param array<string, array{0: string, 1: list<int>}> $names
	 * @param string                                       ...$caps
	 * @return array{fields: array<string, array{0: string, 1: list<int>}>, names: array<string, array{0: string, 1: list<int>}>, body: list<int>, caps: string[]}
	 */
	private static function helper_fields( array $fields, array $names, string ...$caps ): array {
		return array(
			'fields' => $fields,
			'names'  => $names,
			'body'   => array(),
			'caps'   => $caps,
		);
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

			case 'parse-embed':
				// The embed block's own shortcode (`[embed]https://…[/embed]`), previewed as the author types.
				return self::excluded( array( 'shortcode' ), 'edit_posts' );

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

	/**
	 * Whether the REST server runs a tag creation: the method it dispatches after any override is
	 * POST and the route is the tag collection itself, not one tag's route, where POST updates.
	 */
	private function creates_tag(): bool {
		return 'POST' === RequestRoute::rest_method( $this->request )
			&& self::REST_TAG_COLLECTION === WafExemptions::rest_route( $this->request );
	}

	/** Whether the path is exactly this site's admin script ({@see RequestRoute::is_admin_script()}). */
	private function is_admin_script( string $path, string $script ): bool {
		return RequestRoute::is_admin_script( $path, $script );
	}

	/** The `action` WordPress dispatches on ({@see RequestRoute::action()}). */
	private function action(): string {
		return RequestRoute::action( $this->request );
	}
}
