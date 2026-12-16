<?php
/**
 * AJAX Share Handler for Pingrid
 *
 * Records share interactions for engagement scoring and interest tracking.
 *
 * @package Pingrid_Core
 * @since 2.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handle AJAX share recording.
 */
function pinpress_record_share() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$pin_id  = isset( $_POST['pin_id'] ) ? absint( $_POST['pin_id'] ) : 0;
	$user_id = get_current_user_id();

	if ( ! $pin_id ) {
		wp_send_json_error( array( 'message' => __( 'Invalid pin ID.', 'pingrid-connect' ) ) );
	}

	$pin = get_post( $pin_id );
	if ( ! $pin || 'post' !== $pin->post_type || 'publish' !== $pin->post_status ) {
		wp_send_json_error( array( 'message' => __( 'Pin not found.', 'pingrid-connect' ) ) );
	}

	Pinpress_Interactions_Adapter::add_interaction( $user_id, $pin_id, 'share' );
	Pinpress_Stats_Updater::increment_pin_stat( $pin_id, 'share' );
	do_action( 'pinpress_pin_shared', $pin_id, $user_id );

	wp_send_json_success( array( 'message' => __( 'Share recorded.', 'pingrid-connect' ) ) );
}
add_action( 'wp_ajax_pinpress_record_share', 'pinpress_record_share' );
