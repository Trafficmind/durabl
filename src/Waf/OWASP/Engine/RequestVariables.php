<?php
namespace Durabl\Plugin\Waf\OWASP\Engine;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Http\RequestArgs;

defined( 'ABSPATH' ) || exit;

/**
 * The CRS variables of the request ({@see Request::args()}), resolved into the items a rule
 * link inspects: one `{name, value}` per collection member, as Coraza hands them to an
 * operator. Collections are built once per request and shared by every rule.
 *
 * @phpstan-type VarSpec array{c:string, k?:string, kr?:string, count?:bool, not?:bool}
 * @phpstan-type Item array{name:string, value:string}
 */
final class RequestVariables {

	/** @var Request */
	private $request;

	/** @var array<string, list<array{name:string, value:string}>> */
	private $collections = array();

	/** @var string|null The body processor a CRS initialization helper selected (`ctl:requestBodyProcessor`), if any. */
	private $selected_processor = null;

	/** @var list<string> Form fields whose values `REQUEST_BODY` leaves out ({@see self::leave_out_body_fields()}). */
	private $body_fields_left_out = array();

	public function __construct( Request $request ) {
		$this->request = $request;
	}

	/**
	 * Leave the values of form fields out of `REQUEST_BODY`.
	 *
	 * A urlencoded body reaches the rules twice: parsed, as `ARGS`, and raw, as `REQUEST_BODY`.
	 * A field an argument exclusion skips would still be read through the raw text, by the
	 * rules that name `REQUEST_BODY` (the character-set rules 920272 and 920273 among them),
	 * so its value is blanked there too. Every other pair of the body stays as sent.
	 *
	 * @param list<string> $names Exact field names, as the client sent them once decoded.
	 */
	public function leave_out_body_fields( array $names ): void {
		$this->body_fields_left_out = $names;
		unset( $this->collections['REQUEST_BODY'] );
	}

	/**
	 * The items of one variable specification, before exclusions.
	 *
	 * @param VarSpec                   $spec
	 * @param array<int|string, string> $tx      The transaction variables, lowercase names.
	 * @param list<Item>                $matched The previous chain link's matches.
	 * @return list<array{name:string, value:string}>|null Null for a collection the engine does not know.
	 */
	public function items( array $spec, array $tx, array $matched ): ?array {
		$collection = $spec['c'];

		switch ( $collection ) {
			case 'TX':
				$items = array();
				foreach ( $tx as $name => $value ) {
					$items[] = array(
						'name'  => (string) $name,
						'value' => $value,
					);
				}
				break;
			case 'MATCHED_VAR':
				$last  = end( $matched );
				$items = false === $last ? array() : array( $last );
				break;
			case 'MATCHED_VARS':
				$items = $matched;
				break;
			case 'MATCHED_VAR_NAME':
				$last  = end( $matched );
				$items = false === $last ? array() : array( self::item( $last['name'], $last['name'] ) );
				break;
			case 'MATCHED_VARS_NAMES':
				$items = self::names( $matched );
				break;
			default:
				$items = $this->collection( $collection );
				if ( null === $items ) {
					return null;
				}
		}

		return self::select( $items, $spec );
	}

	/**
	 * Select the body processor, as a CRS initialization helper does with
	 * `ctl:requestBodyProcessor` ({@see InitializationHelpers}): it replaces the one the
	 * edge chose, for `REQBODY_PROCESSOR` and for what `REQUEST_BODY` holds.
	 */
	public function select_body_processor( string $processor ): void {
		$this->selected_processor = strtoupper( $processor );
		unset( $this->collections['REQBODY_PROCESSOR'], $this->collections['REQUEST_BODY'] );
	}

	/**
	 * The body processor in effect, as `REQBODY_PROCESSOR` reads it: the one a helper selected,
	 * else the edge's choice ({@see BodyProcessor}), `''` when none is selected. It only
	 * reports; it never changes which body content a rule sees, except through
	 * {@see self::select_body_processor()}.
	 */
	public function body_processor(): string {
		return $this->selected_processor ?? BodyProcessor::select( $this->request->get_header( 'Content-Type' ), $this->request->get_header( 'Content-Encoding' ), $this->request->get_raw_body() );
	}

