<?php
/**
 * AJAX Helper Class
 *
 * Provides shared functionality for AJAX handlers to reduce code duplication
 * and ensure consistent security practices.
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Pinpress_Ajax_Helper
 *
 * Centralizes common AJAX patterns for security and validation.
 */
class Pinpress_Ajax_Helper {

	/**
	 * Verify AJAX request security.
	 *
	 * Checks nonce and optionally requires login.
	 *
	 * @param string $nonce_action The nonce action to verify.
	 * @param string $nonce_name   The nonce name in $_POST or $_REQUEST.
	 * @param bool   $require_login Whether to require user to be logged in.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public static function verify_request( $nonce_action = 'pinpress_save_nonce', $nonce_name = 'nonce', $require_login = true ) {
		// Verify nonce
		if ( ! check_ajax_referer( $nonce_action, $nonce_name, false ) ) {
			return new WP_Error(
				'invalid_nonce',
				__( 'Security check failed. Please refresh the page and try again.', 'pingrid-connect' ),
				array( 'status' => 403 )
			);
		}

		// Check login if required
		if ( $require_login && ! is_user_logged_in() ) {
			return new WP_Error(
				'not_logged_in',
				__( 'You must be logged in to perform this action.', 'pingrid-connect' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Check rate limit for an action.
	 *
	 * @param string $action     The action being rate limited.
	 * @param int    $limit      Maximum number of actions allowed.
	 * @param int    $period     Time period in seconds.
	 * @param int    $user_id    Optional user ID, defaults to current user.
	 * @return true|WP_Error True if within limit, WP_Error if exceeded.
	 */
	public static function check_rate_limit( $action, $limit, $period = HOUR_IN_SECONDS, $user_id = null ) {
		if ( null === $user_id ) {
			$user_id = get_current_user_id();
		}

		// Use the existing rate limit function if available
		if ( function_exists( 'pinpress_check_rate_limit' ) ) {
			if ( ! pinpress_check_rate_limit( $user_id, $action, $limit, $period ) ) {
				$remaining = function_exists( 'pinpress_get_rate_limit_remaining' )
					? pinpress_get_rate_limit_remaining( $user_id, $action, $limit, $period )
					: 0;

				return new WP_Error(
					'rate_limit_exceeded',
					__( 'You are performing this action too frequently. Please slow down.', 'pingrid-connect' ),
					array(
						'status'    => 429,
						'remaining' => $remaining,
					)
				);
			}
		}

		return true;
	}

	/**
	 * Get and validate a required integer parameter.
	 *
	 * @param string $key     The parameter key.
	 * @param string $method  The request method ('POST' or 'GET').
	 * @return int|WP_Error The integer value or WP_Error if invalid.
	 */
	public static function get_required_int( $key, $method = 'POST' ) {
		$source = 'POST' === $method ? $_POST : $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verify_request() checks the nonce before any caller reaches these, and each return value is sanitised on the next line
		$value  = isset( $source[ $key ] ) ? absint( $source[ $key ] ) : 0;

		if ( ! $value ) {
			return new WP_Error(
				'missing_parameter',
				/* translators: %s: name of the missing request parameter. */
				sprintf( __( 'Missing or invalid parameter: %s', 'pingrid-connect' ), $key ),
				array( 'status' => 400 )
			);
		}

		return $value;
	}

	/**
	 * Get and sanitize an optional string parameter.
	 *
	 * @param string $key     The parameter key.
	 * @param string $default Default value if not set.
	 * @param string $method  The request method ('POST' or 'GET').
	 * @return string The sanitized string value.
	 */
	public static function get_string( $key, $default = '', $method = 'POST' ) {
		$source = 'POST' === $method ? $_POST : $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verify_request() checks the nonce before any caller reaches these, and each return value is sanitised on the next line
		return isset( $source[ $key ] ) ? sanitize_text_field( wp_unslash( $source[ $key ] ) ) : $default;
	}

	/**
	 * Get and sanitize an optional textarea parameter.
	 *
	 * @param string $key     The parameter key.
	 * @param string $default Default value if not set.
	 * @param string $method  The request method ('POST' or 'GET').
	 * @return string The sanitized textarea value.
	 */
	public static function get_textarea( $key, $default = '', $method = 'POST' ) {
		$source = 'POST' === $method ? $_POST : $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verify_request() checks the nonce before any caller reaches these, and each return value is sanitised on the next line
		return isset( $source[ $key ] ) ? sanitize_textarea_field( wp_unslash( $source[ $key ] ) ) : $default;
	}

