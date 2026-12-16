<?php
/**
 * AJAX handlers for user profile management.
 *
 * @package Pingrid_Core
 * @since 2.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handle Update Profile AJAX request.
 *
 * Updates user profile information (display name, bio, website, location, etc.)
 */
function pinpress_core_ajax_update_profile() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$current_user_id = get_current_user_id();

	// Collect and sanitize profile fields
	$display_name = isset( $_POST['display_name'] ) ? sanitize_text_field( wp_unslash( $_POST['display_name'] ) ) : '';
	$bio          = isset( $_POST['bio'] ) ? sanitize_textarea_field( wp_unslash( $_POST['bio'] ) ) : '';
	$website      = isset( $_POST['website'] ) ? esc_url_raw( wp_unslash( $_POST['website'] ) ) : '';
	$location     = isset( $_POST['location'] ) ? sanitize_text_field( wp_unslash( $_POST['location'] ) ) : '';

	// Validate display name
	if ( empty( $display_name ) ) {
		wp_send_json_error( array( 'message' => __( 'Display name is required.', 'pingrid-connect' ) ) );
	}

	if ( strlen( $display_name ) > 50 ) {
		wp_send_json_error( array( 'message' => __( 'Display name must be 50 characters or less.', 'pingrid-connect' ) ) );
	}

	// Validate bio length
	$max_bio_length = apply_filters( 'pinpress_max_bio_length', 500 );
	if ( strlen( $bio ) > $max_bio_length ) {
		wp_send_json_error( array(
			'message' => sprintf(
				/* translators: %d: maximum bio length */
				__( 'Bio must be %d characters or less.', 'pingrid-connect' ),
				$max_bio_length
			),
		) );
	}

	// Validate website URL
	if ( ! empty( $website ) && ! filter_var( $website, FILTER_VALIDATE_URL ) ) {
		wp_send_json_error( array( 'message' => __( 'Please enter a valid website URL.', 'pingrid-connect' ) ) );
	}

	// Update WordPress user data
	$user_data = array(
		'ID'           => $current_user_id,
		'display_name' => $display_name,
		'user_url'     => $website,
	);

	$result = wp_update_user( $user_data );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	// Update custom user meta
	update_user_meta( $current_user_id, '_pinpress_bio', $bio );
	update_user_meta( $current_user_id, '_pinpress_location', $location );

	/**
	 * Fires after a user profile is updated.
	 *
	 * @param int   $user_id The user ID.
	 * @param array $data    The submitted profile data.
	 */
	do_action( 'pinpress_profile_updated', $current_user_id, array(
		'display_name' => $display_name,
		'bio'          => $bio,
		'website'      => $website,
		'location'     => $location,
	) );

	wp_send_json_success( array(
		'message' => __( 'Profile updated successfully.', 'pingrid-connect' ),
		'profile' => array(
			'display_name' => $display_name,
			'bio'          => $bio,
			'website'      => $website,
			'location'     => $location,
		),
	) );
}
add_action( 'wp_ajax_pinpress_update_profile', 'pinpress_core_ajax_update_profile' );

/**
 * Handle Update Avatar AJAX request.
 *
 * Uploads and sets a custom avatar for the user.
 */
