<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Admin\ConfigFileExportHandler;
use Durabl\Plugin\Admin\ConfigFileRestoreHandler;
use Durabl\Plugin\Ajax\AjaxDispatcher;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * The request parameters an action log record keeps: query and body, with secrets
 * hidden ({@see Redactor}) and email addresses masked. What is stored is already safe to show, export or
 * copy, so no reader has to mask anything again.
 */
final class ActionLogParams {

	private const MAX_PARAMS = 50;
	private const MAX_NAME   = 100;
	private const MAX_VALUE  = 200;

	/** A JSON `body` past this is not decoded: it is kept hidden. */
	private const MAX_BODY_BYTES = 65536;

	/** A field naming one of the plugin's own entities by id (`id`, `rule_id`, `ids.0`), and the admin transport's route. */
	private const IDENTIFIER = '/^(?:path|route)$|(?:^|[._])(?:id|ids|uuid)(?:\.\d+)?$/i';

	/** Routes whose payload is text written for someone else: its fields are listed by name, never by value. */
	private const FREE_TEXT_ROUTES = array( '/durabl/v1/tools/site-info/support' );

	/** Form fields that repeat what the record already holds or say nothing about the change. */
	private const SKIPPED = array( 'action', '_wp_http_referer', 'submit', 'pass2', 'first_name', 'last_name' );

	/** Admin-ajax actions whose request is never captured: a download's or an upload's arguments carry nothing worth keeping. */
	private const UNCAPTURED_ACTIONS = array(
		ConfigFileExportHandler::ACTION,
		ConfigFileRestoreHandler::CHECK_ACTION,
		ConfigFileRestoreHandler::RESTORE_ACTION,
	);

	/**
	 * The request's parameters as `[{key, value}]`, a hidden one as `[{key, hidden: true}]`.
	 * Kept only for a signed-in user in wp-admin: a front-end form (a checkout, a sign-up)
	 * can carry anything, card details included, under names no list can foresee.
	 *
	 * The values are read as the client sent them: the request is captured before
	 * WordPress adds slashes to `$_GET` and `$_POST`.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function from_request( Request $request ): array {
		if ( ! is_admin() || ! is_user_logged_in() ) {
			return array();
		}
		if ( in_array( self::action( $request ), self::UNCAPTURED_ACTIONS, true ) ) {
			return array();
		}

		$pairs = array();
		foreach ( $request->get_query_arg_pairs() as $pair ) {
			$pairs[] = array( $pair['name'], $pair['value'] );
		}
		foreach ( $request->get_body_arg_pairs() as $pair ) {
			// A JSON body arrives as `json.name`.
			$pairs[] = array( 0 === strpos( $pair['name'], 'json.' ) ? (string) substr( $pair['name'], 5 ) : $pair['name'], $pair['value'] );
		}

		// A form's submit button is named after its action: `createuser` = "Add User".
		$action = self::action( $request );

		$params = array();
		foreach ( self::expand_transport( $pairs, $request ) as $pair ) {
			list( $name, $value ) = $pair;
			if ( '' === $value || in_array( $name, self::SKIPPED, true ) || $name === $action ) {
				continue;
			}
			if ( count( $params ) >= self::MAX_PARAMS ) {
				break;
			}

			// A null value is one that could not be read safely.
			$hidden = null === $value || Redactor::is_secret_name( $name, Redactor::CREDENTIALS );
			$name   = mb_substr( $name, 0, self::MAX_NAME );

			$params[] = $hidden
				? array(
					'key'    => $name,
					'hidden' => true,
				)
				: array(
					'key'   => $name,
					'value' => self::mask( (string) $value, $name ),
				);
		}

		return $params;
	}

	/** The `action` argument WordPress screens and admin-ajax route by. */
	public static function action( Request $request ): string {
		$action = $request->get_body_arg( 'action' );
		if ( ! is_string( $action ) ) {
			$action = $request->get_query_arg( 'action' );
		}

		return is_string( $action ) ? $action : '';
	}

