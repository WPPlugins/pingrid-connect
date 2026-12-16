<?php
/**
 * Report Pin Functionality.
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get available report types.
 *
 * @return array
 */
function pinpress_get_report_types() {
	return array(
		'spam'              => __( 'Spam', 'pingrid-connect' ),
		'nudity'            => __( 'Nudity or sexual content', 'pingrid-connect' ),
		'violence'          => __( 'Violence or dangerous content', 'pingrid-connect' ),
		'harassment'        => __( 'Harassment or bullying', 'pingrid-connect' ),
		'hate_speech'       => __( 'Hate speech or discrimination', 'pingrid-connect' ),
		'misinformation'    => __( 'Misinformation', 'pingrid-connect' ),
		'intellectual_property' => __( 'Intellectual property violation', 'pingrid-connect' ),
		'self_harm'         => __( 'Self-harm or suicide', 'pingrid-connect' ),
		'illegal'           => __( 'Illegal activity', 'pingrid-connect' ),
		'other'             => __( 'Other', 'pingrid-connect' ),
	);
}

/**
 * Handle report pin AJAX request.
 */
function pinpress_core_ajax_report_pin() {
	check_ajax_referer( 'pinpress_save_nonce', 'nonce' );

	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to report content.', 'pingrid-connect' ) ) );
	}

	// Check user capability to report content (can be limited or rate-limited)
	if ( ! current_user_can( 'read' ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to report content.', 'pingrid-connect' ) ), 403 );
	}

	$pin_id = isset( $_POST['pin_id'] ) ? absint( $_POST['pin_id'] ) : 0;
	$report_type = isset( $_POST['report_type'] ) ? sanitize_text_field( wp_unslash( $_POST['report_type'] ) ) : '';
	$report_details = isset( $_POST['details'] ) ? sanitize_textarea_field( wp_unslash( $_POST['details'] ) ) : '';
	$user_id = get_current_user_id();

	// Validate pin
	if ( ! $pin_id || 'post' !== get_post_type( $pin_id ) ) {
		wp_send_json_error( array( 'message' => __( 'Invalid pin.', 'pingrid-connect' ) ) );
	}

	// Validate report type
	$valid_types = array_keys( pinpress_get_report_types() );
	if ( ! in_array( $report_type, $valid_types, true ) ) {
		wp_send_json_error( array( 'message' => __( 'Invalid report type.', 'pingrid-connect' ) ) );
	}

	// Rate limit: Check if user has reported too many pins recently (prevent spam)
	// Using configurable constant for strict moderation controls
	$limit = apply_filters( 'pinpress_report_rate_limit_per_hour', PINPRESS_RATE_LIMIT_REPORTS_PER_HOUR );
	if ( ! pinpress_check_rate_limit( $user_id, 'report_pin', $limit, HOUR_IN_SECONDS ) ) {
		wp_send_json_error( array( 'message' => __( 'You are reporting too frequently. Please wait before reporting again.', 'pingrid-connect' ) ), 429 );
	}

	// Map report type to adapter type
	$adapter_type = pinpress_map_report_type_to_adapter( $report_type );

	// Check if user already reported this pin with this type
	$existing_reports = Pinpress_Reports_Adapter::get_pin_reports( $pin_id );
	foreach ( $existing_reports as $report ) {
		if ( $report->user_id === $user_id ) {
			wp_send_json_error( array( 'message' => __( 'You have already reported this pin.', 'pingrid-connect' ) ) );
		}
	}

	// Create report via adapter
	$report_id = Pinpress_Reports_Adapter::add_report( $pin_id, $user_id, $adapter_type, $report_details );

	if ( ! $report_id ) {
		wp_send_json_error( array( 'message' => __( 'Failed to submit report.', 'pingrid-connect' ) ) );
	}

	// Update report count and increment stats
	$report_count = Pinpress_Reports_Adapter::count_pin_reports( $pin_id );
	Pinpress_Stats_Updater::increment_pin_stat( $pin_id, 'report' );

	$auto_hide = pinpress_get_setting( 'auto_hide_reported', true );
	$threshold = (int) pinpress_get_setting( 'report_threshold', 5 );

	if ( $auto_hide && $threshold > 0 && $report_count >= $threshold ) {
		wp_update_post( array(
			'ID'          => $pin_id,
			'post_status' => 'pending',
		) );
		update_post_meta( $pin_id, '_pinpress_auto_hidden', true );
		update_post_meta( $pin_id, '_pinpress_auto_hidden_date', current_time( 'mysql' ) );
	}

	$notify_threshold = apply_filters( 'pinpress_report_notify_threshold', 3 );
	if ( $report_count >= $notify_threshold ) {
		pinpress_notify_admin_reported_pin( $pin_id, $report_count );
		update_post_meta( $pin_id, '_pinpress_flagged_for_review', true );
		update_post_meta( $pin_id, '_pinpress_flagged_date', current_time( 'mysql' ) );
	}

	wp_send_json_success( array(
		'message' => __( 'Thank you for your report. Our team will review it shortly.', 'pingrid-connect' ),
	) );
}
add_action( 'wp_ajax_pinpress_report_pin', 'pinpress_core_ajax_report_pin' );

