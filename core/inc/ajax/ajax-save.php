<?php
/**
 * AJAX Save Functionality.
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handle Save Pin AJAX request.
 */
function pinpress_core_ajax_save_pin() {
	if ( ! pinpress_get_setting( 'enable_saves', true ) ) {
		wp_send_json_error( array( 'message' => __( 'Saving is disabled.', 'pingrid-connect' ) ) );
	}

	// Use shared middleware for security verification
	Pinpress_Ajax_Helper::require_valid_request();

	// Get and validate pin_id using helper
	$pin_id = Pinpress_Ajax_Helper::handle_error(
		Pinpress_Ajax_Helper::get_required_int( 'pin_id' )
	);
	$user_id = get_current_user_id();

	// Validate pin exists
	Pinpress_Ajax_Helper::handle_error(
		Pinpress_Ajax_Helper::validate_post( $pin_id, 'post' )
	);

	// Rate limiting using shared helper
	$limit = apply_filters( 'pinpress_save_rate_limit_per_hour', PINPRESS_RATE_LIMIT_SAVES_PER_HOUR );
	Pinpress_Ajax_Helper::require_rate_limit( 'save_pin', $limit, HOUR_IN_SECONDS, $user_id );

	// Board ID (optional — from board popover save).
	$board_id = isset( $_POST['board_id'] ) ? absint( $_POST['board_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- require_valid_request() above checks the nonce; absint() sanitises

	// Validate board belongs to the user if provided.
	if ( $board_id ) {
		$board_owner = get_term_meta( $board_id, '_pinpress_owner_id', true );
		if ( (int) $board_owner !== $user_id ) {
			// Check if user is a collaborator.
			$is_collab = class_exists( 'Pinpress_Collaborators_Adapter' )
				&& Pinpress_Collaborators_Adapter::is_collaborator( $board_id, $user_id );
			if ( ! $is_collab ) {
				$board_id = 0; // Silently ignore invalid board.
			}
		}
	}

	// Check if user has already saved the pin (to any board).
	$has_saved = Pinpress_Interactions_Adapter::has_interaction( $user_id, $pin_id, 'save' );

	$action = 'saved';
	if ( $has_saved && ! $board_id ) {
		// Unsave — only when no board_id is provided (toggle behavior on save button).
		Pinpress_Interactions_Adapter::remove_interaction( $user_id, $pin_id, 'save' );
		Pinpress_Stats_Updater::decrement_pin_stat( $pin_id, 'save' );
		$action = 'unsaved';

		/**
		 * Fires after a pin is unsaved.
		 *
		 * @param int $pin_id  The pin ID.
		 * @param int $user_id The user ID who unsaved.
		 */
		do_action( 'pinpress_pin_unsaved', $pin_id, $user_id );
	} else {
		// Save — record the interaction with the board.
		if ( ! $has_saved ) {
			Pinpress_Interactions_Adapter::add_interaction( $user_id, $pin_id, 'save', $board_id ?: null );
			Pinpress_Stats_Updater::increment_pin_stat( $pin_id, 'save' );
		} elseif ( $board_id ) {
			// Already saved but to a different board — update the board.
			// Remove old save, add new one with the board.
			Pinpress_Interactions_Adapter::remove_interaction( $user_id, $pin_id, 'save' );
			Pinpress_Interactions_Adapter::add_interaction( $user_id, $pin_id, 'save', $board_id );
			// Don't change the stat count — still saved, just moved boards.
		}

		// Also assign the pin to the user's board via taxonomy.
		// This makes the pin appear when viewing the board page.
		if ( $board_id ) {
			wp_set_object_terms( $pin_id, array( $board_id ), 'pinpress_board', true );
		}

		/**
		 * Fires after a pin is saved.
		 *
		 * @param int $pin_id   The pin ID.
		 * @param int $user_id  The user ID who saved.
		 * @param int $board_id The board ID (0 if no board selected).
		 */
		do_action( 'pinpress_pin_saved', $pin_id, $user_id, $board_id );
	}

	// Get current save count.
	$current_saves = Pinpress_Stats_Updater::get_pin_stat( $pin_id, 'save' );

	wp_send_json_success( array(
		'action'   => $action,
		'count'    => $current_saves,
		'board_id' => $board_id,
	) );
}
add_action( 'wp_ajax_pinpress_save_pin', 'pinpress_core_ajax_save_pin' );
