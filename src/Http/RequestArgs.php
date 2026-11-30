<?php
namespace Durabl\Plugin\Http;

defined( 'ABSPATH' ) || exit;

/**
 * The request as the WAF's rules see it: the collections CRS names (ARGS, ARGS_NAMES,
 * REQUEST_COOKIES, REQUEST_HEADERS, FILES, the XML text, the decoded path), built from
 * what WordPress and plugins will actually read rather than from what PHP happened to parse.
 *
 * - The query string and an urlencoded body are parsed with every occurrence kept and
 *   every name as sent (PHP keeps the last `a=` and rewrites `a.b` to `a_b`), and an
 *   urlencoded body is parsed whatever the method — WordPress reads PUT, PATCH and DELETE
 *   bodies itself.
 * - A JSON body yields its leaves (`json.<path>`), by its content type and also by its
 *   content, so a JSON document sent as `text/plain` — which a plugin reading
 *   `php://input` consumes all the same — is inspected as one.
 * - An XML body yields its text and attribute values, entities decoded, through a
 *   linear scanner — never an XML parser, so no entity expansion and no external fetch.
 * - Every header occurrence is kept, case variants included.
 *
 * Built once, on first use, by {@see Request::args()}: only the OWASP engine reads it,
 * so a request it does not inspect pays nothing. Building stops collecting at the
 * argument limit ({@see InspectionLimits}), which bounds its cost on hostile input.
 */
final class RequestArgs {

	/**
	 * XML text and attribute items one body may hold: IXR's own element limit
	 * (`xmlrpc_element_limit`, 30,000), so no call WordPress would parse is refused.
	 */
	private const MAX_XML_ITEMS = 30000;

	/** The bytes `trim()` strips: the padding a reader skips before a document. */
	private const BLANK = " \t\n\r\0\x0B";

	const SOURCE_QUERY  = 'query';
	const SOURCE_BODY   = 'body';
	const SOURCE_JSON   = 'json';
	const SOURCE_COOKIE = 'cookie';
	const SOURCE_HEADER = 'header';
	const SOURCE_XML    = 'xml';
	const SOURCE_FILE   = 'file';

	const BODY_NONE      = 'none';
	const BODY_FORM      = 'form';
	const BODY_JSON      = 'json';
	const BODY_XML       = 'xml';
	const BODY_TEXT      = 'text';
	const BODY_MULTIPART = 'multipart';
	const BODY_BINARY    = 'binary';

	/** Body kinds WordPress or a plugin parses into parameters; the body limit applies to them. */
	const PARAMETER_BEARING = array( self::BODY_FORM, self::BODY_JSON, self::BODY_XML, self::BODY_TEXT );

	/** Declared media types of a file body (the REST media upload); prefixes end with `/`. */
	private const BINARY_TYPES = array( 'image/', 'audio/', 'video/', 'application/octet-stream', 'application/pdf', 'application/zip' );

	/**
	 * The one body argument read as a nested form, and the `wc-ajax` action that sends it:
	 * WooCommerce's classic checkout sends its whole form as one `post_data` value, which
	 * `WC_AJAX::update_order_review()` runs through `parse_str()`.
	 */
	private const NESTED_FORM_ARG    = 'post_data';
	private const NESTED_FORM_ACTION = 'update_order_review';

	/** @var list<array{name:string, value:string, source:string}> */
	private $args_get = array();
	/** @var list<array{name:string, value:string, source:string}> */
	private $args_post = array();
	/** @var list<array{name:string, value:string, source:string}> */
	private $cookies = array();
	/** @var list<array{name:string, value:string, source:string}> */
	private $headers = array();
	/** @var list<array{name:string, value:string, source:string}> */
	private $xml = array();
	/** @var list<array{name:string, value:string, source:string}> */
	private $files = array();
	/** @var string */
	private $body_kind = self::BODY_NONE;
	/** @var bool */
	private $body_error = false;
	/** @var bool */
	private $encoded = false;
	/** @var int */
	private $count = 0;
	/** @var int */
	private $xml_items = 0;
	/** @var int */
	private $combined_size = 0;
	/** @var bool */
	private $args_overflow = false;
	/** @var int */
	private $max_args;
	/** @var array<string, array<string, bool>> Exact name/value pairs already collected, per argument collection. */
	private $seen = array();
	/** @var string */
	private $filename;
	/** @var bool Whether a body `post_data` is read as the form WooCommerce parses out of it. */
	private $nested_form = false;
	/** @var array<string, array<string, array<string, true>>> Raw pairs PHP renames, by collection, name PHP gives it and value key. */
	private $php_aliases = array();
	/** @var array<string, array<string, int|false>> The index a `[]` takes next, by collection and array path; false: not predictable. */
	private $php_next = array();