	/**
	 * Get and validate an optional integer parameter.
	 *
	 * @param string $key     The parameter key.
	 * @param int    $default Default value if not set.
	 * @param string $method  The request method ('POST' or 'GET').
	 * @return int The integer value.
	 */
	public static function get_int( $key, $default = 0, $method = 'POST' ) {
		$source = 'POST' === $method ? $_POST : $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verify_request() checks the nonce before any caller reaches these, and each return value is sanitised on the next line
		return isset( $source[ $key ] ) ? absint( $source[ $key ] ) : $default;
	}

	/**
	 * Validate that a post exists and is of expected type.
	 *
	 * @param int    $post_id   The post ID to validate.
	 * @param string $post_type Expected post type (optional).
	 * @return WP_Post|WP_Error The post object or WP_Error if invalid.
	 */
	public static function validate_post( $post_id, $post_type = '' ) {
		$post = get_post( $post_id );

		if ( ! $post ) {
			return new WP_Error(
				'post_not_found',
				__( 'Post not found.', 'pingrid-connect' ),
				array( 'status' => 404 )
			);
		}

		if ( $post_type && $post->post_type !== $post_type ) {
			return new WP_Error(
				'invalid_post_type',
				__( 'Invalid post type.', 'pingrid-connect' ),
				array( 'status' => 400 )
			);
		}

		return $post;
	}

	/**
	 * Validate that a term exists.
	 *
	 * @param int    $term_id  The term ID to validate.
	 * @param string $taxonomy The taxonomy name.
	 * @return WP_Term|WP_Error The term object or WP_Error if invalid.
	 */
	public static function validate_term( $term_id, $taxonomy ) {
		$term = get_term( $term_id, $taxonomy );

		if ( ! $term || is_wp_error( $term ) ) {
			return new WP_Error(
				'term_not_found',
				__( 'Term not found.', 'pingrid-connect' ),
				array( 'status' => 404 )
			);
		}

		return $term;
	}

	/**
	 * Validate that a user exists.
	 *
	 * @param int $user_id The user ID to validate.
	 * @return WP_User|WP_Error The user object or WP_Error if invalid.
	 */
	public static function validate_user( $user_id ) {
		$user = get_userdata( $user_id );

		if ( ! $user ) {
			return new WP_Error(
				'user_not_found',
				__( 'User not found.', 'pingrid-connect' ),
				array( 'status' => 404 )
			);
		}

		return $user;
	}

	/**
	 * Send an error response from a WP_Error object.
	 *
	 * @param WP_Error $error The error object.
	 */
	public static function send_error( WP_Error $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? $data['status'] : 400;

		wp_send_json_error(
			array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'data'    => $data,
			),
			$status
		);
	}

	/**
	 * Check if a result is an error and handle it.
	 *
	 * If the result is a WP_Error, sends error response and exits.
	 * Otherwise, returns the result for further processing.
	 *
	 * @param mixed $result The result to check.
	 * @return mixed The original result if not an error.
	 */
	public static function handle_error( $result ) {
		if ( is_wp_error( $result ) ) {
			self::send_error( $result );
			exit; // Ensure execution stops
		}

		return $result;
	}

	/**
	 * Convenience method to verify request and handle errors.
	 *
	 * @param string $nonce_action  The nonce action to verify.
	 * @param string $nonce_name    The nonce name in $_POST.
	 * @param bool   $require_login Whether to require user to be logged in.
	 */
	/**
	 * Stop the request unless the site's plan includes a feature.
	 *
	 * Sends a 403 with an upgrade URL so the front end can prompt rather
	 * than fail silently.
	 *
	 * @param string $feature Feature key, see Pinpress_Features.
	 * @return void
	 */
	public static function require_feature( $feature ) {
		if ( Pinpress_Features::has( $feature ) ) {
			return;
		}

		wp_send_json_error(
			array(
				'message' => __( 'This feature is not available on the current plan.', 'pingrid-connect' ),
				'feature' => $feature,
			),
			403
		);
	}

	public static function require_valid_request( $nonce_action = 'pinpress_save_nonce', $nonce_name = 'nonce', $require_login = true ) {
		$result = self::verify_request( $nonce_action, $nonce_name, $require_login );
		self::handle_error( $result );
	}

	/**
	 * Convenience method to check rate limit and handle errors.
	 *
	 * @param string $action  The action being rate limited.
	 * @param int    $limit   Maximum number of actions allowed.
	 * @param int    $period  Time period in seconds.
	 * @param int    $user_id Optional user ID.
	 */
	public static function require_rate_limit( $action, $limit, $period = HOUR_IN_SECONDS, $user_id = null ) {
		$result = self::check_rate_limit( $action, $limit, $period, $user_id );
		self::handle_error( $result );
	}
}