	/**
	 * The admin UI's own calls carry the REST payload as one JSON `body` field; it is
	 * what was changed, so it is listed field by field. A body too large to read or not
	 * JSON at all is kept hidden: its fields could not be checked for secrets. The REST
	 * query parameters travel as one URL-encoded `query` field and are listed field by
	 * field the same way. The transport's `action` is in the URL, and in the body of a
	 * page opened before it moved there ({@see AjaxDispatcher}).
	 *
	 * @param array<int, array{0: string, 1: mixed}> $pairs
	 * @return array<int, array{0: string, 1: mixed}>
	 */
	private static function expand_transport( array $pairs, Request $request ): array {
		if ( AjaxDispatcher::ACTION !== self::action( $request ) ) {
			return $pairs;
		}

		$free_text = self::is_free_text_route( $pairs );
		$expanded  = array();
		foreach ( $pairs as $pair ) {
			if ( AjaxDispatcher::QUERY_FIELD === $pair[0] && is_string( $pair[1] ) && '' !== $pair[1] && strlen( $pair[1] ) <= self::MAX_BODY_BYTES ) {
				$query = array();
				parse_str( $pair[1], $query );
				foreach ( self::flatten( $query ) as $field ) {
					$expanded[] = $field;
				}
				continue;
			}
			if ( 'body' !== $pair[0] || '' === (string) $pair[1] ) {
				$expanded[] = $pair;
				continue;
			}

			$body = strlen( (string) $pair[1] ) <= self::MAX_BODY_BYTES ? json_decode( (string) $pair[1], true ) : null;
			if ( ! is_array( $body ) ) {
				$expanded[] = array( 'body', null );
				continue;
			}
			foreach ( self::flatten( $body ) as $field ) {
				$expanded[] = $free_text ? array( $field[0], null ) : $field;
			}
		}

		return $expanded;
	}

	/**
	 * Whether the call's route is one of {@see self::FREE_TEXT_ROUTES}: named by the `route`
	 * query field, or by `path` in the body of a page opened before the route moved into the URL.
	 *
	 * @param array<int, array{0: string, 1: mixed}> $pairs
	 */
	private static function is_free_text_route( array $pairs ): bool {
		foreach ( $pairs as $pair ) {
			if ( AjaxDispatcher::ROUTE_PARAM !== $pair[0] && AjaxDispatcher::LEGACY_PATH_FIELD !== $pair[0] ) {
				continue;
			}
			if ( is_string( $pair[1] ) && in_array( '/' . ltrim( (string) strtok( $pair[1], '?#' ), '/' ), self::FREE_TEXT_ROUTES, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A decoded JSON value as `[name, value]` pairs in document order, nested keys joined
	 * with dots, stopping at {@see self::MAX_PARAMS}. Walked with a stack rather than by
	 * recursion and merging, so the cost stays linear in the size of the body.
	 *
	 * @param array<mixed> $data
	 * @return array<int, array{0: string, 1: mixed}>
	 */
	private static function flatten( array $data ): array {
		$pairs = array();
		$stack = array( array( '', $data ) );

		$found = 0;
		while ( array() !== $stack && $found < self::MAX_PARAMS ) {
			list( $prefix, $node ) = array_pop( $stack );

			$children = array();
			foreach ( $node as $key => $value ) {
				$name = '' === $prefix ? (string) $key : $prefix . '.' . $key;
				if ( is_array( $value ) ) {
					$children[] = array( $name, $value );
				} elseif ( null !== $value ) {
					$pairs[] = array( $name, is_bool( $value ) ? ( $value ? '1' : '0' ) : $value );
					if ( ++$found >= self::MAX_PARAMS ) {
						break;
					}
				}
			}
			// Reversed, so the first nested value is the next one read.
			foreach ( array_reverse( $children ) as $child ) {
				$stack[] = $child;
			}
		}

		return $pairs;
	}

	/**
	 * An email address keeps its first two characters and its domain; any other value
	 * loses the secrets a URL or a token in it carries (`redirect_to`), and long values
	 * are cut. An identifier field (`id`, `rule_id`, `ids.0`) and the admin transport's
	 * route (`route`, or `path` from a page opened before the route moved into the URL:
	 * `/durabl/v1/custom-rules/<id>`) keep a long hex run: both name the plugin's own
	 * entities, which the hex shape of a secret would otherwise hide.
	 */
	public static function mask( string $value, string $name = '' ): string {
		if ( (bool) is_email( $value ) ) {
			list( $local, $domain ) = explode( '@', $value, 2 );

			return mb_substr( $local, 0, 2 ) . '••••@' . $domain;
		}

		$identifier = 1 === preg_match( self::IDENTIFIER, $name );
		$value      = Redactor::redact_text( $value, ! $identifier, Redactor::CREDENTIALS );

		return mb_strlen( $value ) > self::MAX_VALUE ? mb_substr( $value, 0, self::MAX_VALUE ) . '…' : $value;
	}
}