/**
 * Map front-end report type to database adapter type.
 *
 * @param string $type The front-end report type.
 * @return string The adapter type (spam, inappropriate, copyright, other).
 */
function pinpress_map_report_type_to_adapter( $type ) {
	$map = array(
		'spam'                  => 'spam',
		'nudity'                => 'inappropriate',
		'violence'              => 'inappropriate',
		'harassment'            => 'inappropriate',
		'hate_speech'           => 'inappropriate',
		'misinformation'        => 'inappropriate',
		'intellectual_property' => 'copyright',
		'self_harm'             => 'inappropriate',
		'illegal'               => 'inappropriate',
		'other'                 => 'other',
	);

	return isset( $map[ $type ] ) ? $map[ $type ] : 'other';
}

/**
 * Notify admin about reported pin.
 *
 * @param int $pin_id       The pin ID.
 * @param int $report_count Number of reports.
 */
function pinpress_notify_admin_reported_pin( $pin_id, $report_count ) {
	$admin_email = get_option( 'admin_email' );
	$pin_title = get_the_title( $pin_id );
	$pin_url = get_permalink( $pin_id );
	$edit_url = admin_url( 'post.php?post=' . $pin_id . '&action=edit' );

	/* translators: 1: site name, 2: pin title. */
	$subject = sprintf( __( '[%1$s] Pin reported: %2$s', 'pingrid-connect' ), get_bloginfo( 'name' ), $pin_title );

	$message = sprintf(
		/* translators: 1: number of reports, 2: pin title, 3: pin URL, 4: moderation screen URL. */
		__( "A pin has been reported %1\$d times and has been automatically hidden.\n\nPin: %2\$s\nView: %3\$s\nEdit: %4\$s\n\nPlease review this pin and take appropriate action.", 'pingrid-connect' ),
		$report_count,
		$pin_title,
		$pin_url,
		$edit_url
	);

	if ( ! wp_mail( $admin_email, $subject, $message ) ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( 'Pingrid: Failed to send report notification email to ' . $admin_email ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate: every one of these sits behind a WP_DEBUG guard and is the only way to report a failure that has no user-facing surface
		}
	}
}

/**
 * Add report count column to admin pins list.
 *
 * @param array $columns Existing columns.
 * @return array
 */
function pinpress_add_reports_column( $columns ) {
	$columns['reports'] = __( 'Reports', 'pingrid-connect' );
	return $columns;
}
add_filter( 'manage_post_posts_columns', 'pinpress_add_reports_column' );

/**
 * Display report count in admin column.
 *
 * @param string $column  Column name.
 * @param int    $post_id Post ID.
 */
function pinpress_display_reports_column( $column, $post_id ) {
	if ( 'reports' === $column ) {
		$count = pinpress_get_report_count( $post_id );
		if ( $count > 0 ) {
			printf(
				'<span class="report-count" style="color: %1$s; font-weight: bold;">%2$d</span>',
				esc_attr( $count >= 5 ? '#dc2626' : '#f59e0b' ),
				absint( $count )
			);
		} else {
			echo '—';
		}
	}
}
add_action( 'manage_post_posts_custom_column', 'pinpress_display_reports_column', 10, 2 );

/**
 * Make reports column sortable.
 *
 * @param array $columns Sortable columns.
 * @return array
 */
function pinpress_sortable_reports_column( $columns ) {
	$columns['reports'] = 'report_count';
	return $columns;
}
add_filter( 'manage_edit-post_sortable_columns', 'pinpress_sortable_reports_column' );

/**
 * Handle sorting by report count.
 *
 * @param WP_Query $query The query.
 */
function pinpress_sort_by_reports( $query ) {
	if ( ! is_admin() || ! $query->is_main_query() ) {
		return;
	}

	if ( 'report_count' === $query->get( 'orderby' ) ) {
		$query->set( 'meta_key', '_pinpress_report_count' );
		$query->set( 'orderby', 'meta_value_num' );
	}
}
add_action( 'pre_get_posts', 'pinpress_sort_by_reports' );