function pinpress_core_ajax_update_avatar() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$current_user_id = get_current_user_id();

	// Check if file was uploaded
	if ( empty( $_FILES['avatar'] ) || empty( $_FILES['avatar']['tmp_name'] ) ) {
		wp_send_json_error( array( 'message' => __( 'No image file uploaded.', 'pingrid-connect' ) ) );
	}

	// Check file type
	$allowed_types = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );
	$file_type     = wp_check_filetype_and_ext( $_FILES['avatar']['tmp_name'], $_FILES['avatar']['name'] );

	if ( ! in_array( $_FILES['avatar']['type'], $allowed_types, true ) ) {
		wp_send_json_error( array( 'message' => __( 'Invalid file type. Please upload a JPG, PNG, GIF, or WebP image.', 'pingrid-connect' ) ) );
	}

	// Check file size (max 2MB)
	$max_size = apply_filters( 'pinpress_max_avatar_size', 2 * 1024 * 1024 );
	if ( $_FILES['avatar']['size'] > $max_size ) {
		wp_send_json_error( array(
			'message' => sprintf(
				/* translators: %s: maximum file size */
				__( 'File size must be less than %s.', 'pingrid-connect' ),
				size_format( $max_size )
			),
		) );
	}

	// Include required files for media handling
	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	// Delete old avatar attachment if exists
	$old_avatar_id = get_user_meta( $current_user_id, '_pinpress_avatar_id', true );
	if ( $old_avatar_id ) {
		wp_delete_attachment( $old_avatar_id, true );
	}

	// Upload the file
	$attachment_id = media_handle_upload( 'avatar', 0 );

	if ( is_wp_error( $attachment_id ) ) {
		wp_send_json_error( array( 'message' => $attachment_id->get_error_message() ) );
	}

	// Store the attachment ID in user meta
	update_user_meta( $current_user_id, '_pinpress_avatar_id', $attachment_id );

	// Get avatar URL
	$avatar_url = wp_get_attachment_image_url( $attachment_id, 'thumbnail' );

	/**
	 * Fires after a user avatar is updated.
	 *
	 * @param int $user_id       The user ID.
	 * @param int $attachment_id The new avatar attachment ID.
	 */
	do_action( 'pinpress_avatar_updated', $current_user_id, $attachment_id );

	wp_send_json_success( array(
		'message'    => __( 'Avatar updated successfully.', 'pingrid-connect' ),
		'avatar_url' => $avatar_url,
		'avatar_id'  => $attachment_id,
	) );
}
add_action( 'wp_ajax_pinpress_update_avatar', 'pinpress_core_ajax_update_avatar' );

/**
 * Handle Remove Avatar AJAX request.
 */
function pinpress_core_ajax_remove_avatar() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$current_user_id = get_current_user_id();

	// Get and delete old avatar
	$avatar_id = get_user_meta( $current_user_id, '_pinpress_avatar_id', true );
	if ( $avatar_id ) {
		wp_delete_attachment( $avatar_id, true );
		delete_user_meta( $current_user_id, '_pinpress_avatar_id' );
	}

	/**
	 * Fires after a user avatar is removed.
	 *
	 * @param int $user_id The user ID.
	 */
	do_action( 'pinpress_avatar_removed', $current_user_id );

	wp_send_json_success( array(
		'message'    => __( 'Avatar removed.', 'pingrid-connect' ),
		'avatar_url' => get_avatar_url( $current_user_id, array( 'size' => 150 ) ),
	) );
}
add_action( 'wp_ajax_pinpress_remove_avatar', 'pinpress_core_ajax_remove_avatar' );

/**
 * Handle Update Profile Settings AJAX request.
 *
 * Updates user preferences (privacy, notifications, etc.)
 */
