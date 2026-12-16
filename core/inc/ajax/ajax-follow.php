<?php
/**
 * AJAX Follow Functionality.
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handle Follow/Unfollow AJAX request.
 */
function pinpress_core_ajax_follow_user() {
	if ( ! pinpress_get_setting( 'enable_follows', true ) ) {
		wp_send_json_error( array( 'message' => __( 'Following is disabled.', 'pingrid-connect' ) ) );
	}

	// Use shared middleware for security verification
	Pinpress_Ajax_Helper::require_valid_request();

	// Get and validate user_id using helper
	$target_user_id = Pinpress_Ajax_Helper::handle_error(
		Pinpress_Ajax_Helper::get_required_int( 'user_id' )
	);
	$current_user_id = get_current_user_id();

	// Can't follow yourself
	if ( $target_user_id === $current_user_id ) {
		wp_send_json_error( array( 'message' => __( 'You cannot follow yourself.', 'pingrid-connect' ) ) );
	}

	// Validate target user exists using helper
	Pinpress_Ajax_Helper::handle_error(
		Pinpress_Ajax_Helper::validate_user( $target_user_id )
	);

	// Check if already following
	$is_following = Pinpress_Relationships_Adapter::is_following( $current_user_id, $target_user_id );

	if ( $is_following ) {
		// Unfollow
		Pinpress_Relationships_Adapter::remove_relationship( $current_user_id, $target_user_id );
		Pinpress_Stats_Updater::decrement_user_stat( $current_user_id, 'following' ); // Decrement following count
		Pinpress_Stats_Updater::decrement_user_stat( $target_user_id, 'followers' ); // Decrement follower count
		$action = 'unfollowed';

		/**
		 * Fires after a user is unfollowed.
		 *
		 * @param int $target_user_id  The user who was unfollowed.
		 * @param int $current_user_id The user who unfollowed.
		 */
		do_action( 'pinpress_user_unfollowed', $target_user_id, $current_user_id );
	} else {
		// Follow
		Pinpress_Relationships_Adapter::add_relationship( $current_user_id, $target_user_id );
		Pinpress_Stats_Updater::increment_user_stat( $current_user_id, 'following' ); // Increment following count
		Pinpress_Stats_Updater::increment_user_stat( $target_user_id, 'followers' ); // Increment follower count
		$action = 'followed';

		/**
		 * Fires after a user is followed.
		 *
		 * @param int $target_user_id  The user who was followed.
		 * @param int $current_user_id The user who followed.
		 */
		do_action( 'pinpress_user_followed', $target_user_id, $current_user_id );
	}

	// Get updated counts
	$follower_count = Pinpress_Relationships_Adapter::count_followers( $target_user_id );
	$following_count = Pinpress_Relationships_Adapter::count_following( $current_user_id );

	wp_send_json_success( array(
		'action'          => $action,
		'follower_count'  => $follower_count,
		'following_count' => $following_count,
		'message'         => $action === 'followed'
			? __( 'You are now following this user.', 'pingrid-connect' )
			: __( 'You have unfollowed this user.', 'pingrid-connect' ),
	) );
}
add_action( 'wp_ajax_pinpress_follow_user', 'pinpress_core_ajax_follow_user' );

/**
 * Check if current user is following a specific user.
 *
 * @param int $user_id The user to check.
 * @return bool
 */
function pinpress_user_is_following( $user_id ) {
	if ( ! is_user_logged_in() ) {
		return false;
	}

	return Pinpress_Relationships_Adapter::is_following( get_current_user_id(), (int) $user_id );
}

/**
 * Get follower count for a user.
 *
 * @param int $user_id The user ID.
 * @return int
 */
function pinpress_get_follower_count( $user_id ) {
	return Pinpress_Relationships_Adapter::count_followers( (int) $user_id );
}

/**
 * Get following count for a user.
 *
 * @param int $user_id The user ID.
 * @return int
 */
function pinpress_get_following_count( $user_id ) {
	return Pinpress_Relationships_Adapter::count_following( (int) $user_id );
}

/**
 * Get followers list for a user.
 *
 * @param int $user_id The user ID.
 * @param int $limit   Maximum number to return.
 * @return array Array of user IDs.
 */
function pinpress_get_followers( $user_id, $limit = -1 ) {
	$limit = $limit > 0 ? $limit : 100;
	return Pinpress_Relationships_Adapter::get_followers( (int) $user_id, $limit );
}

/**
 * Get following list for a user.
 *
 * @param int $user_id The user ID.
 * @param int $limit   Maximum number to return.
 * @return array Array of user IDs.
 */
