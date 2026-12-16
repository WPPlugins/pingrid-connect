<?php
/**
 * Pingrid REST API Helpers
 *
 * Provides standardized methods for plugins to extend and interact with the REST API.
 *
 * @package Pingrid_Core
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * REST API Helper Class
 *
 * Provides standardized methods for:
 * - Registering custom REST endpoints
 * - Adding custom fields to existing endpoints
 * - Validating and sanitizing REST request data
 * - Handling authentication and permissions
 *
 * @since 1.0.0
 */
class Pinpress_REST_API_Helpers {

	/**
	 * Register a custom REST endpoint
	 *
	 * @param string $route The endpoint route (e.g., '/pins/stats')
	 * @param array  $args Endpoint arguments (methods, callback, permissions, etc.)
	 * @return bool True if registered successfully
	 *
	 * @since 1.0.0
	 */
	public static function register_endpoint( $route, $args = array() ) {
		$defaults = array(
			'methods'             => 'GET',
			'callback'            => null,
			'permission_callback' => '__return_true',
			'args'                => array(),
		);

		$args = wp_parse_args( $args, $defaults );

		if ( ! $args['callback'] ) {
			return false;
		}

		return register_rest_route(
			'pinpress/v1',
			$route,
			array(
				'methods'             => $args['methods'],
				'callback'            => $args['callback'],
				'permission_callback' => $args['permission_callback'],
				'args'                => $args['args'],
			)
		);
	}

	/**
	 * Register a custom field on a post type
	 *
	 * @param string $post_type The post type (e.g., 'pin', 'post')
	 * @param string $field_name The field name to register
	 * @param array  $args Field configuration
	 * @return bool True if registered successfully
	 *
	 * @since 1.0.0
	 */
	public static function register_field( $post_type, $field_name, $args = array() ) {
		$defaults = array(
			'get_callback'    => null,
			'update_callback' => null,
			'schema'          => null,
		);

		$args = wp_parse_args( $args, $defaults );

		if ( ! $args['get_callback'] ) {
			return false;
		}

		return register_rest_field(
			$post_type,
			$field_name,
			array(
				'get_callback'    => $args['get_callback'],
				'update_callback' => $args['update_callback'],
				'schema'          => $args['schema'],
			)
		);
	}

	/**
	 * Sanitize and validate request data
	 *
	 * @param array  $data Request data to sanitize
	 * @param array  $rules Validation rules (key => validation function)
	 * @return array|WP_Error Sanitized data or error
	 *
	 * @since 1.0.0
	 */
	public static function sanitize_request_data( $data, $rules = array() ) {
		$sanitized = array();

		foreach ( $data as $key => $value ) {
			if ( isset( $rules[ $key ] ) ) {
				// Apply custom sanitization rule
				$callback = $rules[ $key ];
				if ( is_callable( $callback ) ) {
					$sanitized[ $key ] = call_user_func( $callback, $value );
				} else {
					$sanitized[ $key ] = $value;
				}
			} else {
				// Default sanitization
				$sanitized[ $key ] = sanitize_text_field( $value );
			}
		}

		return $sanitized;
	}

	/**
	 * Get REST response with standard format
	 *
	 * @param mixed  $data The response data
	 * @param int    $status HTTP status code (default: 200)
	 * @param array  $headers Additional headers
	 * @return WP_REST_Response REST response object
	 *
	 * @since 1.0.0
	 */
	public static function get_response( $data, $status = 200, $headers = array() ) {
		return new WP_REST_Response( $data, $status, $headers );
	}

	/**
	 * Get error response with standard format
	 *
	 * @param string $code Error code
	 * @param string $message Error message
	 * @param int    $status HTTP status code (default: 400)
	 * @return WP_Error Error object
	 *
	 * @since 1.0.0
	 */
	public static function get_error( $code, $message, $status = 400 ) {
		return new WP_Error(
			$code,
			$message,
			array( 'status' => $status )
		);
	}