function pinpress_core_ajax_update_profile_settings() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$current_user_id = get_current_user_id();

	// Privacy settings
	$profile_public     = isset( $_POST['profile_public'] ) ? (bool) $_POST['profile_public'] : true;
	$show_saved_pins    = isset( $_POST['show_saved_pins'] ) ? (bool) $_POST['show_saved_pins'] : true;
	$show_liked_pins    = isset( $_POST['show_liked_pins'] ) ? (bool) $_POST['show_liked_pins'] : true;
	$show_following     = isset( $_POST['show_following'] ) ? (bool) $_POST['show_following'] : true;
	$show_followers     = isset( $_POST['show_followers'] ) ? (bool) $_POST['show_followers'] : true;

	// Notification settings
	$notify_new_follower    = isset( $_POST['notify_new_follower'] ) ? (bool) $_POST['notify_new_follower'] : true;
	$notify_pin_liked       = isset( $_POST['notify_pin_liked'] ) ? (bool) $_POST['notify_pin_liked'] : true;
	$notify_pin_saved       = isset( $_POST['notify_pin_saved'] ) ? (bool) $_POST['notify_pin_saved'] : true;
	$notify_pin_comment     = isset( $_POST['notify_pin_comment'] ) ? (bool) $_POST['notify_pin_comment'] : true;
	$notify_board_invite    = isset( $_POST['notify_board_invite'] ) ? (bool) $_POST['notify_board_invite'] : true;

	// Update privacy settings
	// Store an explicit '1' or '0'. update_user_meta() turns a boolean false
	// into an empty string, which the privacy helpers then read as the default
	// (visible) - so a member who switched a setting off would still leak it.
	// '0' is unambiguous.
	update_user_meta( $current_user_id, '_pinpress_profile_public', $profile_public ? '1' : '0' );
	update_user_meta( $current_user_id, '_pinpress_show_saved_pins', $show_saved_pins ? '1' : '0' );
	update_user_meta( $current_user_id, '_pinpress_show_liked_pins', $show_liked_pins ? '1' : '0' );
	update_user_meta( $current_user_id, '_pinpress_show_following', $show_following ? '1' : '0' );
	update_user_meta( $current_user_id, '_pinpress_show_followers', $show_followers ? '1' : '0' );

	// Update notification settings
	update_user_meta( $current_user_id, '_pinpress_notify_new_follower', $notify_new_follower );
	update_user_meta( $current_user_id, '_pinpress_notify_pin_liked', $notify_pin_liked );
	update_user_meta( $current_user_id, '_pinpress_notify_pin_saved', $notify_pin_saved );
	update_user_meta( $current_user_id, '_pinpress_notify_pin_comment', $notify_pin_comment );
	update_user_meta( $current_user_id, '_pinpress_notify_board_invite', $notify_board_invite );

	/**
	 * Fires after profile settings are updated.
	 *
	 * @param int   $user_id  The user ID.
	 * @param array $settings The updated settings.
	 */
	do_action( 'pinpress_profile_settings_updated', $current_user_id, array(
		'profile_public'      => $profile_public,
		'show_saved_pins'     => $show_saved_pins,
		'show_liked_pins'     => $show_liked_pins,
		'show_following'      => $show_following,
		'show_followers'      => $show_followers,
		'notify_new_follower' => $notify_new_follower,
		'notify_pin_liked'    => $notify_pin_liked,
		'notify_pin_saved'    => $notify_pin_saved,
		'notify_pin_comment'  => $notify_pin_comment,
		'notify_board_invite' => $notify_board_invite,
	) );

	wp_send_json_success( array(
		'message' => __( 'Settings updated successfully.', 'pingrid-connect' ),
	) );
}
add_action( 'wp_ajax_pinpress_update_profile_settings', 'pinpress_core_ajax_update_profile_settings' );

/**
 * Handle Get Profile AJAX request.
 *
 * Returns current user's profile data for editing.
 */