	/**
	 * Build the collections from a snapshot of the request.
	 *
	 * @param array{
	 *     get: array<mixed>, post: array<mixed>, files: array<mixed>, cookies: array<mixed>,
	 *     raw_query: string, path: string, headers: array<string|int, mixed>,
	 *     raw_body: string, truncated: bool, content_type: string, content_encoding: string, max_args: int
	 * } $input
	 */
	public function __construct( array $input ) {
		$this->max_args = $input['max_args'];
		$this->filename = rawurldecode( $input['path'] );
		// As `WC_AJAX` reads it: `$_GET['wc-ajax']`, case-sensitive, the last occurrence.
		$this->nested_form = self::NESTED_FORM_ACTION === ( $input['get']['wc-ajax'] ?? null );

		$this->collect_headers( $input['headers'] );

		if ( '' !== $input['raw_query'] ) {
			$this->parse_urlencoded( $input['raw_query'], self::SOURCE_QUERY, $this->args_get, true );
		}
		$this->collect_tree( $input['get'], '', self::SOURCE_QUERY, $this->args_get );

		$this->body_kind = self::classify_body( $input['raw_body'], $input['content_type'], $input['post'], $input['files'], $input['truncated'] );
		$this->encoded   = '' !== $input['raw_body']
			&& '' !== $input['content_encoding']
			&& 'identity' !== strtolower( trim( $input['content_encoding'] ) )
			&& in_array( $this->body_kind, self::PARAMETER_BEARING, true );

		if ( ! $this->encoded ) {
			$this->collect_body( $input['raw_body'] );
			$this->collect_tree( $input['post'], '', self::SOURCE_BODY, $this->args_post );
		}

		$this->collect_cookies( $input['cookies'] );
		$this->collect_files( $input['files'] );
	}

	/**
	 * `ARGS`: query and body arguments.
	 *
	 * @return list<array{name:string, value:string, source:string}>
	 */
	public function args(): array {
		return array_merge( $this->args_get, $this->args_post );
	}

	/**
	 * `ARGS_GET`.
	 *
	 * @return list<array{name:string, value:string, source:string}>
	 */
	public function args_get(): array {
		return $this->args_get;
	}

	/**
	 * `ARGS_POST`: form, urlencoded (any method) or JSON body arguments.
	 *
	 * @return list<array{name:string, value:string, source:string}>
	 */
	public function args_post(): array {
		return $this->args_post;
	}

	/**
	 * `REQUEST_COOKIES`, every occurrence, names as sent.
	 *
	 * @return list<array{name:string, value:string, source:string}>
	 */
	public function cookies(): array {
		return $this->cookies;
	}

	/**
	 * `REQUEST_HEADERS`, every occurrence, names as sent.
	 *
	 * @return list<array{name:string, value:string, source:string}>
	 */
	public function headers(): array {
		return $this->headers;
	}

	/**
	 * `XML:/*`: text and attribute values of an XML body, entities decoded.
	 *
	 * @return list<array{name:string, value:string, source:string}>
	 */
	public function xml(): array {
		return $this->xml;
	}

	/**
	 * `FILES`: client file names, with the field name as `name`.
	 *
	 * @return list<array{name:string, value:string, source:string}>
	 */
	public function files(): array {
		return $this->files;
	}

	/** `REQUEST_FILENAME`: the path, percent-decoded once, as WordPress routes it. */
	public function filename(): string {
		return $this->filename;
	}

	/** The body kind: one of the `BODY_*` constants. */
	public function body_kind(): string {
		return $this->body_kind;
	}

	/** Whether a JSON or XML body could not be read as one. */
	public function has_body_error(): bool {
		return $this->body_error;
	}

	/** Whether a parameter-bearing body is content-encoded (gzip, deflate, br, …); such a body is not parsed. */
	public function is_encoded(): bool {
		return $this->encoded;
	}

	/** Arguments, cookies and XML items collected (stops one past a limit). */
	public function count(): int {
		return $this->count + $this->xml_items;
	}

	/** Whether more arguments and cookies, or XML items, arrived than their limit collects. */
	public function args_overflow(): bool {
		return $this->args_overflow;
	}

