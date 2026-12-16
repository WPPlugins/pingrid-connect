<?php
/**
 * AJAX Comment Handlers for Pingrid
 *
 * Handles AJAX requests for comment submission and loading
 *
 * @package Pingrid
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether a remote URL is allowed as comment media (a GIF or image).
 *
 * Kept deliberately narrow: an http(s) URL that either points at a known GIF
 * host or ends in an image extension. Displayed only through esc_url in an
 * <img>, and filterable so a site can widen or narrow the set.
 *
 * @param string $url Candidate URL.
 * @return bool
 */
function pinpress_is_allowed_comment_gif( $url ) {
	$url = trim( (string) $url );

	if ( '' === $url ) {
		return false;
	}

	$parts  = wp_parse_url( $url );
	$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
	$host   = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
	$path   = isset( $parts['path'] ) ? strtolower( $parts['path'] ) : '';

	if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
		return false;
	}

	$host_ok = ( false !== strpos( $host, 'giphy' ) || false !== strpos( $host, 'tenor' ) || false !== strpos( $host, 'imgur' ) );
	$ext_ok  = (bool) preg_match( '/\.(gif|png|jpe?g|webp)(\?|$)/', $path );

	/**
	 * Filter whether a remote comment-media URL is allowed.
	 *
	 * @param bool   $allowed Whether the URL passes the built-in checks.
	 * @param string $url     The candidate URL.
	 */
	return (bool) apply_filters( 'pinpress_allow_comment_media_url', ( $host_ok || $ext_ok ), $url );
}

/**
 * Handle AJAX comment submission
 */