function pinpress_core_ajax_get_profile() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$current_user_id = get_current_user_id();
	$user            = get_userdata( $current_user_id );

	if ( ! $user ) {
		wp_send_json_error( array( 'message' => __( 'User not found.', 'pingrid-connect' ) ), 404 );
	}

	// Get avatar
	$avatar_id  = get_user_meta( $current_user_id, '_pinpress_avatar_id', true );
	$avatar_url = $avatar_id
		? wp_get_attachment_image_url( $avatar_id, 'thumbnail' )
		: get_avatar_url( $current_user_id, array( 'size' => 150 ) );

	$profile = array(
		'id'           => $current_user_id,
		'username'     => $user->user_login,
		'display_name' => $user->display_name,
		'email'        => $user->user_email,
		'bio'          => get_user_meta( $current_user_id, '_pinpress_bio', true ) ?: '',
		'website'      => $user->user_url ?: '',
		'location'     => get_user_meta( $current_user_id, '_pinpress_location', true ) ?: '',
		'avatar_url'   => $avatar_url,
		'avatar_id'    => $avatar_id ?: 0,
		'registered'   => $user->user_registered,
	);

	// Privacy settings
	$profile['settings'] = array(
		'profile_public'      => get_user_meta( $current_user_id, '_pinpress_profile_public', true ) !== '0',
		'show_saved_pins'     => get_user_meta( $current_user_id, '_pinpress_show_saved_pins', true ) !== '0',
		'show_liked_pins'     => get_user_meta( $current_user_id, '_pinpress_show_liked_pins', true ) !== '0',
		'show_following'      => get_user_meta( $current_user_id, '_pinpress_show_following', true ) !== '0',
		'show_followers'      => get_user_meta( $current_user_id, '_pinpress_show_followers', true ) !== '0',
		'notify_new_follower' => get_user_meta( $current_user_id, '_pinpress_notify_new_follower', true ) !== '0',
		'notify_pin_liked'    => get_user_meta( $current_user_id, '_pinpress_notify_pin_liked', true ) !== '0',
		'notify_pin_saved'    => get_user_meta( $current_user_id, '_pinpress_notify_pin_saved', true ) !== '0',
		'notify_pin_comment'  => get_user_meta( $current_user_id, '_pinpress_notify_pin_comment', true ) !== '0',
		'notify_board_invite' => get_user_meta( $current_user_id, '_pinpress_notify_board_invite', true ) !== '0',
	);

	wp_send_json_success( array(
		'profile' => $profile,
	) );
}
add_action( 'wp_ajax_pinpress_get_profile', 'pinpress_core_ajax_get_profile' );

/**
 * Handle Update Email AJAX request.
 *
 * Updates user email with verification.
 */