	/**
	 * The value a request macro names: `request_headers.<name>` or `args.<name>` (first
	 * member, case-insensitive), `''` when absent; null for any other macro.
	 */
	public function macro( string $name ): ?string {
		$dot = strpos( $name, '.' );
		if ( false === $dot ) {
			return null;
		}

		$collection = strtoupper( (string) substr( $name, 0, $dot ) );
		if ( 'REQUEST_HEADERS' !== $collection && 'ARGS' !== $collection ) {
			return null;
		}

		$items = $this->items(
			array(
				'c' => $collection,
				'k' => (string) substr( $name, $dot + 1 ),
			),
			array(),
			array()
		);

		return null === $items || array() === $items ? '' : $items[0]['value'];
	}

	/**
	 * A request collection by its CRS name, or null when the engine does not provide it.
	 *
	 * @return list<array{name:string, value:string}>|null
	 */
	private function collection( string $name ): ?array {
		if ( isset( $this->collections[ $name ] ) ) {
			return $this->collections[ $name ];
		}

		$items = $this->build( $name );
		if ( null !== $items ) {
			$this->collections[ $name ] = $items;
		}

		return $items;
	}

	/**
	 * Build a request collection by its CRS name; null when the engine does not provide it.
	 *
	 * @return list<array{name:string, value:string}>|null
	 */
	private function build( string $name ): ?array {
		$args    = $this->request->args();
		$request = $this->request;

		switch ( $name ) {
			case 'ARGS':
				return self::pairs( $args->args() );
			case 'ARGS_NAMES':
				return self::names( $args->args() );
			case 'ARGS_GET':
				return self::pairs( $args->args_get() );
			case 'ARGS_GET_NAMES':
				return self::names( $args->args_get() );
			case 'ARGS_POST':
				return self::pairs( $args->args_post() );
			case 'ARGS_POST_NAMES':
				return self::names( $args->args_post() );
			case 'ARGS_COMBINED_SIZE':
				return array( self::item( '', (string) $args->combined_size() ) );
			case 'REQUEST_COOKIES':
				return self::pairs( $args->cookies() );
			case 'REQUEST_COOKIES_NAMES':
				return self::names( $args->cookies() );
			case 'REQUEST_HEADERS':
				return self::pairs( $args->headers() );
			case 'REQUEST_HEADERS_NAMES':
				return self::names( $args->headers() );
			case 'FILES':
				return self::pairs( $args->files() );
			case 'FILES_NAMES':
				return self::names( $args->files() );
			case 'XML':
				return self::pairs( $args->xml() );
			case 'REQUEST_FILENAME':
				return array( self::item( '', $args->filename() ) );
			case 'REQUEST_BASENAME':
				$filename = $args->filename();
				$slash    = strrpos( $filename, '/' );
				return array( self::item( '', false === $slash ? $filename : (string) substr( $filename, $slash + 1 ) ) );
			case 'REQUEST_URI':
			case 'REQUEST_URI_RAW':
				return array( self::item( '', $request->get_uri() ) );
			case 'REQUEST_LINE':
				return array( self::item( '', $request->get_request_line() ) );
			case 'REQUEST_METHOD':
				return array( self::item( '', $request->get_method() ) );
			case 'REQUEST_PROTOCOL':
				return array( self::item( '', $request->get_http_version() ) );
			case 'QUERY_STRING':
				return array( self::item( '', $request->get_raw_query() ) );
			case 'REQUEST_BODY':
				// As Coraza fills it: the raw body, except for a body its JSON, XML or multipart
				// processor parses — those reach the rules as ARGS and XML, not as text. A body
				// that does not parse as its type declares stays raw: none of it would reach a
				// rule otherwise, while a lenient reader in a plugin may still consume it.
				$parsed = ( RequestArgs::BODY_MULTIPART === $args->body_kind() || self::parsed_by_type( $request->get_header( 'Content-Type' ) ) || $this->parsed_by_selection( $args->body_kind() ) )
					&& ! $args->has_body_error();
				// A file body (an image, a PDF, an octet stream with no document in it) is not
				// handed to Coraza at all: no body processor is selected for its type. Its bytes
				// are not text, so scoring them only produced false positives.
				$opaque = RequestArgs::BODY_BINARY === $args->body_kind();
				return array( self::item( '', $parsed || $opaque ? '' : self::without_fields( $request->get_raw_body(), $this->body_fields_left_out ) ) );
			case 'REQUEST_BODY_LENGTH':
				return array( self::item( '', (string) strlen( $request->get_raw_body() ) ) );
			case 'REQBODY_PROCESSOR':
				return array( self::item( '', $this->body_processor() ) );
		}

		return null;
	}