function pinpress_submit_comment() {
	if ( function_exists( 'pinpress_get_setting' ) && ! pinpress_get_setting( 'enable_comments', true ) ) {
		wp_send_json_error( array( 'message' => __( 'Comments are disabled.', 'pingrid-connect' ) ) );
	}

	// Verify nonce
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	// Get POST data
	$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
	$comment_content = isset( $_POST['comment'] ) ? sanitize_textarea_field( wp_unslash( $_POST['comment'] ) ) : '';

	// Check if user is logged in
	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => 'You must be logged in to comment.' ) );
	}

	// Get current user
	$user_id = get_current_user_id();

	// Validate post ID
	if ( ! $post_id || ! get_post( $post_id ) ) {
		wp_send_json_error( array( 'message' => 'Invalid post ID.' ) );
	}

	// Check if comments are open
	if ( ! comments_open( $post_id ) ) {
		wp_send_json_error( array( 'message' => 'Comments are closed.' ) );
	}

	// Media attached with the comment: an uploaded image or a remote GIF URL.
	$has_image   = ! empty( $_FILES['comment_image']['name'] );
	$comment_gif = isset( $_POST['comment_gif'] ) ? esc_url_raw( wp_unslash( $_POST['comment_gif'] ) ) : '';
	$has_media   = $has_image || ( '' !== $comment_gif );

	// Validate comment content. A comment may be media-only.
	if ( ! $has_media && ( empty( $comment_content ) || mb_strlen( trim( $comment_content ), 'UTF-8' ) < 2 ) ) {
		wp_send_json_error( array( 'message' => 'Comment must be at least 2 characters long.' ) );
	}

	if ( mb_strlen( trim( $comment_content ), 'UTF-8' ) > 2000 ) {
		wp_send_json_error( array( 'message' => __( 'Comment must be 2000 characters or less.', 'pingrid-connect' ) ) );
	}

	// Race condition protection: Prevent simultaneous duplicate submissions
	// Use a short-lived lock based on user + post + content hash
	$content_hash     = md5( $post_id . '_' . $user_id . '_' . $comment_content );
	$submission_lock  = 'pinpress_comment_lock_' . $content_hash;

	// Try to acquire lock (5 second window to prevent duplicate submissions)
	if ( get_transient( $submission_lock ) ) {
		wp_send_json_error( array( 'message' => __( 'Please wait before submitting another comment.', 'pingrid-connect' ) ) );
	}

	// Set lock before processing (will be released after 5 seconds)
	set_transient( $submission_lock, 1, 5 );

	// Rate limiting: Prevent comment spam (configurable via constant)
	$limit = apply_filters( 'pinpress_comment_rate_limit_per_hour', PINPRESS_RATE_LIMIT_COMMENTS_PER_HOUR );
	if ( ! pinpress_check_rate_limit( $user_id, 'submit_comment', $limit, HOUR_IN_SECONDS ) ) {
		$remaining = pinpress_get_rate_limit_remaining( $user_id, 'submit_comment', $limit, HOUR_IN_SECONDS );
		wp_send_json_error(
			array(
				'message' => __( 'You are commenting too frequently. Please slow down.', 'pingrid-connect' ),
				'remaining' => $remaining,
			),
			429
		);
	}

	// Get user data
	$user = get_userdata( $user_id );
	if ( ! $user ) {
		wp_send_json_error( array( 'message' => 'Invalid user.' ) );
	}

	// Prepare comment data
	$commentdata = array(
		'comment_post_ID'      => $post_id,
		'comment_content'      => wp_kses_post( $comment_content ),
		'comment_type'         => 'comment',
		'comment_author'       => $user->display_name,
		'comment_author_email' => $user->user_email,
		'comment_author_url'   => '',
		'user_id'              => $user_id,
		'comment_approved'     => 1, // Will be adjusted based on moderation settings
	);

	// Check for duplicate comments
	$duplicate = $GLOBALS['wpdb']->get_var(
		$GLOBALS['wpdb']->prepare(
			"SELECT comment_ID FROM {$GLOBALS['wpdb']->comments} WHERE comment_post_ID = %d AND comment_content = %s AND comment_author_email = %s AND comment_approved != 'spam'",
			$post_id,
			$commentdata['comment_content'],
			$commentdata['comment_author_email']
		)
	);

	if ( $duplicate ) {
		wp_send_json_error( array( 'message' => 'You have already submitted this comment.' ) );
	}

	// Use WordPress built-in comment validation
	$check = wp_allow_comment( $commentdata );

	if ( is_wp_error( $check ) ) {
		wp_send_json_error( array( 'message' => $check->get_error_message() ) );
	}

	// Check moderation settings
	if ( '1' !== $check['comment_approved'] ) {
		$commentdata['comment_approved'] = $check['comment_approved'];
	} else {
		$commentdata['comment_approved'] = 1;
	}

	// Insert comment
	$comment_id = wp_insert_comment( $commentdata );

	if ( ! $comment_id ) {
		wp_send_json_error( array( 'message' => 'Failed to post comment. Please try again.' ) );
	}

	// Store attached media: an uploaded image, or a vetted remote GIF URL.
	if ( $has_image ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$att_id = media_handle_upload( 'comment_image', 0, array(), array( 'test_form' => false ) );

		if ( ! is_wp_error( $att_id ) ) {
			$media_url = wp_get_attachment_image_url( $att_id, 'large' );
			if ( $media_url ) {
				update_comment_meta( $comment_id, '_pinpress_comment_media', esc_url_raw( $media_url ) );
				update_comment_meta( $comment_id, '_pinpress_comment_media_type', 'image' );
			}
		}
	} elseif ( '' !== $comment_gif && pinpress_is_allowed_comment_gif( $comment_gif ) ) {
		update_comment_meta( $comment_id, '_pinpress_comment_media', $comment_gif );
		update_comment_meta( $comment_id, '_pinpress_comment_media_type', 'gif' );
	}

	// Record comment interaction, update stats, and fire action for hooks.
	if ( class_exists( 'Pinpress_Interactions_Adapter' ) ) {
		Pinpress_Interactions_Adapter::add_interaction( $user_id, $post_id, 'comment' );
	}
	if ( class_exists( 'Pinpress_Stats_Updater' ) && method_exists( 'Pinpress_Stats_Updater', 'increment_pin_stat' ) ) {
		Pinpress_Stats_Updater::increment_pin_stat( $post_id, 'comment' );
	}
	do_action( 'pinpress_pin_commented', $post_id, $user_id );

	// Get the comment object
	$comment = get_comment( $comment_id );

	// Prepare response
	$response = array(
		'success'   => true,
		'comment'   => pinpress_prepare_comment_data( $comment ),
		'status'    => $comment->comment_approved === '1' ? 'approved' : 'pending',
		'comment_id' => $comment_id,
	);

	// Send notifications
	if ( '1' === $comment->comment_approved ) {
		wp_notify_postauthor( $comment_id );
	} else {
		wp_notify_moderator( $comment_id );
	}

	wp_send_json_success( $response );
}
add_action( 'wp_ajax_pinpress_submit_comment', 'pinpress_submit_comment' );