function pinpress_get_following( $user_id, $limit = -1 ) {
	$limit = $limit > 0 ? $limit : 100;
	return Pinpress_Relationships_Adapter::get_following( (int) $user_id, $limit );
}

// =========================================================================
// BOARD FOLLOWING
// =========================================================================

/**
 * Handle Follow/Unfollow Board AJAX request.
 */
function pinpress_core_ajax_follow_board() {
	if ( ! pinpress_get_setting( 'enable_follows', true ) ) {
		wp_send_json_error( array( 'message' => __( 'Following is disabled.', 'pingrid-connect' ) ) );
	}

	// Use shared middleware for security verification
	Pinpress_Ajax_Helper::require_valid_request();

	// Get and validate board_id using helper
	$board_id = Pinpress_Ajax_Helper::handle_error(
		Pinpress_Ajax_Helper::get_required_int( 'board_id' )
	);
	$current_user_id = get_current_user_id();

	// Validate board exists using helper
	$board = Pinpress_Ajax_Helper::handle_error(
		Pinpress_Ajax_Helper::validate_term( $board_id, 'pinpress_board' )
	);

	// Check if user owns this board (can't follow own boards)
	$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
	if ( $owner_id === $current_user_id ) {
		wp_send_json_error( array( 'message' => __( 'You cannot follow your own boards.', 'pingrid-connect' ) ) );
	}

	// Check board privacy - can't follow private boards unless collaborator
	$privacy = get_term_meta( $board_id, '_pinpress_privacy', true );
	if ( 'private' === $privacy ) {
		wp_send_json_error( array( 'message' => __( 'This board is private.', 'pingrid-connect' ) ) );
	}

	// Check if already following
	$is_following = Pinpress_Relationships_Adapter::is_following_board( $current_user_id, $board_id );

	if ( $is_following ) {
		// Unfollow
		$result = Pinpress_Relationships_Adapter::unfollow_board( $current_user_id, $board_id );
		$action = 'unfollowed';

		/**
		 * Fires after a board is unfollowed.
		 *
		 * @param int $board_id        The board ID.
		 * @param int $current_user_id The user who unfollowed.
		 */
		do_action( 'pinpress_board_unfollowed', $board_id, $current_user_id );
	} else {
		// Follow
		$result = Pinpress_Relationships_Adapter::follow_board( $current_user_id, $board_id );
		$action = 'followed';

		/**
		 * Fires after a board is followed.
		 *
		 * @param int $board_id        The board ID.
		 * @param int $current_user_id The user who followed.
		 */
		do_action( 'pinpress_board_followed', $board_id, $current_user_id );
	}

	if ( ! $result ) {
		wp_send_json_error( array( 'message' => __( 'Failed to update follow status.', 'pingrid-connect' ) ) );
	}

	// Get updated count
	$follower_count = Pinpress_Relationships_Adapter::count_board_followers( $board_id );

	wp_send_json_success( array(
		'action'         => $action,
		'follower_count' => $follower_count,
		'is_following'   => $action === 'followed',
		'message'        => $action === 'followed'
			? __( 'You are now following this board.', 'pingrid-connect' )
			: __( 'You have unfollowed this board.', 'pingrid-connect' ),
	) );
}
add_action( 'wp_ajax_pinpress_follow_board', 'pinpress_core_ajax_follow_board' );

/**
 * Check if current user is following a specific board.
 *
 * @param int $board_id The board ID.
 * @return bool
 */
function pinpress_user_is_following_board( $board_id ) {
	if ( ! is_user_logged_in() ) {
		return false;
	}

	return Pinpress_Relationships_Adapter::is_following_board( get_current_user_id(), (int) $board_id );
}

/**
 * Get follower count for a board.
 *
 * @param int $board_id The board ID.
 * @return int
 */
function pinpress_get_board_follower_count( $board_id ) {
	return Pinpress_Relationships_Adapter::count_board_followers( (int) $board_id );
}

/**
 * Get boards followed by a user.
 *
 * @param int $user_id The user ID.
 * @param int $limit   Maximum number to return.
 * @return array Array of board IDs.
 */
function pinpress_get_user_followed_boards( $user_id, $limit = -1 ) {
	$limit = $limit > 0 ? $limit : 100;
	return Pinpress_Relationships_Adapter::get_followed_boards( (int) $user_id, $limit );
}

/**
 * Get followers of a board.
 *
 * @param int $board_id The board ID.
 * @param int $limit    Maximum number to return.
 * @return array Array of user IDs.
 */
function pinpress_get_board_followers( $board_id, $limit = -1 ) {
	$limit = $limit > 0 ? $limit : 100;
	return Pinpress_Relationships_Adapter::get_board_followers( (int) $board_id, $limit );
}