	/**
	 * Check if user has permission for an action
	 *
	 * @param string $action The action (e.g., 'edit_pins', 'view_analytics')
	 * @param int    $user_id The user ID
	 * @param int    $object_id Optional object ID for specific resource
	 * @return bool True if user has permission
	 *
	 * @since 1.0.0
	 */
	public static function user_can( $action, $user_id, $object_id = null ) {
		/**
		 * Filter: pinpress_rest_user_can_{action}
		 * Allow plugins to customize permission checks
		 *
		 * @since 1.0.0
		 * @param bool $can_do Whether user can perform action (default: false)
		 * @param int $user_id The user ID
		 * @param int $object_id Optional object ID
		 */
		return apply_filters(
			"pinpress_rest_user_can_{$action}",
			false,
			$user_id,
			$object_id
		);
	}

	/**
	 * Require authentication for a request
	 *
	 * @param WP_REST_Request $request The REST request
	 * @return bool|WP_Error True if authenticated, error otherwise
	 *
	 * @since 1.0.0
	 */
	public static function require_authentication( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return self::get_error(
				'rest_authentication_required',
				__( 'Authentication required', 'pingrid-connect' ),
				401
			);
		}

		return true;
	}

	/**
	 * Validate request parameters
	 *
	 * @param WP_REST_Request $request The REST request
	 * @param array           $required Required parameters
	 * @return bool|WP_Error True if valid, error otherwise
	 *
	 * @since 1.0.0
	 */
	public static function validate_parameters( WP_REST_Request $request, $required = array() ) {
		foreach ( $required as $param ) {
			if ( empty( $request->get_param( $param ) ) ) {
				return self::get_error(
					'rest_missing_required_parameter',
					/* translators: %s: name of the missing request parameter. */
					sprintf( __( 'Missing required parameter: %s', 'pingrid-connect' ), $param ),
					400
				);
			}
		}

		return true;
	}

	/**
	 * Get REST field schema
	 *
	 * @param string $type Field type (string, integer, boolean, object, array)
	 * @param array  $args Additional schema arguments
	 * @return array Field schema
	 *
	 * @since 1.0.0
	 */
	public static function get_field_schema( $type = 'string', $args = array() ) {
		$schema = array(
			'type'        => $type,
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
		);

		return wp_parse_args( $args, $schema );
	}

	/**
	 * Paginate REST results
	 *
	 * @param array $items Items to paginate
	 * @param int   $page Current page (default: 1)
	 * @param int   $per_page Items per page (default: 20)
	 * @return array Array with items and pagination info
	 *
	 * @since 1.0.0
	 */
	public static function paginate_results( $items, $page = 1, $per_page = 20 ) {
		$total_items = count( $items );
		$total_pages = ceil( $total_items / $per_page );
		$offset      = ( $page - 1 ) * $per_page;

		return array(
			'items'         => array_slice( $items, $offset, $per_page ),
			'total'         => $total_items,
			'page'          => $page,
			'per_page'      => $per_page,
			'total_pages'   => $total_pages,
			'has_more'      => $page < $total_pages,
		);
	}

	/**
	 * Format timestamp for REST response
	 *
	 * @param string|int $timestamp The timestamp or date string
	 * @return string ISO 8601 formatted date
	 *
	 * @since 1.0.0
	 */
	public static function format_timestamp( $timestamp ) {
		if ( is_numeric( $timestamp ) ) {
			$time = $timestamp;
		} else {
			$time = strtotime( $timestamp );
		}

		return gmdate( 'c', $time );
	}

	/**
	 * Allow plugins to extend REST response
	 *
	 * @param array  $data Base response data
	 * @param string $context The context (e.g., 'pin', 'user', 'board')
	 * @param int    $object_id Optional object ID
	 * @return array Extended response data
	 *
	 * @since 1.0.0
	 */
	public static function apply_filters( $data, $context = '', $object_id = null ) {
		/**
		 * Filter: pinpress_rest_{context}_response
		 * Allow plugins to modify REST response data
		 *
		 * @since 1.0.0
		 * @param array $data The response data
		 * @param int $object_id Optional object ID
		 */
		if ( $context ) {
			$data = apply_filters( "pinpress_rest_{$context}_response", $data, $object_id );
		}

		return $data;
	}
}