/**
 * Handle AJAX load more comments
 */
function pinpress_load_comments() {
	// Verify nonce (required for all users)
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	// Get POST data
	$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
	$page = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
	$per_page = isset( $_POST['per_page'] ) ? absint( $_POST['per_page'] ) : 5;

	// Validate post ID
	if ( ! $post_id || ! get_post( $post_id ) ) {
		wp_send_json_error( array( 'message' => 'Invalid post ID.' ) );
	}

	// Check if user is trying to load comments on a private board's pin
	if ( function_exists( 'pinpress_get_restricted_board_ids' ) ) {
		$current_user_id = get_current_user_id();
		$boards = wp_get_post_terms( $post_id, 'pinpress_board', array( 'fields' => 'ids' ) );
		$restricted = pinpress_get_restricted_board_ids( $current_user_id );
		if ( ! empty( $boards ) && ! is_wp_error( $boards ) && array_intersect( $boards, $restricted ) ) {
			wp_send_json_error( array( 'message' => 'Access denied.' ), 403 );
		}
	}

	// Prevent excessive per_page values
	if ( $per_page > 20 ) {
		$per_page = 20;
	}
	if ( $per_page < 1 ) {
		$per_page = 5;
	}

	// Get comments for this page
	$comments = get_comments(
		array(
			'post_id'            => $post_id,
			'status'             => 'approve',
			'order'              => 'DESC',
			'orderby'            => 'comment_date_gmt',
			'number'             => $per_page,
			'offset'             => ( $page - 1 ) * $per_page,
			'type'               => 'comment',
			'type__not_in'       => array( 'pingback', 'trackback' ),
			'hierarchical'       => false,
		)
	);

	// Get total count
	$total_comments = (int) get_comments(
		array(
			'post_id'            => $post_id,
			'status'             => 'approve',
			'count'              => true,
			'type'               => 'comment',
			'type__not_in'       => array( 'pingback', 'trackback' ),
		)
	);

	// Prepare comment data
	$prepared_comments = array();
	foreach ( $comments as $comment ) {
		$prepared_comments[] = pinpress_prepare_comment_data( $comment );
	}

	// Calculate if there are more comments
	$loaded_count = ( $page - 1 ) * $per_page + count( $comments );
	$has_more = $loaded_count < $total_comments;

	wp_send_json_success(
		array(
			'comments'      => $prepared_comments,
			'has_more'      => $has_more,
			'total_count'   => $total_comments,
			'loaded_count'  => $loaded_count,
		)
	);
}
add_action( 'wp_ajax_pinpress_load_comments', 'pinpress_load_comments' );
add_action( 'wp_ajax_nopriv_pinpress_load_comments', 'pinpress_load_comments' );

/**
 * Handle AJAX comment edit
 */