	/** `ARGS_COMBINED_SIZE`: bytes of every argument name and value. */
	public function combined_size(): int {
		return $this->combined_size;
	}

	/**
	 * What the body is, by its declared type and, unless it is multipart or empty, by its
	 * content: a document that decodes as JSON, starts as XML or has the shape of a form is
	 * that whatever the client declared, so a type cannot hide a parameter-bearing body.
	 * A body cut at the inspection limit cannot decode, so it is judged by how it starts.
	 *
	 * @param array<mixed> $post
	 * @param array<mixed> $files
	 */
	public static function classify_body( string $raw_body, string $content_type, array $post, array $files, bool $truncated = false ): string {
		$type = strtolower( trim( explode( ';', $content_type, 2 )[0] ) );

		if ( 'multipart/form-data' === $type && '' === $raw_body ) {
			// PHP parsed it into `$_POST`/`$_FILES` and left no raw body. On any other method
			// PHP parses nothing and a plugin reads the raw body: it is judged by its content.
			return self::BODY_MULTIPART;
		}

		if ( '' === $raw_body ) {
			return array() !== $post || array() !== $files ? self::BODY_FORM : self::BODY_NONE;
		}

		if ( 'application/json' === $type || ( 0 === strpos( $type, 'application/' ) && '+json' === substr( $type, -5 ) ) ) {
			// `xmlrpc.php` reads its call from the raw body whatever type the client declares.
			return self::holds_xml_document( $raw_body ) ? self::BODY_XML : self::BODY_JSON;
		}
		if ( in_array( $type, array( 'application/xml', 'text/xml', 'application/soap+xml' ), true ) || '+xml' === substr( $type, -4 ) ) {
			return self::holds_json_document( $raw_body, $truncated ) ? self::BODY_JSON : self::BODY_XML;
		}
		if ( 'application/x-www-form-urlencoded' === $type ) {
			if ( self::holds_json_document( $raw_body, $truncated ) ) {
				return self::BODY_JSON;
			}

			return self::holds_xml_document( $raw_body ) ? self::BODY_XML : self::BODY_FORM;
		}

		$sniffed = self::sniff( $raw_body, $truncated );
		if ( null !== $sniffed ) {
			return $sniffed;
		}

		if ( strlen( $raw_body ) === strspn( $raw_body, self::BLANK ) ) {
			// Nothing but padding, which no file is: what follows a cut window is unknown, so
			// the body counts against the limit like any text.
			return self::BODY_TEXT;
		}

		foreach ( self::BINARY_TYPES as $binary ) {
			if ( 0 === strpos( $type, $binary ) ) {
				// A file body never starts with markup; a document that does is read as text
				// whatever its declared type (`xmlrpc.php` reads its call from the raw body).
				return '<' === substr( self::document_start( $raw_body ), 0, 1 ) ? self::BODY_TEXT : self::BODY_BINARY;
			}
		}

		// `WP_REST_Request::parse_body_params()` reads a body with no usable Content-Type as
		// a form, whatever shape its pairs have.
		return '' === $type || false === strpos( $type, '/' ) ? self::BODY_FORM : self::BODY_TEXT;
	}

	/**
	 * Whether the body is a JSON document whatever type it declares: a plugin can decode the
	 * raw body under a form or an XML type as well.
	 */
	private static function holds_json_document( string $raw_body, bool $truncated ): bool {
		$first = substr( ltrim( $raw_body ), 0, 1 );

		return ( '{' === $first || '[' === $first ) && self::BODY_JSON === self::sniff( $raw_body, $truncated );
	}

	/**
	 * Whether the body is an XML document whatever type it declares: it starts as one, or
	 * `IXR_Message::parse()` reads it as an XML-RPC message ({@see self::ixr_root()}).
	 */
	private static function holds_xml_document( string $raw_body ): bool {
		$markup = self::document_start( $raw_body );

		return 0 === strpos( $markup, '<?xml' )
			|| 0 === strpos( $markup, '<methodCall' )
			|| 0 === stripos( $markup, '<!DOCTYPE' )
			|| in_array( self::ixr_root( $raw_body ), array( '<methodCall', '<methodResponse', '<fault' ), true );
	}

