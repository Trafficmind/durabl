<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.I18n.MissingTranslatorsComment -- core's translator comments, kept where core puts them.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- _doing_it_wrong() messages exactly as core passes them.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- core compares array items by their serialized form.

/**
 * WordPress 6.8's REST schema validator and sanitizer, for releases before 5.6.
 *
 * Core's own `rest_validate_value_from_schema()` gained most of the keywords the
 * plugin's routes declare between 5.3 and 5.6 (`maxLength`, `minItems`,
 * `maxItems`, `pattern`, the `uuid` format, multiple types, a validated `object`):
 * before 5.3 each of them is silently ignored and the input reaches the controller
 * unchecked. Below 5.6 {@see \Durabl\Plugin\Api\RestSchemaFallback} points every plugin route's
 * schema callbacks here instead; on 5.6 and later this class is never reached and
 * core's functions run unchanged.
 *
 * Every method is core's function of the same name without the `rest_` prefix,
 * copied from WordPress 6.8.3 (`wp-includes/rest-api.php`). Only these changes:
 * calls between the ported functions go through `self::`; core's
 * `__FUNCTION__` in a `_doing_it_wrong()` notice is spelled out as core's
 * function name; `is_ip_address()` falls back to Requests 1's `Requests_IPv6`
 * (renamed in 6.2); and the `uri` format sanitizes with `esc_url( …, 'db' )`,
 * which is what 6.8's `sanitize_url()` does and what the deprecated
 * `sanitize_url()` of older releases called with a notice. `wp_parse_list()` (5.1),
 * `rest_parse_hex_color()` (5.4) and `wp_is_uuid()` (4.9) are reached through {@see Rest}.
 * `rest_get_allowed_schema_keywords()` is not ported: nothing here calls it.
 *
 * Port, do not paraphrase (src/Compat/CLAUDE.md): an error code or message that
 * differs from core's is an old site answering differently from a current one.
 */
final class RestSchema {

	/**
	 * Validate a request argument based on details registered to the route.
	 *
	 * @since 4.7.0
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @param string           $param
	 * @return true|\WP_Error
	 */
	public static function validate_request_arg( $value, $request, $param ) {
		$attributes = $request->get_attributes();
		if ( ! isset( $attributes['args'][ $param ] ) || ! is_array( $attributes['args'][ $param ] ) ) {
			return true;
		}
		$args = $attributes['args'][ $param ];

		return self::validate_value_from_schema( $value, $args, $param );
	}

	/**
	 * Sanitize a request argument based on details registered to the route.
	 *
	 * @since 4.7.0
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @param string           $param
	 * @return mixed
	 */
	public static function sanitize_request_arg( $value, $request, $param ) {
		$attributes = $request->get_attributes();
		if ( ! isset( $attributes['args'][ $param ] ) || ! is_array( $attributes['args'][ $param ] ) ) {
			return $value;
		}
		$args = $attributes['args'][ $param ];

		return self::sanitize_value_from_schema( $value, $args, $param );
	}

	/**
	 * Parse a request argument based on details registered to the route.
	 *
	 * Runs a validation check and sanitizes the value, primarily to be used via
	 * the `sanitize_callback` arguments in the endpoint args registration.
	 *
	 * @since 4.7.0
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @param string           $param
	 * @return mixed
	 */
	public static function parse_request_arg( $value, $request, $param ) {
		$is_valid = self::validate_request_arg( $value, $request, $param );

		if ( is_wp_error( $is_valid ) ) {
			return $is_valid;
		}

		$value = self::sanitize_request_arg( $value, $request, $param );

		return $value;
	}

	/**
	 * Determines if an IP address is valid.
	 *
	 * Handles both IPv4 and IPv6 addresses.
	 *
	 * @since 4.7.0
	 *
	 * @param string $ip IP address.
	 * @return string|false The valid IP address, otherwise false.
	 */
	private static function is_ip_address( $ip ) {
		$ipv4_pattern = '/^(?:(?:25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\.){3}(?:25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)$/';

		// Requests 2 (WordPress 6.2) renamed Requests_IPv6; before it only the old name exists.
		$ipv6 = class_exists( 'WpOrg\\Requests\\Ipv6' ) ? array( 'WpOrg\\Requests\\Ipv6', 'check_ipv6' ) : array( 'Requests_IPv6', 'check_ipv6' );

		if ( 1 !== preg_match( $ipv4_pattern, $ip ) && ! call_user_func( $ipv6, $ip ) ) {
			return false;
		}

		return $ip;
	}

	/**
	 * Changes a boolean-like value into the proper boolean value.
	 *
	 * @since 4.7.0
	 *
	 * @param bool|string|int $value The value being evaluated.
	 * @return bool Returns the proper associated boolean value.
	 */
	private static function sanitize_boolean( $value ) {
		// String values are translated to `true`; make sure 'false' is false.
		if ( is_string( $value ) ) {
			$value = strtolower( $value );
			if ( in_array( $value, array( 'false', '0' ), true ) ) {
				$value = false;
			}
		}

		// Everything else will map nicely to boolean.
		return (bool) $value;
	}

	/**
	 * Determines if a given value is boolean-like.
	 *
	 * @since 4.7.0
	 *
	 * @param bool|string $maybe_bool The value being evaluated.
	 * @return bool True if a boolean, otherwise false.
	 */
	private static function is_boolean( $maybe_bool ) {
		if ( is_bool( $maybe_bool ) ) {
			return true;
		}

		if ( is_string( $maybe_bool ) ) {
			$maybe_bool = strtolower( $maybe_bool );

			$valid_boolean_values = array(
				'false',
				'true',
				'0',
				'1',
			);

			return in_array( $maybe_bool, $valid_boolean_values, true );
		}

		if ( is_int( $maybe_bool ) ) {
			return in_array( $maybe_bool, array( 0, 1 ), true );
		}

		return false;
	}

	/**
	 * Determines if a given value is integer-like.
	 *
	 * @since 5.5.0
	 *
	 * @param mixed $maybe_integer The value being evaluated.
	 * @return bool True if an integer, otherwise false.
	 */
	private static function is_integer( $maybe_integer ) {
		return is_numeric( $maybe_integer ) && round( (float) $maybe_integer ) === (float) $maybe_integer;
	}