function pinpress_edit_comment() {
	// Verify nonce
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	// Check if user is logged in
	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to edit comments.', 'pingrid-connect' ) ), 403 );
	}

	$comment_id = isset( $_POST['comment_id'] ) ? absint( $_POST['comment_id'] ) : 0;
	$content    = isset( $_POST['comment'] ) ? sanitize_textarea_field( wp_unslash( $_POST['comment'] ) ) : '';
	$user_id    = get_current_user_id();

	// Validate comment exists
	$comment = get_comment( $comment_id );
	if ( ! $comment ) {
		wp_send_json_error( array( 'message' => __( 'Comment not found.', 'pingrid-connect' ) ), 404 );
	}

	// Check permission - only comment author or admin can edit
	if ( (int) $comment->user_id !== $user_id && ! current_user_can( 'moderate_comments' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to edit this comment.', 'pingrid-connect' ) ), 403 );
	}

	// Validate content
	if ( empty( $content ) || mb_strlen( trim( $content ), 'UTF-8' ) < 2 ) {
		wp_send_json_error( array( 'message' => __( 'Comment must be at least 2 characters long.', 'pingrid-connect' ) ) );
	}

	if ( mb_strlen( trim( $content ), 'UTF-8' ) > 2000 ) {
		wp_send_json_error( array( 'message' => __( 'Comment must be 2000 characters or less.', 'pingrid-connect' ) ) );
	}

	// Update comment
	$result = wp_update_comment( array(
		'comment_ID'      => $comment_id,
		'comment_content' => wp_kses_post( $content ),
	) );

	if ( ! $result ) {
		wp_send_json_error( array( 'message' => __( 'Failed to update comment.', 'pingrid-connect' ) ) );
	}

	// Get updated comment
	$updated_comment = get_comment( $comment_id );

	wp_send_json_success( array(
		'message' => __( 'Comment updated successfully!', 'pingrid-connect' ),
		'comment' => pinpress_prepare_comment_data( $updated_comment ),
	) );
}
add_action( 'wp_ajax_pinpress_edit_comment', 'pinpress_edit_comment' );

/**
 * Handle AJAX comment delete
 */
function pinpress_delete_comment() {
	// Verify nonce
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	// Check if user is logged in
	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to delete comments.', 'pingrid-connect' ) ), 403 );
	}

	$comment_id = isset( $_POST['comment_id'] ) ? absint( $_POST['comment_id'] ) : 0;
	$user_id    = get_current_user_id();

	// Validate comment exists
	$comment = get_comment( $comment_id );
	if ( ! $comment ) {
		wp_send_json_error( array( 'message' => __( 'Comment not found.', 'pingrid-connect' ) ), 404 );
	}

	// Check permission - only comment author, post author, or admin can delete
	$post = get_post( $comment->comment_post_ID );
	$is_comment_author = (int) $comment->user_id === $user_id;
	$is_post_author    = $post && (int) $post->post_author === $user_id;
	$is_moderator      = current_user_can( 'moderate_comments' );

	if ( ! $is_comment_author && ! $is_post_author && ! $is_moderator ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to delete this comment.', 'pingrid-connect' ) ), 403 );
	}

	// Delete comment
	$result = wp_delete_comment( $comment_id, true );

	if ( ! $result ) {
		wp_send_json_error( array( 'message' => __( 'Failed to delete comment.', 'pingrid-connect' ) ) );
	}

	wp_send_json_success( array(
		'message'    => __( 'Comment deleted successfully!', 'pingrid-connect' ),
		'comment_id' => $comment_id,
	) );
}
add_action( 'wp_ajax_pinpress_delete_comment', 'pinpress_delete_comment' );

/**
 * Prepare comment data for JSON response
 *
 * @param WP_Comment $comment Comment object
 * @return array Comment data
 */
function pinpress_prepare_comment_data( $comment ) {
	$comment = get_comment( $comment );

	if ( ! $comment ) {
		return array();
	}

	return array(
		'id'              => $comment->comment_ID,
		'author'          => $comment->comment_author,
		'avatar'          => get_avatar_url( $comment->comment_author_email, array( 'size' => 40 ) ),
		'content'         => wp_kses_post( $comment->comment_content ),
		'date'            => $comment->comment_date_gmt,
		'date_formatted'  => human_time_diff( strtotime( $comment->comment_date_gmt ), current_time( 'timestamp', true ) ) . ' ago',
		'approved'        => $comment->comment_approved === '1',
		'user_id'         => $comment->user_id,
		'media'           => get_comment_meta( $comment->comment_ID, '_pinpress_comment_media', true ),
		'media_type'      => get_comment_meta( $comment->comment_ID, '_pinpress_comment_media_type', true ),
	);
}