	/**
	 * The root tag `IXR_Message::parse()` sees. `xmlrpc.php` trims the body; IXR then cuts the
	 * first `<?xml … ?>` out of the first 100 bytes and the first DOCTYPE out of the next 200,
	 * wherever they stand, and trims again, so `<methodC<?xml?>all>` is a `<methodCall`. The same
	 * steps run on a head window and offsets, never on a copy of the body.
	 */
	private static function ixr_root( string $body ): string {
		$off = strspn( $body, self::BLANK );

		$window = (string) substr( $body, $off, 100 );
		$off   += strlen( $window );
		$head   = preg_replace( '/<\?xml.*?\?>/s', '', $window, 1 );
		$head   = self::trim_head( $body, null === $head ? $window : $head, $off );

		$window = $head . (string) substr( $body, $off, max( 0, 200 - strlen( $head ) ) );
		$off   += strlen( $window ) - strlen( $head );
		$head   = preg_replace( '/^<!DOCTYPE[^>]*+>/i', '', $window, 1 );
		$head   = self::trim_head( $body, null === $head ? $window : $head, $off );

		$first = $head . (string) substr( $body, $off, max( 0, 20 - strlen( $head ) ) );
		$first = (string) substr( $first, 0, 20 );

		return (string) substr( $first, 0, strcspn( $first, "> \t\r\n" ) );
	}

	/**
	 * Left-trim a message held as a head string followed by `$body` from `$off`: blanks in the
	 * head go, and when it is all blanks, so do the body's after it (`$off` moves).
	 */
	private static function trim_head( string $body, string $head, int &$off ): string {
		$head = ltrim( $head, self::BLANK );
		if ( '' === $head ) {
			$off += strspn( $body, self::BLANK, $off );
		}

		return $head;
	}

	/**
	 * The parameter-bearing kind a body has by its content, or null.
	 */
	private static function sniff( string $raw_body, bool $truncated ): ?string {
		$trimmed = ltrim( $raw_body );
		$first   = substr( $trimmed, 0, 1 );

		if ( ( '{' === $first || '[' === $first ) && ( $truncated || is_array( json_decode( $trimmed, true ) ) ) ) {
			return self::BODY_JSON;
		}
		if ( self::holds_xml_document( $raw_body ) ) {
			return self::BODY_XML;
		}
		if ( $truncated ) {
			// The last pair may be cut anywhere; judge the complete ones.
			$cut      = strrpos( $raw_body, '&' );
			$raw_body = false === $cut ? $raw_body : (string) substr( $raw_body, 0, $cut );
		}
		// `name=value` pairs joined by `&`; possessive, so linear on any input.
		if ( 1 === preg_match( '/\A[^=&\s]++=[^&]*+(?:&[^=&]*+=[^&]*+)*+\z/', $raw_body ) ) {
			return self::BODY_FORM;
		}

		return null;
	}

	/**
	 * Where a markup document's content starts: past a UTF-8 byte-order mark, whitespace and
	 * leading `<!-- … -->` comments, which an XML reader skips. The padding is skipped
	 * whatever its length (`IXR_Message::parse()` trims the whole message, so a call behind
	 * megabytes of blanks is still a call); what follows is judged by its first 4 KiB.
	 */
	private static function document_start( string $raw_body ): string {
		$offset = strspn( $raw_body, self::BLANK );
		if ( "\xEF\xBB\xBF" === substr( $raw_body, $offset, 3 ) ) {
			$offset += 3;
			$offset += strspn( $raw_body, self::BLANK, $offset );
		}
		$head = (string) substr( $raw_body, $offset, 4096 );
		while ( 0 === strpos( $head, '<!--' ) ) {
			$end = strpos( $head, '-->', 4 );
			if ( false === $end ) {
				return $head;
			}
			$head = ltrim( (string) substr( $head, $end + 3 ) );
		}

		return $head;
	}

	/**
	 * Fill ARGS_POST (and the XML text) from the body.
	 */
	private function collect_body( string $raw_body ): void {
		switch ( $this->body_kind ) {
			case self::BODY_FORM:
				if ( '' !== $raw_body ) {
					$this->parse_urlencoded( $raw_body, self::SOURCE_BODY, $this->args_post, false );
				}
				return;
			case self::BODY_JSON:
				$decoded = json_decode( $raw_body, true );
				if ( ! is_array( $decoded ) ) {
					// Coraza leaves ARGS empty on REQBODY_ERROR. Here the whole body is one
					// argument, so every rule that reads ARGS scans it: a lenient reader in a
					// plugin may still consume what a strict parser refused.
					$this->body_error = true;
					$this->add( $this->args_post, 'json', $raw_body, self::SOURCE_JSON );
					return;
				}
				$this->collect_json( $decoded, 'json' );
				return;
			case self::BODY_XML:
				$this->collect_xml( $raw_body );
				if ( $this->body_error ) {
					// The scan stopped at the broken token; the whole body is also one argument.
					$this->add( $this->args_post, 'xml', $raw_body, self::SOURCE_BODY );
				}
				return;
		}
	}