	/**
	 * Determines if a given value is array-like.
	 *
	 * @since 5.5.0
	 *
	 * @param mixed $maybe_array The value being evaluated.
	 * @return bool
	 */
	private static function is_array( $maybe_array ) {
		if ( is_scalar( $maybe_array ) ) {
			$maybe_array = Rest::parse_list( (string) $maybe_array );
		}

		return wp_is_numeric_array( $maybe_array );
	}

	/**
	 * Converts an array-like value to an array.
	 *
	 * @since 5.5.0
	 *
	 * @param mixed $maybe_array The value being evaluated.
	 * @return array<mixed> Returns the array extracted from the value.
	 */
	private static function sanitize_array( $maybe_array ) {
		if ( is_scalar( $maybe_array ) ) {
			return Rest::parse_list( (string) $maybe_array );
		}

		if ( ! is_array( $maybe_array ) ) {
			return array();
		}

		// Normalize to numeric array so nothing unexpected is in the keys.
		return array_values( $maybe_array );
	}

	/**
	 * Determines if a given value is object-like.
	 *
	 * @since 5.5.0
	 *
	 * @param mixed $maybe_object The value being evaluated.
	 * @return bool True if object like, otherwise false.
	 */
	private static function is_object( $maybe_object ) {
		if ( '' === $maybe_object ) {
			return true;
		}

		if ( $maybe_object instanceof \stdClass ) {
			return true;
		}

		if ( $maybe_object instanceof \JsonSerializable ) {
			$maybe_object = $maybe_object->jsonSerialize();
		}

		return is_array( $maybe_object );
	}

	/**
	 * Converts an object-like value to an array.
	 *
	 * @since 5.5.0
	 *
	 * @param mixed $maybe_object The value being evaluated.
	 * @return array<mixed> Returns the object extracted from the value as an associative array.
	 */
	private static function sanitize_object( $maybe_object ) {
		if ( '' === $maybe_object ) {
			return array();
		}

		if ( $maybe_object instanceof \stdClass ) {
			return (array) $maybe_object;
		}

		if ( $maybe_object instanceof \JsonSerializable ) {
			$maybe_object = $maybe_object->jsonSerialize();
		}

		if ( ! is_array( $maybe_object ) ) {
			return array();
		}

		return $maybe_object;
	}

	/**
	 * Gets the best type for a value.
	 *
	 * @since 5.5.0
	 *
	 * @param mixed    $value The value to check.
	 * @param string[] $types The list of possible types.
	 * @return string The best matching type, an empty string if no types match.
	 */
	private static function get_best_type_for_value( $value, $types ) {
		static $checks = array(
			'array'   => array( self::class, 'is_array' ),
			'object'  => array( self::class, 'is_object' ),
			'integer' => array( self::class, 'is_integer' ),
			'number'  => 'is_numeric',
			'boolean' => array( self::class, 'is_boolean' ),
			'string'  => 'is_string',
			'null'    => 'is_null',
		);

		/*
		 * Both arrays and objects allow empty strings to be converted to their types.
		 * But the best answer for this type is a string.
		 */
		if ( '' === $value && in_array( 'string', $types, true ) ) {
			return 'string';
		}

		foreach ( $types as $type ) {
			if ( isset( $checks[ $type ] ) && $checks[ $type ]( $value ) ) {
				return $type;
			}
		}

		return '';
	}

	/**
	 * Handles getting the best type for a multi-type schema.
	 *
	 * This is a wrapper for {@see self::get_best_type_for_value()} that handles
	 * backward compatibility for schemas that use invalid types.
	 *
	 * @since 5.5.0
	 *
	 * @param mixed                $value The value to check.
	 * @param array<string, mixed> $args  The schema array to use.
	 * @param string               $param The parameter name, used in error messages.
	 * @return string
	 */
	private static function handle_multi_type_schema( $value, $args, $param = '' ) {
		$allowed_types = array( 'array', 'object', 'string', 'number', 'integer', 'boolean', 'null' );
		$invalid_types = array_diff( $args['type'], $allowed_types );

		if ( array() !== $invalid_types ) {
			_doing_it_wrong(
				'rest_handle_multi_type_schema',
				/* translators: 1: Parameter, 2: List of allowed types. */
				wp_sprintf( __( 'The "type" schema keyword for %1$s can only contain the built-in types: %2$l.', 'durabl' ), $param, $allowed_types ),
				'5.5.0'
			);
		}

		$best_type = self::get_best_type_for_value( $value, $args['type'] );

		if ( '' === $best_type ) {
			if ( array() === $invalid_types ) {
				return '';
			}

			// Backward compatibility for previous behavior which allowed the value if there was an invalid type used.
			$best_type = reset( $invalid_types );
		}

		return $best_type;
	}

	/**
	 * Checks if an array is made up of unique items.
	 *
	 * @since 5.5.0
	 *
	 * @param array<mixed> $input_array The array to check.
	 * @return bool True if the array contains unique items, false otherwise.
	 */
	private static function validate_array_contains_unique_items( $input_array ) {
		$seen = array();

		foreach ( $input_array as $item ) {
			$stabilized = self::stabilize_value( $item );
			$key        = serialize( $stabilized );

			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;

				continue;
			}

			return false;
		}

