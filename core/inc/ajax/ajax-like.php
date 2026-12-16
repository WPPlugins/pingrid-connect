<?php
/**
 * AJAX Like Functionality.
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handle Like Pin AJAX request.
 */
function pinpress_core_ajax_like_pin() {
	if ( ! pinpress_get_setting( 'enable_likes', true ) ) {
		wp_send_json_error( array( 'message' => __( 'Likes are disabled.', 'pingrid-connect' ) ) );
	}

	// Use shared middleware for security verification
	Pinpress_Ajax_Helper::require_valid_request();

	// Get and validate pin_id using helper
	$pin_id = Pinpress_Ajax_Helper::handle_error(
		Pinpress_Ajax_Helper::get_required_int( 'pin_id' )
	);
	$user_id = get_current_user_id();

	// Validate pin exists using helper
	Pinpress_Ajax_Helper::handle_error(
		Pinpress_Ajax_Helper::validate_post( $pin_id, 'post' )
	);

	// Rate limiting using shared helper
	$limit = apply_filters( 'pinpress_like_rate_limit_per_hour', PINPRESS_RATE_LIMIT_LIKES_PER_HOUR );
	Pinpress_Ajax_Helper::require_rate_limit( 'like_pin', $limit, HOUR_IN_SECONDS, $user_id );

	// Check if user has already liked the pin
	$has_liked = Pinpress_Interactions_Adapter::has_interaction( $user_id, $pin_id, 'like' );

	$action = 'liked';
	if ( $has_liked ) {
		// Unlike - remove the interaction and decrement counter
		Pinpress_Interactions_Adapter::remove_interaction( $user_id, $pin_id, 'like' );
		Pinpress_Stats_Updater::decrement_pin_stat( $pin_id, 'like' );
		$action = 'unliked';

		/**
		 * Fires after a pin is unliked.
		 *
		 * @param int $pin_id  The pin ID.
		 * @param int $user_id The user ID who unliked.
		 */
		do_action( 'pinpress_pin_unliked', $pin_id, $user_id );
	} else {
		// Like - add the interaction and increment counter
		Pinpress_Interactions_Adapter::add_interaction( $user_id, $pin_id, 'like' );
		Pinpress_Stats_Updater::increment_pin_stat( $pin_id, 'like' );

		/**
		 * Fires after a pin is liked.
		 *
		 * @param int $pin_id  The pin ID.
		 * @param int $user_id The user ID who liked.
		 */
		do_action( 'pinpress_pin_liked', $pin_id, $user_id );
	}

	// Get current like count
	$current_likes = Pinpress_Stats_Updater::get_pin_stat( $pin_id, 'like' );

	wp_send_json_success(
		array(
			'action' => $action,
			'count'  => $current_likes,
		)
	);
}
add_action( 'wp_ajax_pinpress_like_pin', 'pinpress_core_ajax_like_pin' );

/**
 * Check if user has liked a pin.
 *
 * @param int $pin_id  Pin ID.
 * @param int $user_id User ID (optional, defaults to current user).
 * @return bool
 */
function pinpress_user_has_liked_pin( $pin_id, $user_id = null ) {
	if ( null === $user_id ) {
		$user_id = get_current_user_id();
	}

	if ( ! $user_id ) {
		return false;
	}

	return Pinpress_Interactions_Adapter::has_interaction( $user_id, $pin_id, 'like' );
}

/**
 * Check if user has saved a pin.
 *
 * @param int $pin_id  Pin ID.
 * @param int $user_id User ID (optional, defaults to current user).
 * @return bool
 */
function pinpress_user_has_saved_pin( $pin_id, $user_id = null ) {
	if ( null === $user_id ) {
		$user_id = get_current_user_id();
	}

	if ( ! $user_id ) {
		return false;
	}

	return Pinpress_Interactions_Adapter::has_interaction( $user_id, $pin_id, 'save' );
}

/**
 * Batch check if user has liked multiple pins.
 *
 * PERFORMANCE: This function avoids N+1 queries by fetching all
 * interactions in a single database query.
 *
 * @param array $pin_ids Array of pin IDs.
 * @param int   $user_id User ID (optional, defaults to current user).
 * @return array Associative array of pin_id => bool.
 */
function pinpress_batch_check_user_liked_pins( $pin_ids, $user_id = null ) {
	if ( null === $user_id ) {
		$user_id = get_current_user_id();
	}

	if ( ! $user_id || empty( $pin_ids ) ) {
		return array_fill_keys( $pin_ids, false );
	}

	/*
	 * The adapter ships in every build. The hand-rolled fallback that used to
	 * sit here was unreachable, and it queried an `object_id` column while its
	 * sibling further down this same file queried `pin_id` - so one of the two
	 * was always wrong and nobody could tell, because neither ever ran. Report
	 * nothing rather than keep a second, divergent query alive.
	 */
	if ( ! method_exists( 'Pinpress_Interactions_Adapter', 'batch_has_interaction' ) ) {
		return array_fill_keys( $pin_ids, false );
	}

	return Pinpress_Interactions_Adapter::batch_has_interaction( $user_id, $pin_ids, 'like' );
}

/**
 * Batch check if user has saved multiple pins.
 *
 * PERFORMANCE: This function avoids N+1 queries by fetching all
 * interactions in a single database query.
 *
 * @param array $pin_ids Array of pin IDs.
 * @param int   $user_id User ID (optional, defaults to current user).
 * @return array Associative array of pin_id => bool.
 */
function pinpress_batch_check_user_saved_pins( $pin_ids, $user_id = null ) {
	if ( null === $user_id ) {
		$user_id = get_current_user_id();
	}

	if ( ! $user_id || empty( $pin_ids ) ) {
		return array_fill_keys( $pin_ids, false );
	}

	// Use the adapter's batch method if available
	if ( method_exists( 'Pinpress_Interactions_Adapter', 'batch_has_interaction' ) ) {
		return Pinpress_Interactions_Adapter::batch_has_interaction( $user_id, $pin_ids, 'save' );
	}

	// Fallback: Query directly
	global $wpdb;
	$table = $wpdb->prefix . 'pinpress_interactions';

	$pin_ids_clean = array_map( 'absint', $pin_ids );
	$placeholders  = implode( ',', array_fill( 0, count( $pin_ids_clean ), '%d' ) );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholders are dynamically generated
	$saved_pins = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT pin_id FROM {$table} WHERE user_id = %d AND pin_id IN ({$placeholders}) AND interaction_type = %s",
			array_merge( array( $user_id ), $pin_ids_clean, array( 'save' ) ) // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the replacements are passed as an array and the placeholder list is built at runtime, which the sniff cannot count
		)
	);

	$result = array();
	foreach ( $pin_ids as $pin_id ) {
		$result[ $pin_id ] = in_array( (string) $pin_id, $saved_pins, true );
	}

	return $result;
}