	/**
	 * Every `name=value` pair of an urlencoded string, every occurrence, names as sent
	 * (inside `$prefix[…]` when one is given).
	 *
	 * @param list<array{name:string, value:string, source:string}> $items
	 */
	private function parse_urlencoded( string $data, string $source, array &$items, bool $query, string $prefix = '' ): void {
		if ( $query ) {
			$separators = (string) ini_get( 'arg_separator.input' );
			if ( '' !== $separators ) {
				$data = strtr( $data, $separators, str_repeat( '&', strlen( $separators ) ) );
			}
		}

		$offset = 0;
		$length = strlen( $data );
		while ( $offset <= $length ) {
			$end = strpos( $data, '&', $offset );
			if ( false === $end ) {
				$end = $length;
			}
			$segment = (string) substr( $data, $offset, $end - $offset );
			$offset  = $end + 1;

			if ( '' === $segment ) {
				continue;
			}

			$pair  = explode( '=', $segment, 2 );
			$name  = urldecode( $pair[0] );
			$value = urldecode( $pair[1] ?? '' );
			if ( '' === $prefix ) {
				$this->note_php_name( $source, $name, $value );
			}
			if ( ! $this->add( $items, '' === $prefix ? $name : $prefix . '[' . $name . ']', $value, $source ) ) {
				return;
			}
		}
	}