	/**
	 * Whether the declared type is one the edge's body processors parse into arguments or XML
	 * (`go-web-server` `requestBodyProcessorPrefixes`), urlencoded and multipart aside: a
	 * multipart body is parsed only where PHP parsed it ({@see RequestArgs::BODY_MULTIPART}).
	 * Whole-type matching, as {@see RequestArgs::classify_body()} reads the type: this decides
	 * what a rule is shown, unlike {@see BodyProcessor}, which only reports the edge's choice.
	 */
	private static function parsed_by_type( string $content_type ): bool {
		$type = strtolower( trim( explode( ';', $content_type, 2 )[0] ) );

		return 'application/json' === $type
			|| ( 0 === strpos( $type, 'application/' ) && '+json' === substr( $type, -5 ) )
			|| in_array( $type, array( 'application/xml', 'application/soap+xml', 'text/xml' ), true );
	}

	/**
	 * Whether a helper-selected JSON or XML processor ({@see self::select_body_processor()})
	 * parsed the body: only when the body is a document of that kind, as for the declared types
	 * a body that is not one stays raw text, which its processor would otherwise hide from the
	 * rules.
	 */
	private function parsed_by_selection( string $body_kind ): bool {
		return in_array( $this->selected_processor, array( 'JSON', 'XML' ), true )
			&& in_array( $body_kind, array( RequestArgs::BODY_JSON, RequestArgs::BODY_XML ), true );
	}

	/**
	 * Keep the items a key or key pattern selects, or reduce them to their count.
	 *
	 * @param list<Item> $items
	 * @param VarSpec    $spec
	 * @return list<array{name:string, value:string}>
	 */
	private static function select( array $items, array $spec ): array {
		if ( isset( $spec['k'] ) || isset( $spec['kr'] ) ) {
			$items = array_values(
				array_filter(
					$items,
					static function ( array $item ) use ( $spec ): bool {
						return self::selected( $item['name'], $spec );
					}
				)
			);
		}

		if ( ! empty( $spec['count'] ) ) {
			return array( self::item( '', (string) count( $items ) ) );
		}

		return $items;
	}

	/**
	 * Whether a member name is the one a key (case-insensitive) or a key pattern names.
	 *
	 * @param VarSpec $spec
	 */
	public static function selected( string $name, array $spec ): bool {
		if ( isset( $spec['k'] ) ) {
			return 0 === strcasecmp( $name, $spec['k'] );
		}

		return isset( $spec['kr'] ) && 1 === preg_match( $spec['kr'], $name );
	}

	/**
	 * The members of a collection as items.
	 *
	 * @param list<array{name:string, value:string, source?:string}> $items
	 * @return list<array{name:string, value:string}>
	 */
	private static function pairs( array $items ): array {
		$pairs = array();
		foreach ( $items as $item ) {
			$pairs[] = self::item( $item['name'], $item['value'] );
		}

		return $pairs;
	}

	/**
	 * A urlencoded body with the values of the named fields blanked (`pwd=secret` becomes `pwd=`).
	 * The body is split as PHP splits a POST body and as `ARGS` reads it: on `&` only, never on
	 * `arg_separator.input` (that one applies to the query string), so `pwd=x;y=1` is one value.
	 *
	 * @param list<string> $names
	 */
	private static function without_fields( string $body, array $names ): string {
		if ( array() === $names || '' === $body ) {
			return $body;
		}

		$pairs = explode( '&', $body );
		foreach ( $pairs as $index => $pair ) {
			$field = explode( '=', $pair, 2 );
			if ( 2 === count( $field ) && in_array( urldecode( $field[0] ), $names, true ) ) {
				$pairs[ $index ] = $field[0] . '=';
			}
		}

		return implode( '&', $pairs );
	}

	/**
	 * The names of a collection's members, as a `*_NAMES` collection holds them.
	 *
	 * @param list<array{name:string, value:string, source?:string}> $items
	 * @return list<array{name:string, value:string}>
	 */
	private static function names( array $items ): array {
		$names = array();
		foreach ( $items as $item ) {
			$names[] = self::item( $item['name'], $item['name'] );
		}

		return $names;
	}

	/**
	 * One item.
	 *
	 * @return array{name:string, value:string}
	 */
	private static function item( string $name, string $value ): array {
		return array(
			'name'  => $name,
			'value' => $value,
		);
	}
}