function pinpress_core_ajax_update_email() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$current_user_id = get_current_user_id();

	// Rate limiting: Prevent brute force attempts on email change
	$rate_limit_key = 'pinpress_email_change_' . $current_user_id;
	$attempts       = get_transient( $rate_limit_key );
	$max_attempts   = 5;
	$lockout_time   = 15 * MINUTE_IN_SECONDS;

	if ( false !== $attempts && $attempts >= $max_attempts ) {
		wp_send_json_error(
			array( 'message' => __( 'Too many attempts. Please try again later.', 'pingrid-connect' ) ),
			429
		);
	}

	$new_email       = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
	$password        = isset( $_POST['password'] ) ? wp_unslash( $_POST['password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password is compared and hashed verbatim, so it must not be sanitised; wp_unslash reverses the slashes WordPress adds to $_POST

	// Validate email
	if ( empty( $new_email ) || ! is_email( $new_email ) ) {
		wp_send_json_error( array( 'message' => __( 'Please enter a valid email address.', 'pingrid-connect' ) ) );
	}

	// Check if email is already in use
	$existing_user = get_user_by( 'email', $new_email );
	if ( $existing_user && $existing_user->ID !== $current_user_id ) {
		wp_send_json_error( array( 'message' => __( 'This email address is already in use.', 'pingrid-connect' ) ) );
	}

	// Verify password for security
	$user = get_userdata( $current_user_id );
	if ( ! wp_check_password( $password, $user->user_pass, $current_user_id ) ) {
		// Increment rate limit on failed password attempt
		$attempts = get_transient( $rate_limit_key );
		set_transient( $rate_limit_key, ( $attempts ? $attempts + 1 : 1 ), $lockout_time );
		wp_send_json_error( array( 'message' => __( 'Incorrect password.', 'pingrid-connect' ) ) );
	}

	// Clear rate limit on successful password verification
	delete_transient( $rate_limit_key );

	// Update email
	$result = wp_update_user( array(
		'ID'         => $current_user_id,
		'user_email' => $new_email,
	) );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	/**
	 * Fires after a user email is updated.
	 *
	 * @param int    $user_id   The user ID.
	 * @param string $new_email The new email address.
	 */
	do_action( 'pinpress_email_updated', $current_user_id, $new_email );

	wp_send_json_success( array(
		'message' => __( 'Email updated successfully.', 'pingrid-connect' ),
		'email'   => $new_email,
	) );
}
add_action( 'wp_ajax_pinpress_update_email', 'pinpress_core_ajax_update_email' );

/**
 * Handle Change Password AJAX request.
 */
function pinpress_core_ajax_change_password() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$current_user_id = get_current_user_id();

	// Rate limiting: Prevent brute force attempts on password change
	$rate_limit_key = 'pinpress_password_change_' . $current_user_id;
	$attempts       = get_transient( $rate_limit_key );
	$max_attempts   = 5;
	$lockout_time   = 15 * MINUTE_IN_SECONDS;

	if ( false !== $attempts && $attempts >= $max_attempts ) {
		wp_send_json_error(
			array( 'message' => __( 'Too many attempts. Please try again later.', 'pingrid-connect' ) ),
			429
		);
	}

	$current_password = isset( $_POST['current_password'] ) ? wp_unslash( $_POST['current_password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password is compared and hashed verbatim, so it must not be sanitised; wp_unslash reverses the slashes WordPress adds to $_POST
	$new_password     = isset( $_POST['new_password'] ) ? wp_unslash( $_POST['new_password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password is compared and hashed verbatim, so it must not be sanitised; wp_unslash reverses the slashes WordPress adds to $_POST
	$confirm_password = isset( $_POST['confirm_password'] ) ? wp_unslash( $_POST['confirm_password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password is compared and hashed verbatim, so it must not be sanitised; wp_unslash reverses the slashes WordPress adds to $_POST

	// Validate inputs
	if ( empty( $current_password ) || empty( $new_password ) || empty( $confirm_password ) ) {
		wp_send_json_error( array( 'message' => __( 'All password fields are required.', 'pingrid-connect' ) ) );
	}

	// Verify current password
	$user = get_userdata( $current_user_id );
	if ( ! wp_check_password( $current_password, $user->user_pass, $current_user_id ) ) {
		// Increment rate limit on failed password attempt
		$attempts = get_transient( $rate_limit_key );
		set_transient( $rate_limit_key, ( $attempts ? $attempts + 1 : 1 ), $lockout_time );
		wp_send_json_error( array( 'message' => __( 'Current password is incorrect.', 'pingrid-connect' ) ) );
	}

	// Clear rate limit on successful password verification
	delete_transient( $rate_limit_key );

	// Check password match
	if ( $new_password !== $confirm_password ) {
		wp_send_json_error( array( 'message' => __( 'New passwords do not match.', 'pingrid-connect' ) ) );
	}

	// Validate password strength
	$min_length = apply_filters( 'pinpress_min_password_length', 8 );
	if ( strlen( $new_password ) < $min_length ) {
		wp_send_json_error( array(
			'message' => sprintf(
				/* translators: %d: minimum password length */
				__( 'Password must be at least %d characters long.', 'pingrid-connect' ),
				$min_length
			),
		) );
	}

	// Update password
	wp_set_password( $new_password, $current_user_id );

	// Invalidate all other sessions and re-authenticate current user
	$sessions = WP_Session_Tokens::get_instance( $current_user_id );
	$sessions->destroy_all();
	wp_set_auth_cookie( $current_user_id, true );

	/**
	 * Fires after a user password is changed.
	 *
	 * @param int $user_id The user ID.
	 */
	do_action( 'pinpress_password_changed', $current_user_id );

	wp_send_json_success( array(
		'message' => __( 'Password changed successfully.', 'pingrid-connect' ),
	) );
}
add_action( 'wp_ajax_pinpress_change_password', 'pinpress_core_ajax_change_password' );

/**
 * Handle Delete Account AJAX request.
 */
function pinpress_core_ajax_delete_account() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in.', 'pingrid-connect' ) ), 403 );
	}

	$current_user_id = get_current_user_id();

	// Rate limiting: Prevent brute force attempts on account deletion
	$rate_limit_key = 'pinpress_delete_account_' . $current_user_id;
	$attempts       = get_transient( $rate_limit_key );
	$max_attempts   = 3; // Lower limit for destructive action
	$lockout_time   = 30 * MINUTE_IN_SECONDS; // Longer lockout

	if ( false !== $attempts && $attempts >= $max_attempts ) {
		wp_send_json_error(
			array( 'message' => __( 'Too many attempts. Please try again later.', 'pingrid-connect' ) ),
			429
		);
	}

	$password        = isset( $_POST['password'] ) ? wp_unslash( $_POST['password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password is compared and hashed verbatim, so it must not be sanitised; wp_unslash reverses the slashes WordPress adds to $_POST
	$confirmation    = isset( $_POST['confirmation'] ) ? sanitize_text_field( wp_unslash( $_POST['confirmation'] ) ) : '';

	// Verify password
	$user = get_userdata( $current_user_id );
	if ( ! wp_check_password( $password, $user->user_pass, $current_user_id ) ) {
		// Increment rate limit on failed password attempt
		$attempts = get_transient( $rate_limit_key );
		set_transient( $rate_limit_key, ( $attempts ? $attempts + 1 : 1 ), $lockout_time );
		wp_send_json_error( array( 'message' => __( 'Incorrect password.', 'pingrid-connect' ) ) );
	}

	// Require confirmation text
	if ( strtolower( trim( $confirmation ) ) !== 'delete' ) {
		wp_send_json_error( array( 'message' => __( 'Please type "delete" to confirm account deletion.', 'pingrid-connect' ) ) );
	}

	// Prevent admins from deleting themselves this way
	if ( current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'Administrators cannot delete their accounts this way.', 'pingrid-connect' ) ) );
	}

	/**
	 * Fires before a user account is deleted.
	 *
	 * @param int $user_id The user ID being deleted.
	 */
	do_action( 'pinpress_before_account_delete', $current_user_id );

	// Delete user's avatar
	$avatar_id = get_user_meta( $current_user_id, '_pinpress_avatar_id', true );
	if ( $avatar_id ) {
		wp_delete_attachment( $avatar_id, true );
	}

	// Clean up relationships
	if ( class_exists( 'Pinpress_Relationships_Adapter' ) ) {
		Pinpress_Relationships_Adapter::delete_user_relationships( $current_user_id );
		Pinpress_Relationships_Adapter::delete_user_board_follows( $current_user_id );
	}

	// Clean up collaborations
	if ( class_exists( 'Pinpress_Collaborators_Adapter' ) ) {
		Pinpress_Collaborators_Adapter::delete_user_collaborations( $current_user_id );
	}

	// Log out user before deletion
	wp_logout();

	// Delete the user (reassign posts to admin, or delete them). This handler
	// runs only on the admin-ajax account-deletion action, where WordPress has
	// already loaded wp_delete_user(), so no core file is included here.

	// Get whether to reassign or delete content
	$reassign_to = apply_filters( 'pinpress_delete_account_reassign', null, $current_user_id );

	wp_delete_user( $current_user_id, $reassign_to );

	/**
	 * Fires after a user account is deleted.
	 *
	 * @param int $user_id The deleted user ID.
	 */
	do_action( 'pinpress_account_deleted', $current_user_id );

	wp_send_json_success( array(
		'message'      => __( 'Your account has been deleted.', 'pingrid-connect' ),
		'redirect_url' => home_url(),
	) );
}
add_action( 'wp_ajax_pinpress_delete_account', 'pinpress_core_ajax_delete_account' );

// =========================================================================
// HELPER FUNCTIONS
// =========================================================================

/**
 * Get user profile data.
 *
 * @param int $user_id User ID.
 * @return array|false Profile data or false if user not found.
 */
function pinpress_get_user_profile( $user_id ) {
	$user = get_userdata( $user_id );
	if ( ! $user ) {
		return false;
	}

	$avatar_id  = get_user_meta( $user_id, '_pinpress_avatar_id', true );
	$avatar_url = $avatar_id
		? wp_get_attachment_image_url( $avatar_id, 'thumbnail' )
		: get_avatar_url( $user_id, array( 'size' => 150 ) );

	return array(
		'id'           => $user_id,
		'username'     => $user->user_login,
		'display_name' => $user->display_name,
		'bio'          => get_user_meta( $user_id, '_pinpress_bio', true ) ?: '',
		'website'      => $user->user_url ?: '',
		'location'     => get_user_meta( $user_id, '_pinpress_location', true ) ?: '',
		'avatar_url'   => $avatar_url,
		'registered'   => $user->user_registered,
	);
}

/**
 * Get custom avatar URL for a user.
 *
 * @param int $user_id User ID.
 * @param int $size    Avatar size.
 * @return string Avatar URL.
 */
function pinpress_get_user_avatar_url( $user_id, $size = 150 ) {
	$avatar_id = get_user_meta( $user_id, '_pinpress_avatar_id', true );

	if ( $avatar_id ) {
		// Determine appropriate size name
		if ( $size <= 150 ) {
			$size_name = 'thumbnail';
		} elseif ( $size <= 300 ) {
			$size_name = 'medium';
		} else {
			$size_name = 'large';
		}

		$url = wp_get_attachment_image_url( $avatar_id, $size_name );
		if ( $url ) {
			return $url;
		}
	}

	return get_avatar_url( $user_id, array( 'size' => $size ) );
}

/**
 * Check if user has custom avatar.
 *
 * @param int $user_id User ID.
 * @return bool True if user has custom avatar.
 */
function pinpress_user_has_custom_avatar( $user_id ) {
	$avatar_id = get_user_meta( $user_id, '_pinpress_avatar_id', true );
	return ! empty( $avatar_id );
}

/**
 * Filter get_avatar_url to use custom avatar if set.
 *
 * @param string $url         The default Gravatar URL.
 * @param mixed  $id_or_email User ID, email, or WP_User object.
 * @param array  $args        Arguments passed to get_avatar_url().
 * @return string Modified avatar URL.
 */
function pinpress_filter_avatar_url( $url, $id_or_email, $args ) {
	$user_id = 0;

	if ( is_numeric( $id_or_email ) ) {
		$user_id = (int) $id_or_email;
	} elseif ( is_string( $id_or_email ) ) {
		$user = get_user_by( 'email', $id_or_email );
		if ( $user ) {
			$user_id = $user->ID;
		}
	} elseif ( $id_or_email instanceof WP_User ) {
		$user_id = $id_or_email->ID;
	} elseif ( $id_or_email instanceof WP_Comment ) {
		$user_id = (int) $id_or_email->user_id;
	}

	if ( $user_id ) {
		$avatar_id = get_user_meta( $user_id, '_pinpress_avatar_id', true );
		if ( $avatar_id ) {
			$size = isset( $args['size'] ) ? $args['size'] : 96;

			if ( $size <= 150 ) {
				$size_name = 'thumbnail';
			} elseif ( $size <= 300 ) {
				$size_name = 'medium';
			} else {
				$size_name = 'large';
			}

			$custom_url = wp_get_attachment_image_url( $avatar_id, $size_name );
			if ( $custom_url ) {
				return $custom_url;
			}
		}
	}

	return $url;
}
add_filter( 'get_avatar_url', 'pinpress_filter_avatar_url', 10, 3 );