	/**
	 * Every leaf of a PHP-parsed tree (`$_GET`, `$_POST`), names in bracket notation.
	 *
	 * @param array<mixed>                                         $data
	 * @param list<array{name:string, value:string, source:string}> $items
	 */
	private function collect_tree( array $data, string $prefix, string $source, array &$items ): bool {
		foreach ( $data as $key => $value ) {
			$name = '' === $prefix ? (string) $key : $prefix . '[' . $key . ']';

			if ( is_array( $value ) ) {
				if ( ! $this->collect_tree( $value, $name, $source, $items ) ) {
					return false;
				}
				continue;
			}

			$leaf = is_scalar( $value ) ? (string) $value : '';
			if ( isset( $this->php_aliases[ $source ][ $name ][ self::value_key( $leaf ) ] ) ) {
				// The raw pair this is PHP's name for, already collected under the name sent.
				continue;
			}

			if ( ! $this->add( $items, $name, $leaf, $source ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Remember a raw pair PHP will store under another name (`a[]` as `a[0]`, `a.b` and `a b`
	 * as `a_b`), so the copy of it in the PHP tree is not counted and scored as a second
	 * argument: the engine, like the edge, sees the pair once, under the name sent.
	 */
	private function note_php_name( string $collection, string $name, string $value ): void {
		$php_name = $this->php_name( $collection, $name );

		if ( null !== $php_name && $php_name !== $name ) {
			$this->php_aliases[ $collection ][ $php_name ][ self::value_key( $value ) ] = true;
		}
	}

	/** A value as a short array key: long values are hashed. */
	private static function value_key( string $value ): string {
		return strlen( $value ) > 64 ? 'h' . hash( 'sha256', $value ) : 'v' . $value;
	}

	/**
	 * The name PHP stores a raw name under (`php_register_variable_ex()`), or null when it
	 * would not store it as a plain leaf or this does not follow it: a leaf is then simply
	 * counted twice, never dropped. Leading spaces go; a space or dot before the first `[`
	 * becomes `_`; `[]` (or one blank) takes the next free index of its array, which an
	 * earlier explicit non-negative index raises (a negative one makes it depend on the PHP
	 * version, so it is not followed); text after the last `]`, an unclosed `[` and a NUL
	 * are not followed.
	 */
	private function php_name( string $collection, string $name ): ?string {
		if ( false === strpbrk( $name, " .[\0" ) ) {
			if ( isset( $this->php_next[ $collection ] ) ) {
				$this->forget_next( $collection, $name );
			}

			return $name;
		}
		if ( false !== strpos( $name, "\0" ) ) {
			return null;
		}

		$name = ltrim( $name, ' ' );
		$open = strpos( $name, '[' );
		$base = strtr( false === $open ? $name : (string) substr( $name, 0, $open ), ' .', '__' );
		if ( '' === $base ) {
			return null;
		}
		if ( false === $open ) {
			$this->forget_next( $collection, $base );

			return $base;
		}

		$path = $base;
		$rest = (string) substr( $name, $open );
		while ( '' !== $rest ) {
			$close = strpos( $rest, ']' );
			if ( '[' !== $rest[0] || false === $close ) {
				return null;
			}
			$key  = (string) substr( $rest, 1, $close - 1 );
			$rest = (string) substr( $rest, $close + 1 );

			$next = $this->php_next[ $collection ][ $path ] ?? 0;
			if ( '' === $key || ( 1 === strlen( $key ) && false !== strpos( " \t\n\v\f\r", $key ) ) ) {
				if ( false === $next ) {
					return null;
				}
				$key                                    = (string) $next;
				$this->php_next[ $collection ][ $path ] = $next + 1;
			} elseif ( 1 === preg_match( '/^(?:0|-?[1-9][0-9]*)$/', $key ) && (string) (int) $key === $key ) {
				$index = (int) $key;
				if ( $index < 0 || PHP_INT_MAX === $index ) {
					$this->php_next[ $collection ][ $path ] = false;
				} elseif ( false !== $next ) {
					$this->php_next[ $collection ][ $path ] = max( $next, $index + 1 );
				}
			}
			$path .= '[' . $key . ']';
		}
		$this->forget_next( $collection, $path );

		return $path;
	}

	/** Assigning a leaf replaces whatever array stood at its path, so the indexes of that array start again. */
	private function forget_next( string $collection, string $path ): void {
		foreach ( array_keys( $this->php_next[ $collection ] ?? array() ) as $known ) {
			if ( $known === $path || 0 === strpos( (string) $known, $path . '[' ) ) {
				unset( $this->php_next[ $collection ][ $known ] );
			}
		}
	}

	/**
	 * Every leaf of a decoded JSON document as `json.<path>`; an empty object or list is a
	 * leaf with an empty value, so its key is still inspected.
	 *
	 * @param array<mixed> $data
	 */
	private function collect_json( array $data, string $prefix ): bool {
		foreach ( $data as $key => $value ) {
			$name = $prefix . '.' . $key;

			if ( is_array( $value ) && array() !== $value ) {
				if ( ! $this->collect_json( $value, $name ) ) {
					return false;
				}
				continue;
			}

			if ( is_bool( $value ) ) {
				$value = $value ? '1' : '0';
			}

			if ( ! $this->add( $this->args_post, $name, is_scalar( $value ) ? (string) $value : '', self::SOURCE_JSON ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Text and attribute values of an XML document, without an XML parser: a linear scan
	 * over `<…>` tokens, CDATA unwrapped, comments, processing instructions and the DTD
	 * skipped, and the predefined and numeric character references decoded — no entity a
	 * document declares is ever expanded. An unterminated token ends the scan and marks
	 * the body as malformed; what was read so far is kept.
	 *
	 * The text of an element is one item, as the reader WordPress uses joins it
	 * (`IXR_Message::cdata()` appends every chunk expat hands it): a comment, a processing
	 * instruction or a CDATA section inside it does not split it, so `un<!-- -->ion` is read
	 * as `union`. Only an element's own tag, opening or closing, ends the text.
	 *
	 * An XML-RPC `<base64>` value is read as sent, as at the edge: IXR decodes it, but it is
	 * how files travel (`metaWeblog.newMediaObject`), no test tells a file from text that an
	 * extra byte cannot defeat, and file contents are not the rules' to read.
	 */
	private function collect_xml( string $xml ): void {
		$offset = 0;
		$length = strlen( $xml );
		$text   = '';

		while ( $offset < $length ) {
			$open = strpos( $xml, '<', $offset );
			if ( false === $open ) {
				$text .= self::xml_text( (string) substr( $xml, $offset ) );
				break;
			}

			$text .= self::xml_text( (string) substr( $xml, $offset, $open - $offset ) );

			if ( 0 === substr_compare( $xml, '<![CDATA[', $open, 9 ) ) {
				$close  = strpos( $xml, ']]>', $open + 9 );
				$end    = false === $close ? $length : $close;
				$text  .= (string) substr( $xml, $open + 9, $end - $open - 9 );
				$offset = $end + 3;
				continue;
			}

			if ( 0 === substr_compare( $xml, '<!--', $open, 4 ) ) {
				$close  = strpos( $xml, '-->', $open + 4 );
				$offset = false === $close ? $length : $close + 3;
				continue;
			}

			$first = substr( $xml, $open + 1, 1 );
			if ( '?' === $first || '!' === $first ) {
				/*
				 * A processing instruction or a declaration: no text of its own and no element
				 * boundary. It ends at `?>` or, past an internal DTD subset, at `]>`: a `>` inside
				 * it (`<?x > ?>`) must not end it, or its rest would split the element's text.
				 */
				$close = self::declaration_end( $xml, $open, '?' === $first );
				if ( null === $close ) {
					$this->body_error = true;
					break;
				}
				$offset = $close;
				continue;
			}

			$close = strpos( $xml, '>', $open + 1 );
			if ( false === $close ) {
				$this->body_error = true;
				break;
			}

			$tag    = (string) substr( $xml, $open + 1, $close - $open - 1 );
			$offset = $close + 1;

			if ( ! $this->add_xml_text( $text ) ) {
				return;
			}
			$text = '';
			$this->add_xml_attributes( $tag );

			if ( $this->args_overflow ) {
				return;
			}
		}

		$this->add_xml_text( $text );
	}

	/**
	 * The offset just past a processing instruction (`<?` … `?>`) or a markup declaration
	 * (`<!` … `>`, its internal subset `[` … `]` included) that starts at `$open`; null when
	 * it is unterminated.
	 */
	private static function declaration_end( string $xml, int $open, bool $instruction ): ?int {
		if ( $instruction ) {
			$close = strpos( $xml, '?>', $open + 2 );
			return false === $close ? null : $close + 2;
		}

		// Up to the first `[` or `>` only, so a run of declarations is read in linear time.
		$stop = $open + 2 + strcspn( $xml, '[>', $open + 2 );
		if ( $stop >= strlen( $xml ) ) {
			return null;
		}

		if ( '[' === $xml[ $stop ] ) {
			$bracket = strpos( $xml, ']', $stop + 1 );
			$close   = false === $bracket ? false : strpos( $xml, '>', $bracket + 1 );

			return false === $close ? null : $close + 1;
		}

		return $stop + 1;
	}

	/** Character data with the predefined and numeric references decoded. */
	private static function xml_text( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/** One element's text as one item; false once the argument limit is reached. */
	private function add_xml_text( string $text ): bool {
		return '' === trim( $text ) || $this->add( $this->xml, '', $text, self::SOURCE_XML );
	}

	private function add_xml_attributes( string $tag ): void {
		$first = substr( $tag, 0, 1 );
		if ( '?' === $first || '!' === $first || '/' === $first ) {
			return;
		}

		if ( preg_match_all( '/=\s*+(?:"([^"]*+)"|\'([^\']*+)\')/', $tag, $matches, PREG_SET_ORDER ) > 0 ) {
			foreach ( $matches as $match ) {
				// Group 2 exists only when the single-quoted branch matched.
				$value = $match[2] ?? ( $match[1] ?? '' );
				if ( '' !== $value && ! $this->add( $this->xml, '', html_entity_decode( $value, ENT_QUOTES | ENT_XML1, 'UTF-8' ), self::SOURCE_XML ) ) {
					return;
				}
			}
		}
	}

	/**
	 * Every request header occurrence; a header whose value PHP gave as a list is one item per value.
	 *
	 * @param array<string|int, mixed> $headers
	 */
	private function collect_headers( array $headers ): void {
		foreach ( $headers as $name => $value ) {
			foreach ( is_array( $value ) ? $value : array( $value ) as $one ) {
				$this->headers[] = array(
					'name'   => (string) $name,
					'value'  => is_scalar( $one ) ? (string) $one : '',
					'source' => self::SOURCE_HEADER,
				);
			}
		}
	}

	/**
	 * Every cookie of every `Cookie` header, names as sent and values decoded as PHP decodes
	 * them, unioned with the PHP-parsed `$_COOKIE` tree.
	 *
	 * @param array<mixed> $cookies
	 */
	private function collect_cookies( array $cookies ): void {
		foreach ( $this->headers as $header ) {
			if ( 0 !== strcasecmp( $header['name'], 'Cookie' ) ) {
				continue;
			}

			foreach ( explode( ';', $header['value'] ) as $crumb ) {
				$crumb = trim( $crumb );
				if ( '' === $crumb ) {
					continue;
				}

				$pair  = explode( '=', $crumb, 2 );
				$value = urldecode( $pair[1] ?? '' );
				$this->note_php_name( self::SOURCE_COOKIE, urldecode( $pair[0] ), $value );
				if ( ! $this->add( $this->cookies, $pair[0], $value, self::SOURCE_COOKIE ) ) {
					return;
				}
			}
		}

		$this->collect_tree( $cookies, '', self::SOURCE_COOKIE, $this->cookies );
	}

	/**
	 * Client file names by field, multi-file fields flattened.
	 *
	 * @param array<mixed> $files
	 */
	private function collect_files( array $files ): void {
		foreach ( $files as $field => $file ) {
			if ( ! is_array( $file ) || ! isset( $file['name'] ) ) {
				continue;
			}

			$names = array();
			$this->collect_tree( (array) self::sent_names( $file['name'], $file['full_path'] ?? null ), (string) $field, self::SOURCE_FILE, $names );
			foreach ( $names as $name ) {
				$this->files[] = $name;
			}
		}
	}

	/**
	 * The file names as the client sent them. PHP cuts the directory off `name` at a slash and a
	 * backslash (`../../a.php` is `a.php`, `x\y.php` is `y.php`), while the edge reads the name
	 * from the part header as it stands; from PHP 8.1 `full_path` keeps what was sent, so it is
	 * read where there is one. Below 8.1 only the cut name exists and a traversal sequence in a
	 * file name is not seen (`php-adaptations.php`, 930100 and 930110).
	 *
	 * @param mixed $names The `name` entry of a `$_FILES` field: a string, or a tree for a multi-file field.
	 * @param mixed $sent  Its `full_path` entry, of the same shape, or null.
	 * @return mixed
	 */
	private static function sent_names( $names, $sent ) {
		if ( is_array( $names ) ) {
			foreach ( $names as $key => $name ) {
				$names[ $key ] = self::sent_names( $name, is_array( $sent ) ? ( $sent[ $key ] ?? null ) : null );
			}

			return $names;
		}

		return is_string( $sent ) && '' !== $sent ? $sent : $names;
	}

	/**
	 * Add one item; false once the argument limit is passed, which ends collection.
	 *
	 * @param list<array{name:string, value:string, source:string}> $items
	 */
	private function add( array &$items, string $name, string $value, string $source ): bool {
		if ( $this->args_overflow ) {
			return false;
		}

		if ( $this->nested_form && self::SOURCE_BODY === $source && self::NESTED_FORM_ARG === $name && false !== strpos( $value, '=' ) ) {
			// The fields WooCommerce reads, not the form glued into one value: the rules judge
			// each as they do at checkout, where the fields arrive one by one. A value with no
			// `=` is no form and stays whole.
			$this->parse_urlencoded( $value, self::SOURCE_BODY, $items, true, $name );

			return ! $this->args_overflow;
		}

		if ( in_array( $source, array( self::SOURCE_QUERY, self::SOURCE_BODY, self::SOURCE_JSON, self::SOURCE_COOKIE ), true ) ) {
			$collection = self::SOURCE_JSON === $source ? self::SOURCE_BODY : $source;
			$pair       = strlen( $name ) . ':' . $name . $value;
			if ( isset( $this->seen[ $collection ][ $pair ] ) ) {
				return true;
			}
			$this->seen[ $collection ][ $pair ] = true;
		}

		// XML items have a limit of their own: a body of `<a>x</a>` holds one item per 8 bytes,
		// so the body limit alone let 1 MiB build 130,000 of them (about 120 MB once the rules
		// read them), while one XML-RPC `system.multicall` legitimately holds more items than
		// a form holds arguments. File names are bounded by PHP's upload settings.
		if ( self::SOURCE_XML === $source ) {
			++$this->xml_items;
			if ( $this->xml_items > self::MAX_XML_ITEMS ) {
				$this->args_overflow = true;
				return false;
			}
		} elseif ( self::SOURCE_FILE !== $source ) {
			++$this->count;
			if ( $this->count > $this->max_args ) {
				$this->args_overflow = true;
				return false;
			}
		}

		if ( in_array( $source, array( self::SOURCE_QUERY, self::SOURCE_BODY, self::SOURCE_JSON ), true ) ) {
			$this->combined_size += strlen( $name ) + strlen( $value );
		}

		$items[] = array(
			'name'   => $name,
			'value'  => $value,
			'source' => $source,
		);

		return true;
	}
}