		return true;
	}

	/**
	 * Stabilizes a value following JSON Schema semantics.
	 *
	 * For lists, order is preserved. For objects, properties are reordered alphabetically.
	 *
	 * @since 5.5.0
	 *
	 * @param mixed $value The value to stabilize. Must already be sanitized. Objects should have been converted to arrays.
	 * @return mixed The stabilized value.
	 */
	private static function stabilize_value( $value ) {
		if ( is_scalar( $value ) || is_null( $value ) ) {
			return $value;
		}

		if ( is_object( $value ) ) {
			_doing_it_wrong( 'rest_stabilize_value', __( 'Cannot stabilize objects. Convert the object to an array first.', 'durabl' ), '5.5.0' );

			return $value;
		}

		ksort( $value );

		foreach ( $value as $k => $v ) {
			$value[ $k ] = self::stabilize_value( $v );
		}

		return $value;
	}

	/**
	 * Validates if the JSON Schema pattern matches a value.
	 *
	 * @since 5.6.0
	 *
	 * @param string $pattern The pattern to match against.
	 * @param string $value   The value to check.
	 * @return bool           True if the pattern matches the given value, false otherwise.
	 */
	private static function validate_json_schema_pattern( $pattern, $value ) {
		$escaped_pattern = str_replace( '#', '\\#', $pattern );

		return 1 === preg_match( '#' . $escaped_pattern . '#u', $value );
	}

	/**
	 * Finds the schema for a property using the patternProperties keyword.
	 *
	 * @since 5.6.0
	 *
	 * @param string               $property The property name to check.
	 * @param array<string, mixed> $args     The schema array to use.
	 * @return array<string, mixed>|null The schema of matching pattern property, or null if no patterns match.
	 */
	private static function find_matching_pattern_property_schema( $property, $args ) {
		if ( isset( $args['patternProperties'] ) ) {
			foreach ( $args['patternProperties'] as $pattern => $child_schema ) {
				if ( self::validate_json_schema_pattern( $pattern, $property ) ) {
					return $child_schema;
				}
			}
		}

		return null;
	}

	/**
	 * Formats a combining operation error into a WP_Error object.
	 *
	 * @since 5.6.0
	 *
	 * @param string $param The parameter name.
	 * @param array{error_object: \WP_Error, schema: array<string, mixed>, index: int} $error The error details.
	 * @return \WP_Error
	 */
	private static function format_combining_operation_error( $param, $error ) {
		$position = $error['index'];
		$reason   = $error['error_object']->get_error_message();

		if ( isset( $error['schema']['title'] ) ) {
			$title = $error['schema']['title'];

			return new \WP_Error(
				'rest_no_matching_schema',
				/* translators: 1: Parameter, 2: Schema title, 3: Reason. */
				sprintf( __( '%1$s is not a valid %2$s. Reason: %3$s', 'durabl' ), $param, $title, $reason ),
				array( 'position' => $position )
			);
		}

		return new \WP_Error(
			'rest_no_matching_schema',
			/* translators: 1: Parameter, 2: Reason. */
			sprintf( __( '%1$s does not match the expected format. Reason: %2$s', 'durabl' ), $param, $reason ),
			array( 'position' => $position )
		);
	}

	/**
	 * Gets the error of combining operation.
	 *
	 * @since 5.6.0
	 *
	 * @param mixed  $value The value to validate.
	 * @param string $param The parameter name, used in error messages.
	 * @param array<int, array{error_object: \WP_Error, schema: array<string, mixed>, index: int}> $errors The errors array, to search for possible error.
	 * @return \WP_Error      The combining operation error.
	 */
	private static function get_combining_operation_error( $value, $param, $errors ) {
		// If there is only one error, simply return it.
		if ( 1 === count( $errors ) ) {
			return self::format_combining_operation_error( $param, $errors[0] );
		}

		// Filter out all errors related to type validation.
		$filtered_errors = array();
		foreach ( $errors as $error ) {
			$error_code = $error['error_object']->get_error_code();
			$error_data = $error['error_object']->get_error_data();

			if ( 'rest_invalid_type' !== $error_code || ( isset( $error_data['param'] ) && $param !== $error_data['param'] ) ) {
				$filtered_errors[] = $error;
			}
		}

		// If there is only one error left, simply return it.
		if ( 1 === count( $filtered_errors ) ) {
			return self::format_combining_operation_error( $param, $filtered_errors[0] );
		}

		// If there are only errors related to object validation, try choosing the most appropriate one.
		if ( count( $filtered_errors ) > 1 && 'object' === $filtered_errors[0]['schema']['type'] ) {
			$result = null;
			$number = 0;

			foreach ( $filtered_errors as $error ) {
				if ( isset( $error['schema']['properties'] ) ) {
					$n = count( array_intersect_key( $error['schema']['properties'], $value ) );
					if ( $n > $number ) {
						$result = $error;
						$number = $n;
					}
				}
			}

			if ( null !== $result ) {
				return self::format_combining_operation_error( $param, $result );
			}
		}

		// If each schema has a title, include those titles in the error message.
		$schema_titles = array();
		foreach ( $errors as $error ) {
			if ( isset( $error['schema']['title'] ) ) {
				$schema_titles[] = $error['schema']['title'];
			}
		}

		if ( count( $schema_titles ) === count( $errors ) ) {
			/* translators: 1: Parameter, 2: Schema titles. */
			return new \WP_Error( 'rest_no_matching_schema', wp_sprintf( __( '%1$s is not a valid %2$l.', 'durabl' ), $param, $schema_titles ) );
		}

		/* translators: %s: Parameter. */
		return new \WP_Error( 'rest_no_matching_schema', sprintf( __( '%s does not match any of the expected formats.', 'durabl' ), $param ) );
	}

	/**
	 * Finds the matching schema among the "anyOf" schemas.
	 *
	 * @since 5.6.0
	 *
	 * @param mixed                $value The value to validate.
	 * @param array<string, mixed> $args  The schema array to use.
	 * @param string               $param The parameter name, used in error messages.
	 * @return array<string, mixed>|\WP_Error The matching schema or WP_Error instance if all schemas do not match.
	 */
	private static function find_any_matching_schema( $value, $args, $param ) {
		$errors = array();

		foreach ( $args['anyOf'] as $index => $schema ) {
			if ( ! isset( $schema['type'] ) && isset( $args['type'] ) ) {
				$schema['type'] = $args['type'];
			}

			$is_valid = self::validate_value_from_schema( $value, $schema, $param );
			if ( ! is_wp_error( $is_valid ) ) {
				return $schema;
			}

			$errors[] = array(
				'error_object' => $is_valid,
				'schema'       => $schema,
				'index'        => $index,
			);
		}

		return self::get_combining_operation_error( $value, $param, $errors );
	}

	/**
	 * Finds the matching schema among the "oneOf" schemas.
	 *
	 * @since 5.6.0
	 *
	 * @param mixed                $value                  The value to validate.
	 * @param array<string, mixed> $args                   The schema array to use.
	 * @param string               $param                  The parameter name, used in error messages.
	 * @param bool                 $stop_after_first_match Optional. Whether the process should stop after the first successful match.
	 * @return array<string, mixed>|\WP_Error The matching schema or WP_Error instance if the number of matching schemas is not equal to one.
	 */
	private static function find_one_matching_schema( $value, $args, $param, $stop_after_first_match = false ) {
		$matching_schemas = array();
		$errors           = array();

		foreach ( $args['oneOf'] as $index => $schema ) {
			if ( ! isset( $schema['type'] ) && isset( $args['type'] ) ) {
				$schema['type'] = $args['type'];
			}

			$is_valid = self::validate_value_from_schema( $value, $schema, $param );
			if ( ! is_wp_error( $is_valid ) ) {
				if ( $stop_after_first_match ) {
					return $schema;
				}

				$matching_schemas[] = array(
					'schema_object' => $schema,
					'index'         => $index,
				);
			} else {
				$errors[] = array(
					'error_object' => $is_valid,
					'schema'       => $schema,
					'index'        => $index,
				);
			}
		}

		if ( array() === $matching_schemas ) {
			return self::get_combining_operation_error( $value, $param, $errors );
		}

		if ( count( $matching_schemas ) > 1 ) {
			$schema_positions = array();
			$schema_titles    = array();

			foreach ( $matching_schemas as $schema ) {
				$schema_positions[] = $schema['index'];

				if ( isset( $schema['schema_object']['title'] ) ) {
					$schema_titles[] = $schema['schema_object']['title'];
				}
			}

			// If each schema has a title, include those titles in the error message.
			if ( count( $schema_titles ) === count( $matching_schemas ) ) {
				return new \WP_Error(
					'rest_one_of_multiple_matches',
					/* translators: 1: Parameter, 2: Schema titles. */
					wp_sprintf( __( '%1$s matches %2$l, but should match only one.', 'durabl' ), $param, $schema_titles ),
					array( 'positions' => $schema_positions )
				);
			}

			return new \WP_Error(
				'rest_one_of_multiple_matches',
				/* translators: %s: Parameter. */
				sprintf( __( '%s matches more than one of the expected formats.', 'durabl' ), $param ),
				array( 'positions' => $schema_positions )
			);
		}

		return $matching_schemas[0]['schema_object'];
	}

	/**
	 * Checks the equality of two values, following JSON Schema semantics.
	 *
	 * Property order is ignored for objects.
	 *
	 * Values must have been previously sanitized/coerced to their native types.
	 *
	 * @since 5.7.0
	 *
	 * @param mixed $value1 The first value to check.
	 * @param mixed $value2 The second value to check.
	 * @return bool True if the values are equal or false otherwise.
	 */
	private static function are_values_equal( $value1, $value2 ) {
		if ( is_array( $value1 ) && is_array( $value2 ) ) {
			if ( count( $value1 ) !== count( $value2 ) ) {
				return false;
			}

			foreach ( $value1 as $index => $value ) {
				if ( ! array_key_exists( $index, $value2 ) || ! self::are_values_equal( $value, $value2[ $index ] ) ) {
					return false;
				}
			}

			return true;
		}

		if ( ( is_int( $value1 ) && is_float( $value2 ) )
			|| ( is_float( $value1 ) && is_int( $value2 ) )
		) {
			return (float) $value1 === (float) $value2;
		}

		return $value1 === $value2;
	}

	/**
	 * Validates that the given value is a member of the JSON Schema "enum".
	 *
	 * @since 5.7.0
	 *
	 * @param mixed                $value The value to validate.
	 * @param array<string, mixed> $args  The schema array to use.
	 * @param string               $param The parameter name, used in error messages.
	 * @return true|\WP_Error True if the "enum" contains the value or a WP_Error instance otherwise.
	 */
	private static function validate_enum( $value, $args, $param ) {
		$sanitized_value = self::sanitize_value_from_schema( $value, $args, $param );
		if ( is_wp_error( $sanitized_value ) ) {
			return $sanitized_value;
		}

		foreach ( $args['enum'] as $enum_value ) {
			if ( self::are_values_equal( $sanitized_value, $enum_value ) ) {
				return true;
			}
		}

		$encoded_enum_values = array();
		foreach ( $args['enum'] as $enum_value ) {
			$encoded_enum_values[] = is_scalar( $enum_value ) ? $enum_value : wp_json_encode( $enum_value );
		}

		if ( count( $encoded_enum_values ) === 1 ) {
			/* translators: 1: Parameter, 2: Valid values. */
			return new \WP_Error( 'rest_not_in_enum', wp_sprintf( __( '%1$s is not %2$s.', 'durabl' ), $param, $encoded_enum_values[0] ) );
		}

		/* translators: 1: Parameter, 2: List of valid values. */
		return new \WP_Error( 'rest_not_in_enum', wp_sprintf( __( '%1$s is not one of %2$l.', 'durabl' ), $param, $encoded_enum_values ) );
	}

	/**
	 * Validate a value based on a schema.
	 *
	 * @since 4.7.0
	 * @since 4.9.0 Support the "object" type.
	 * @since 5.2.0 Support validating "additionalProperties" against a schema.
	 * @since 5.3.0 Support multiple types.
	 * @since 5.4.0 Convert an empty string to an empty object.
	 * @since 5.5.0 Add the "uuid" and "hex-color" formats.
	 *              Support the "minLength", "maxLength" and "pattern" keywords for strings.
	 *              Support the "minItems", "maxItems" and "uniqueItems" keywords for arrays.
	 *              Validate required properties.
	 * @since 5.6.0 Support the "minProperties" and "maxProperties" keywords for objects.
	 *              Support the "multipleOf" keyword for numbers and integers.
	 *              Support the "patternProperties" keyword for objects.
	 *              Support the "anyOf" and "oneOf" keywords.
	 *
	 * @param mixed                $value The value to validate.
	 * @param array<string, mixed> $args  Schema array to use for validation.
	 * @param string               $param The parameter name, used in error messages.
	 * @return true|\WP_Error
	 */
	public static function validate_value_from_schema( $value, $args, $param = '' ) {
		if ( isset( $args['anyOf'] ) ) {
			$matching_schema = self::find_any_matching_schema( $value, $args, $param );
			if ( is_wp_error( $matching_schema ) ) {
				return $matching_schema;
			}

			if ( ! isset( $args['type'] ) && isset( $matching_schema['type'] ) ) {
				$args['type'] = $matching_schema['type'];
			}
		}

		if ( isset( $args['oneOf'] ) ) {
			$matching_schema = self::find_one_matching_schema( $value, $args, $param );
			if ( is_wp_error( $matching_schema ) ) {
				return $matching_schema;
			}

			if ( ! isset( $args['type'] ) && isset( $matching_schema['type'] ) ) {
				$args['type'] = $matching_schema['type'];
			}
		}

		$allowed_types = array( 'array', 'object', 'string', 'number', 'integer', 'boolean', 'null' );

		if ( ! isset( $args['type'] ) ) {
			/* translators: %s: Parameter. */
			_doing_it_wrong( 'rest_validate_value_from_schema', sprintf( __( 'The "type" schema keyword for %s is required.', 'durabl' ), $param ), '5.5.0' );
		}

		if ( is_array( $args['type'] ) ) {
			$best_type = self::handle_multi_type_schema( $value, $args, $param );

			if ( '' === $best_type ) {
				return new \WP_Error(
					'rest_invalid_type',
					/* translators: 1: Parameter, 2: List of types. */
					sprintf( __( '%1$s is not of type %2$s.', 'durabl' ), $param, implode( ',', $args['type'] ) ),
					array( 'param' => $param )
				);
			}

			$args['type'] = $best_type;
		}

		if ( ! in_array( $args['type'], $allowed_types, true ) ) {
			_doing_it_wrong(
				'rest_validate_value_from_schema',
				/* translators: 1: Parameter, 2: The list of allowed types. */
				wp_sprintf( __( 'The "type" schema keyword for %1$s can only be one of the built-in types: %2$l.', 'durabl' ), $param, $allowed_types ),
				'5.5.0'
			);
		}

		switch ( $args['type'] ) {
			case 'null':
				$is_valid = self::validate_null_value_from_schema( $value, $param );
				break;
			case 'boolean':
				$is_valid = self::validate_boolean_value_from_schema( $value, $param );
				break;
			case 'object':
				$is_valid = self::validate_object_value_from_schema( $value, $args, $param );
				break;
			case 'array':
				$is_valid = self::validate_array_value_from_schema( $value, $args, $param );
				break;
			case 'number':
				$is_valid = self::validate_number_value_from_schema( $value, $args, $param );
				break;
			case 'string':
				$is_valid = self::validate_string_value_from_schema( $value, $args, $param );
				break;
			case 'integer':
				$is_valid = self::validate_integer_value_from_schema( $value, $args, $param );
				break;
			default:
				$is_valid = true;
				break;
		}

		if ( is_wp_error( $is_valid ) ) {
			return $is_valid;
		}

		if ( ! empty( $args['enum'] ) ) {
			$enum_contains_value = self::validate_enum( $value, $args, $param );
			if ( is_wp_error( $enum_contains_value ) ) {
				return $enum_contains_value;
			}
		}

		/*
		 * The "format" keyword should only be applied to strings. However, for backward compatibility,
		 * we allow the "format" keyword if the type keyword was not specified, or was set to an invalid value.
		 */
		if ( isset( $args['format'] )
			&& ( ! isset( $args['type'] ) || 'string' === $args['type'] || ! in_array( $args['type'], $allowed_types, true ) )
		) {
			switch ( $args['format'] ) {
				case 'hex-color':
					if ( false === Rest::parse_hex_color( $value ) ) {
						return new \WP_Error( 'rest_invalid_hex_color', __( 'Invalid hex color.', 'durabl' ) );
					}
					break;

				case 'date-time':
					if ( false === rest_parse_date( $value ) ) {
						return new \WP_Error( 'rest_invalid_date', __( 'Invalid date.', 'durabl' ) );
					}
					break;

				case 'email':
					if ( ! (bool) is_email( $value ) ) {
						return new \WP_Error( 'rest_invalid_email', __( 'Invalid email address.', 'durabl' ) );
					}
					break;
				case 'ip':
					if ( false === self::is_ip_address( $value ) ) {
						/* translators: %s: IP address. */
						return new \WP_Error( 'rest_invalid_ip', sprintf( __( '%s is not a valid IP address.', 'durabl' ), $param ) );
					}
					break;
				case 'uuid':
					if ( ! Rest::is_uuid( $value ) ) {
						/* translators: %s: The name of a JSON field expecting a valid UUID. */
						return new \WP_Error( 'rest_invalid_uuid', sprintf( __( '%s is not a valid UUID.', 'durabl' ), $param ) );
					}
					break;
			}
		}

		return true;
	}

	/**
	 * Validates a null value based on a schema.
	 *
	 * @since 5.7.0
	 *
	 * @param mixed  $value The value to validate.
	 * @param string $param The parameter name, used in error messages.
	 * @return true|\WP_Error
	 */
	private static function validate_null_value_from_schema( $value, $param ) {
		if ( null !== $value ) {
			return new \WP_Error(
				'rest_invalid_type',
				/* translators: 1: Parameter, 2: Type name. */
				sprintf( __( '%1$s is not of type %2$s.', 'durabl' ), $param, 'null' ),
				array( 'param' => $param )
			);
		}

		return true;
	}

	/**
	 * Validates a boolean value based on a schema.
	 *
	 * @since 5.7.0
	 *
	 * @param mixed  $value The value to validate.
	 * @param string $param The parameter name, used in error messages.
	 * @return true|\WP_Error
	 */
	private static function validate_boolean_value_from_schema( $value, $param ) {
		if ( ! self::is_boolean( $value ) ) {
			return new \WP_Error(
				'rest_invalid_type',
				/* translators: 1: Parameter, 2: Type name. */
				sprintf( __( '%1$s is not of type %2$s.', 'durabl' ), $param, 'boolean' ),
				array( 'param' => $param )
			);
		}

		return true;
	}

	/**
	 * Validates an object value based on a schema.
	 *
	 * @since 5.7.0
	 *
	 * @param mixed                $value The value to validate.
	 * @param array<string, mixed> $args  Schema array to use for validation.
	 * @param string               $param The parameter name, used in error messages.
	 * @return true|\WP_Error
	 */
	private static function validate_object_value_from_schema( $value, $args, $param ) {
		if ( ! self::is_object( $value ) ) {
			return new \WP_Error(
				'rest_invalid_type',
				/* translators: 1: Parameter, 2: Type name. */
				sprintf( __( '%1$s is not of type %2$s.', 'durabl' ), $param, 'object' ),
				array( 'param' => $param )
			);
		}

		$value = self::sanitize_object( $value );

		if ( isset( $args['required'] ) && is_array( $args['required'] ) ) { // schema version 4
			foreach ( $args['required'] as $name ) {
				if ( ! array_key_exists( $name, $value ) ) {
					return new \WP_Error(
						'rest_property_required',
						/* translators: 1: Property of an object, 2: Parameter. */
						sprintf( __( '%1$s is a required property of %2$s.', 'durabl' ), $name, $param )
					);
				}
			}
		} elseif ( isset( $args['properties'] ) ) { // schema version 3
			foreach ( $args['properties'] as $name => $property ) {
				if ( isset( $property['required'] ) && true === $property['required'] && ! array_key_exists( $name, $value ) ) {
					return new \WP_Error(
						'rest_property_required',
						/* translators: 1: Property of an object, 2: Parameter. */
						sprintf( __( '%1$s is a required property of %2$s.', 'durabl' ), $name, $param )
					);
				}
			}
		}

		foreach ( $value as $property => $v ) {
			if ( isset( $args['properties'][ $property ] ) ) {
				$is_valid = self::validate_value_from_schema( $v, $args['properties'][ $property ], $param . '[' . $property . ']' );
				if ( is_wp_error( $is_valid ) ) {
					return $is_valid;
				}
				continue;
			}

			// An integer key is matched as its decimal string, as preg_match() would read it.
			$pattern_property_schema = self::find_matching_pattern_property_schema( (string) $property, $args );
			if ( null !== $pattern_property_schema ) {
				$is_valid = self::validate_value_from_schema( $v, $pattern_property_schema, $param . '[' . $property . ']' );
				if ( is_wp_error( $is_valid ) ) {
					return $is_valid;
				}
				continue;
			}

			if ( isset( $args['additionalProperties'] ) ) {
				if ( false === $args['additionalProperties'] ) {
					return new \WP_Error(
						'rest_additional_properties_forbidden',
						/* translators: %s: Property of an object. */
						sprintf( __( '%1$s is not a valid property of Object.', 'durabl' ), $property )
					);
				}

				if ( is_array( $args['additionalProperties'] ) ) {
					$is_valid = self::validate_value_from_schema( $v, $args['additionalProperties'], $param . '[' . $property . ']' );
					if ( is_wp_error( $is_valid ) ) {
						return $is_valid;
					}
				}
			}
		}

		if ( isset( $args['minProperties'] ) && count( $value ) < $args['minProperties'] ) {
			return new \WP_Error(
				'rest_too_few_properties',
				sprintf(
					/* translators: 1: Parameter, 2: Number. */
					_n(
						'%1$s must contain at least %2$s property.',
						'%1$s must contain at least %2$s properties.',
						$args['minProperties'],
						'durabl'
					),
					$param,
					number_format_i18n( $args['minProperties'] )
				)
			);
		}

		if ( isset( $args['maxProperties'] ) && count( $value ) > $args['maxProperties'] ) {
			return new \WP_Error(
				'rest_too_many_properties',
				sprintf(
					/* translators: 1: Parameter, 2: Number. */
					_n(
						'%1$s must contain at most %2$s property.',
						'%1$s must contain at most %2$s properties.',
						$args['maxProperties'],
						'durabl'
					),
					$param,
					number_format_i18n( $args['maxProperties'] )
				)
			);
		}

		return true;
	}

	/**
	 * Validates an array value based on a schema.
	 *
	 * @since 5.7.0
	 *
	 * @param mixed                $value The value to validate.
	 * @param array<string, mixed> $args  Schema array to use for validation.
	 * @param string               $param The parameter name, used in error messages.
	 * @return true|\WP_Error
	 */
	private static function validate_array_value_from_schema( $value, $args, $param ) {
		if ( ! self::is_array( $value ) ) {
			return new \WP_Error(
				'rest_invalid_type',
				/* translators: 1: Parameter, 2: Type name. */
				sprintf( __( '%1$s is not of type %2$s.', 'durabl' ), $param, 'array' ),
				array( 'param' => $param )
			);
		}

		$value = self::sanitize_array( $value );

		if ( isset( $args['items'] ) ) {
			foreach ( $value as $index => $v ) {
				$is_valid = self::validate_value_from_schema( $v, $args['items'], $param . '[' . $index . ']' );
				if ( is_wp_error( $is_valid ) ) {
					return $is_valid;
				}
			}
		}

		if ( isset( $args['minItems'] ) && count( $value ) < $args['minItems'] ) {
			return new \WP_Error(
				'rest_too_few_items',
				sprintf(
					/* translators: 1: Parameter, 2: Number. */
					_n(
						'%1$s must contain at least %2$s item.',
						'%1$s must contain at least %2$s items.',
						$args['minItems'],
						'durabl'
					),
					$param,
					number_format_i18n( $args['minItems'] )
				)
			);
		}

		if ( isset( $args['maxItems'] ) && count( $value ) > $args['maxItems'] ) {
			return new \WP_Error(
				'rest_too_many_items',
				sprintf(
					/* translators: 1: Parameter, 2: Number. */
					_n(
						'%1$s must contain at most %2$s item.',
						'%1$s must contain at most %2$s items.',
						$args['maxItems'],
						'durabl'
					),
					$param,
					number_format_i18n( $args['maxItems'] )
				)
			);
		}

		if ( ! empty( $args['uniqueItems'] ) && ! self::validate_array_contains_unique_items( $value ) ) {
			/* translators: %s: Parameter. */
			return new \WP_Error( 'rest_duplicate_items', sprintf( __( '%s has duplicate items.', 'durabl' ), $param ) );
		}

		return true;
	}

	/**
	 * Validates a number value based on a schema.
	 *
	 * @since 5.7.0
	 *
	 * @param mixed                $value The value to validate.
	 * @param array<string, mixed> $args  Schema array to use for validation.
	 * @param string               $param The parameter name, used in error messages.
	 * @return true|\WP_Error
	 */
	private static function validate_number_value_from_schema( $value, $args, $param ) {
		if ( ! is_numeric( $value ) ) {
			return new \WP_Error(
				'rest_invalid_type',
				/* translators: 1: Parameter, 2: Type name. */
				sprintf( __( '%1$s is not of type %2$s.', 'durabl' ), $param, $args['type'] ),
				array( 'param' => $param )
			);
		}

		if ( isset( $args['multipleOf'] ) && fmod( (float) $value, $args['multipleOf'] ) !== 0.0 ) {
			return new \WP_Error(
				'rest_invalid_multiple',
				/* translators: 1: Parameter, 2: Multiplier. */
				sprintf( __( '%1$s must be a multiple of %2$s.', 'durabl' ), $param, $args['multipleOf'] )
			);
		}

		if ( isset( $args['minimum'] ) && ! isset( $args['maximum'] ) ) {
			if ( ! empty( $args['exclusiveMinimum'] ) && $value <= $args['minimum'] ) {
				return new \WP_Error(
					'rest_out_of_bounds',
					/* translators: 1: Parameter, 2: Minimum number. */
					sprintf( __( '%1$s must be greater than %2$d', 'durabl' ), $param, $args['minimum'] )
				);
			}

			if ( empty( $args['exclusiveMinimum'] ) && $value < $args['minimum'] ) {
				return new \WP_Error(
					'rest_out_of_bounds',
					/* translators: 1: Parameter, 2: Minimum number. */
					sprintf( __( '%1$s must be greater than or equal to %2$d', 'durabl' ), $param, $args['minimum'] )
				);
			}
		}

		if ( isset( $args['maximum'] ) && ! isset( $args['minimum'] ) ) {
			if ( ! empty( $args['exclusiveMaximum'] ) && $value >= $args['maximum'] ) {
				return new \WP_Error(
					'rest_out_of_bounds',
					/* translators: 1: Parameter, 2: Maximum number. */
					sprintf( __( '%1$s must be less than %2$d', 'durabl' ), $param, $args['maximum'] )
				);
			}

			if ( empty( $args['exclusiveMaximum'] ) && $value > $args['maximum'] ) {
				return new \WP_Error(
					'rest_out_of_bounds',
					/* translators: 1: Parameter, 2: Maximum number. */
					sprintf( __( '%1$s must be less than or equal to %2$d', 'durabl' ), $param, $args['maximum'] )
				);
			}
		}

		if ( isset( $args['minimum'], $args['maximum'] ) ) {
			if ( ! empty( $args['exclusiveMinimum'] ) && ! empty( $args['exclusiveMaximum'] ) ) {
				if ( $value >= $args['maximum'] || $value <= $args['minimum'] ) {
					return new \WP_Error(
						'rest_out_of_bounds',
						sprintf(
							/* translators: 1: Parameter, 2: Minimum number, 3: Maximum number. */
							__( '%1$s must be between %2$d (exclusive) and %3$d (exclusive)', 'durabl' ),
							$param,
							$args['minimum'],
							$args['maximum']
						)
					);
				}
			}

			if ( ! empty( $args['exclusiveMinimum'] ) && empty( $args['exclusiveMaximum'] ) ) {
				if ( $value > $args['maximum'] || $value <= $args['minimum'] ) {
					return new \WP_Error(
						'rest_out_of_bounds',
						sprintf(
							/* translators: 1: Parameter, 2: Minimum number, 3: Maximum number. */
							__( '%1$s must be between %2$d (exclusive) and %3$d (inclusive)', 'durabl' ),
							$param,
							$args['minimum'],
							$args['maximum']
						)
					);
				}
			}

			if ( ! empty( $args['exclusiveMaximum'] ) && empty( $args['exclusiveMinimum'] ) ) {
				if ( $value >= $args['maximum'] || $value < $args['minimum'] ) {
					return new \WP_Error(
						'rest_out_of_bounds',
						sprintf(
							/* translators: 1: Parameter, 2: Minimum number, 3: Maximum number. */
							__( '%1$s must be between %2$d (inclusive) and %3$d (exclusive)', 'durabl' ),
							$param,
							$args['minimum'],
							$args['maximum']
						)
					);
				}
			}

			if ( empty( $args['exclusiveMinimum'] ) && empty( $args['exclusiveMaximum'] ) ) {
				if ( $value > $args['maximum'] || $value < $args['minimum'] ) {
					return new \WP_Error(
						'rest_out_of_bounds',
						sprintf(
							/* translators: 1: Parameter, 2: Minimum number, 3: Maximum number. */
							__( '%1$s must be between %2$d (inclusive) and %3$d (inclusive)', 'durabl' ),
							$param,
							$args['minimum'],
							$args['maximum']
						)
					);
				}
			}
		}

		return true;
	}

	/**
	 * Validates a string value based on a schema.
	 *
	 * @since 5.7.0
	 *
	 * @param mixed                $value The value to validate.
	 * @param array<string, mixed> $args  Schema array to use for validation.
	 * @param string               $param The parameter name, used in error messages.
	 * @return true|\WP_Error
	 */
	private static function validate_string_value_from_schema( $value, $args, $param ) {
		if ( ! is_string( $value ) ) {
			return new \WP_Error(
				'rest_invalid_type',
				/* translators: 1: Parameter, 2: Type name. */
				sprintf( __( '%1$s is not of type %2$s.', 'durabl' ), $param, 'string' ),
				array( 'param' => $param )
			);
		}

		if ( isset( $args['minLength'] ) && mb_strlen( $value ) < $args['minLength'] ) {
			return new \WP_Error(
				'rest_too_short',
				sprintf(
					/* translators: 1: Parameter, 2: Number of characters. */
					_n(
						'%1$s must be at least %2$s character long.',
						'%1$s must be at least %2$s characters long.',
						$args['minLength'],
						'durabl'
					),
					$param,
					number_format_i18n( $args['minLength'] )
				)
			);
		}

		if ( isset( $args['maxLength'] ) && mb_strlen( $value ) > $args['maxLength'] ) {
			return new \WP_Error(
				'rest_too_long',
				sprintf(
					/* translators: 1: Parameter, 2: Number of characters. */
					_n(
						'%1$s must be at most %2$s character long.',
						'%1$s must be at most %2$s characters long.',
						$args['maxLength'],
						'durabl'
					),
					$param,
					number_format_i18n( $args['maxLength'] )
				)
			);
		}

		if ( isset( $args['pattern'] ) && ! self::validate_json_schema_pattern( $args['pattern'], $value ) ) {
			return new \WP_Error(
				'rest_invalid_pattern',
				/* translators: 1: Parameter, 2: Pattern. */
				sprintf( __( '%1$s does not match pattern %2$s.', 'durabl' ), $param, $args['pattern'] )
			);
		}

		return true;
	}

	/**
	 * Validates an integer value based on a schema.
	 *
	 * @since 5.7.0
	 *
	 * @param mixed                $value The value to validate.
	 * @param array<string, mixed> $args  Schema array to use for validation.
	 * @param string               $param The parameter name, used in error messages.
	 * @return true|\WP_Error
	 */
	private static function validate_integer_value_from_schema( $value, $args, $param ) {
		$is_valid_number = self::validate_number_value_from_schema( $value, $args, $param );
		if ( is_wp_error( $is_valid_number ) ) {
			return $is_valid_number;
		}

		if ( ! self::is_integer( $value ) ) {
			return new \WP_Error(
				'rest_invalid_type',
				/* translators: 1: Parameter, 2: Type name. */
				sprintf( __( '%1$s is not of type %2$s.', 'durabl' ), $param, 'integer' ),
				array( 'param' => $param )
			);
		}

		return true;
	}

	/**
	 * Sanitize a value based on a schema.
	 *
	 * @since 4.7.0
	 * @since 5.5.0 Added the `$param` parameter.
	 * @since 5.6.0 Support the "anyOf" and "oneOf" keywords.
	 * @since 5.9.0 Added `text-field` and `textarea-field` formats.
	 *
	 * @param mixed                $value The value to sanitize.
	 * @param array<string, mixed> $args  Schema array to use for sanitization.
	 * @param string               $param The parameter name, used in error messages.
	 * @return mixed|\WP_Error The sanitized value or a WP_Error instance if the value cannot be safely sanitized.
	 */
	public static function sanitize_value_from_schema( $value, $args, $param = '' ) {
		if ( isset( $args['anyOf'] ) ) {
			$matching_schema = self::find_any_matching_schema( $value, $args, $param );
			if ( is_wp_error( $matching_schema ) ) {
				return $matching_schema;
			}

			if ( ! isset( $args['type'] ) ) {
				$args['type'] = $matching_schema['type'];
			}

			$value = self::sanitize_value_from_schema( $value, $matching_schema, $param );
		}

		if ( isset( $args['oneOf'] ) ) {
			$matching_schema = self::find_one_matching_schema( $value, $args, $param );
			if ( is_wp_error( $matching_schema ) ) {
				return $matching_schema;
			}

			if ( ! isset( $args['type'] ) ) {
				$args['type'] = $matching_schema['type'];
			}

			$value = self::sanitize_value_from_schema( $value, $matching_schema, $param );
		}

		$allowed_types = array( 'array', 'object', 'string', 'number', 'integer', 'boolean', 'null' );

		if ( ! isset( $args['type'] ) ) {
			/* translators: %s: Parameter. */
			_doing_it_wrong( 'rest_sanitize_value_from_schema', sprintf( __( 'The "type" schema keyword for %s is required.', 'durabl' ), $param ), '5.5.0' );
		}

		if ( is_array( $args['type'] ) ) {
			$best_type = self::handle_multi_type_schema( $value, $args, $param );

			if ( '' === $best_type ) {
				return null;
			}

			$args['type'] = $best_type;
		}

		if ( ! in_array( $args['type'], $allowed_types, true ) ) {
			_doing_it_wrong(
				'rest_sanitize_value_from_schema',
				/* translators: 1: Parameter, 2: The list of allowed types. */
				wp_sprintf( __( 'The "type" schema keyword for %1$s can only be one of the built-in types: %2$l.', 'durabl' ), $param, $allowed_types ),
				'5.5.0'
			);
		}

		if ( 'array' === $args['type'] ) {
			$value = self::sanitize_array( $value );

			if ( ! empty( $args['items'] ) ) {
				foreach ( $value as $index => $v ) {
					$value[ $index ] = self::sanitize_value_from_schema( $v, $args['items'], $param . '[' . $index . ']' );
				}
			}

			if ( ! empty( $args['uniqueItems'] ) && ! self::validate_array_contains_unique_items( $value ) ) {
				/* translators: %s: Parameter. */
				return new \WP_Error( 'rest_duplicate_items', sprintf( __( '%s has duplicate items.', 'durabl' ), $param ) );
			}

			return $value;
		}

		if ( 'object' === $args['type'] ) {
			$value = self::sanitize_object( $value );

			foreach ( $value as $property => $v ) {
				if ( isset( $args['properties'][ $property ] ) ) {
					$value[ $property ] = self::sanitize_value_from_schema( $v, $args['properties'][ $property ], $param . '[' . $property . ']' );
					continue;
				}

				// An integer key is matched as its decimal string, as preg_match() would read it.
				$pattern_property_schema = self::find_matching_pattern_property_schema( (string) $property, $args );
				if ( null !== $pattern_property_schema ) {
					$value[ $property ] = self::sanitize_value_from_schema( $v, $pattern_property_schema, $param . '[' . $property . ']' );
					continue;
				}

				if ( isset( $args['additionalProperties'] ) ) {
					if ( false === $args['additionalProperties'] ) {
						unset( $value[ $property ] );
					} elseif ( is_array( $args['additionalProperties'] ) ) {
						$value[ $property ] = self::sanitize_value_from_schema( $v, $args['additionalProperties'], $param . '[' . $property . ']' );
					}
				}
			}

			return $value;
		}

		if ( 'null' === $args['type'] ) {
			return null;
		}

		if ( 'integer' === $args['type'] ) {
			return (int) $value;
		}

		if ( 'number' === $args['type'] ) {
			return (float) $value;
		}

		if ( 'boolean' === $args['type'] ) {
			return self::sanitize_boolean( $value );
		}

		// This behavior matches self::validate_value_from_schema().
		if ( isset( $args['format'] )
			&& ( ! isset( $args['type'] ) || 'string' === $args['type'] || ! in_array( $args['type'], $allowed_types, true ) )
		) {
			switch ( $args['format'] ) {
				case 'hex-color':
					return (string) sanitize_hex_color( $value );

				case 'date-time':
					return sanitize_text_field( $value );

				case 'email':
					// sanitize_email() validates, which would be unexpected.
					return sanitize_text_field( $value );

				case 'uri':
					// sanitize_url() is 6.8's esc_url( $url, null, 'db' ); before 5.9 it was deprecated.
					return esc_url( $value, null, 'db' );

				case 'ip':
					return sanitize_text_field( $value );

				case 'uuid':
					return sanitize_text_field( $value );

				case 'text-field':
					return sanitize_text_field( $value );

				case 'textarea-field':
					return sanitize_textarea_field( $value );
			}
		}

		if ( 'string' === $args['type'] ) {
			return (string) $value;
		}

		return $value;
	}
}
