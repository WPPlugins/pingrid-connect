<?php
/**
 * Pingrid User Stats REST Endpoints
 *
 * Provides REST API endpoints for user statistics and analytics.
 *
 * @package Pingrid_Core
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Check permission for user stats endpoint
 *
 * Users can only view their own stats, or admins can view any stats
 *
 * @param WP_REST_Request $request The REST request
 * @return bool True if user has permission, false otherwise
 */
function pinpress_check_user_stats_permission( WP_REST_Request $request ) {
	$user_id = (int) $request->get_param( 'id' );
	$current_user_id = get_current_user_id();

	// Allow viewing own stats or if user is admin
	if ( $current_user_id === $user_id || current_user_can( 'manage_options' ) ) {
		return true;
	}

	// Check if target user has public profile
	if ( function_exists( 'pinpress_can_view_user_data' ) && pinpress_can_view_user_data( $current_user_id, $user_id, 'profile' ) ) {
		return true;
	}

	return false;
}

/**
 * Register user stats endpoints
 */
function pinpress_register_user_stats_endpoints() {
	// Get user stats endpoint
	register_rest_route(
		'pinpress/v1',
		'/users/(?P<id>\d+)/stats',
		array(
			'methods'             => 'GET',
			'callback'            => 'pinpress_get_user_stats',
			'permission_callback' => 'pinpress_check_user_stats_permission',
			'args'                => array(
				'id' => array(
					'validate_callback' => function( $param ) {
						return is_numeric( $param );
					},
				),
			),
		)
	);

	// Get user engagement endpoint
	register_rest_route(
		'pinpress/v1',
		'/users/(?P<id>\d+)/engagement',
		array(
			'methods'             => 'GET',
			'callback'            => 'pinpress_get_user_engagement',
			'permission_callback' => 'pinpress_check_user_stats_permission',
			'args'                => array(
				'id' => array(
					'validate_callback' => function( $param ) {
						return is_numeric( $param );
					},
				),
			),
		)
	);

	// Get multiple user stats endpoint (for comparisons)
	register_rest_route(
		'pinpress/v1',
		'/users/stats/batch',
		array(
			'methods'             => 'POST',
			'callback'            => 'pinpress_get_batch_user_stats',
			'permission_callback' => function() {
				// Only admins and logged-in users can request batch stats
				return is_user_logged_in() && ( current_user_can( 'manage_options' ) || current_user_can( 'read' ) );
			},
			'args'                => array(
				'user_ids' => array(
					'type'              => 'array',
					'validate_callback' => function( $param ) {
						return is_array( $param );
					},
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'pinpress_register_user_stats_endpoints' );

/**
 * Get user stats endpoint callback
 *
 * Returns comprehensive stats for a user
 *
 * @param WP_REST_Request $request The REST request
 * @return WP_REST_Response|WP_Error Response or error
 */
function pinpress_get_user_stats( WP_REST_Request $request ) {
	$user_id = (int) $request->get_param( 'id' );

	// Verify user exists
	$user = get_userdata( $user_id );
	if ( ! $user ) {
		return new WP_Error(
			'rest_user_not_found',
			__( 'User not found', 'pingrid-connect' ),
			array( 'status' => 404 )
		);
	}

	// Get user stats using helper functions
	$pins_created    = function_exists( 'pinpress_get_user_pins_count' )
		? pinpress_get_user_pins_count( $user_id )
		: count_user_posts( $user_id, 'post' );

	$followers       = function_exists( 'pinpress_get_follower_count' )
		? pinpress_get_follower_count( $user_id )
		: 0;

	$following       = function_exists( 'pinpress_get_following_count' )
		? pinpress_get_following_count( $user_id )
		: 0;

	// Get saved and liked pins
	$saved_pins = get_user_meta( $user_id, '_pinpress_saved_pins', true );
	$saved_count = is_array( $saved_pins ) ? count( $saved_pins ) : 0;

	$liked_pins = get_user_meta( $user_id, '_pinpress_liked_pins', true );
	$liked_count = is_array( $liked_pins ) ? count( $liked_pins ) : 0;

	$data = array(
		'user_id'       => $user_id,
		'display_name'  => $user->display_name,
		'pins_created'  => $pins_created,
		'saved_pins'    => $saved_count,
		'liked_pins'    => $liked_count,
		'followers'     => $followers,
		'following'     => $following,
		'total_boards'  => 0, // Can be extended
	);

	/**
	 * Filter: pinpress_rest_user_stats
	 * Allow plugins to add/modify user stats
	 *
	 * @since 1.0.0
	 * @param array $data User stats data
	 * @param int $user_id The user ID
	 */
	$data = apply_filters( 'pinpress_rest_user_stats', $data, $user_id );

	// Redact specific stats based on granular privacy settings
	$viewer_id = get_current_user_id();
	if ( function_exists( 'pinpress_can_view_user_data' ) ) {
		if ( ! pinpress_can_view_user_data( $viewer_id, $user_id, 'saved_pins' ) ) {
			$data['saved_pins'] = null;
		}
		if ( ! pinpress_can_view_user_data( $viewer_id, $user_id, 'followers' ) ) {
			$data['followers'] = null;
		}
		if ( ! pinpress_can_view_user_data( $viewer_id, $user_id, 'following' ) ) {
			$data['following'] = null;
		}
		if ( ! pinpress_can_view_user_data( $viewer_id, $user_id, 'liked_pins' ) ) {
			$data['liked_pins'] = null;
		}
	}

	return rest_ensure_response( $data );
}

/**
 * Get user engagement endpoint callback
 *
 * Returns engagement metrics for a user
 *
 * @param WP_REST_Request $request The REST request
 * @return WP_REST_Response|WP_Error Response or error
 */
function pinpress_get_user_engagement( WP_REST_Request $request ) {
	$user_id = (int) $request->get_param( 'id' );

	// Verify user exists
	$user = get_userdata( $user_id );
	if ( ! $user ) {
		return new WP_Error(
			'rest_user_not_found',
			__( 'User not found', 'pingrid-connect' ),
			array( 'status' => 404 )
		);
	}

	// Calculate engagement rate
	$pins_created = count_user_posts( $user_id, 'post' );
	$liked_pins   = get_user_meta( $user_id, '_pinpress_liked_pins', true );
	$liked_count  = is_array( $liked_pins ) ? count( $liked_pins ) : 0;

	// Engagement = (likes + saves + comments) / pins_created
	$saved_pins = get_user_meta( $user_id, '_pinpress_saved_pins', true );
	$saved_count = is_array( $saved_pins ) ? count( $saved_pins ) : 0;

	$engagement_score = $pins_created > 0
		? ( $liked_count + $saved_count ) / $pins_created
		: 0;

	// Get user's most popular pin
	$user_pins = get_posts( array(
		'post_type'      => 'post',
		'post_status'    => 'publish',
		'has_password'   => false,
		'author'         => $user_id,
		'posts_per_page' => 1,
		'orderby'        => 'meta_value_num',
		'meta_key'       => '_pinpress_likes_count',
		'order'          => 'DESC',
	) );

	$most_popular_pin = null;
	if ( ! empty( $user_pins ) ) {
		$pin = $user_pins[0];

		// Do not expose a pin the viewer can reach only through a private board.
		$pin_visible = ! function_exists( 'pinpress_filter_related_pins_for_viewer' )
			|| ! empty( pinpress_filter_related_pins_for_viewer( array( (int) $pin->ID ), get_current_user_id() ) );

		if ( $pin_visible ) {
			$most_popular_pin = array(
				'id'    => $pin->ID,
				'title' => $pin->post_title,
				'likes' => (int) get_post_meta( $pin->ID, '_pinpress_likes_count', true ),
				'url'   => get_permalink( $pin->ID ),
			);
		}
	}

	$data = array(
		'user_id'            => $user_id,
		'engagement_score'   => round( $engagement_score, 2 ),
		'total_engagements'  => $liked_count + $saved_count,
		'like_rate'          => $pins_created > 0 ? round( $liked_count / $pins_created, 2 ) : 0,
		'save_rate'          => $pins_created > 0 ? round( $saved_count / $pins_created, 2 ) : 0,
		'most_popular_pin'   => $most_popular_pin,
	);

	/*
	 * Engagement is derived from the member's liked and saved pins, so it is
	 * redacted unless the viewer may see both. most_popular_pin is a published
	 * pin and stays public.
	 */
	$viewer_id = get_current_user_id();
	if ( function_exists( 'pinpress_can_view_user_data' )
		&& ( ! pinpress_can_view_user_data( $viewer_id, $user_id, 'liked_pins' )
			|| ! pinpress_can_view_user_data( $viewer_id, $user_id, 'saved_pins' ) )
	) {
		$data['engagement_score']  = null;
		$data['total_engagements'] = null;
		$data['like_rate']         = null;
		$data['save_rate']         = null;
	}

	/**
	 * Filter: pinpress_rest_user_engagement
	 * Allow plugins to add/modify engagement metrics
	 *
	 * @since 1.0.0
	 * @param array $data Engagement data
	 * @param int $user_id The user ID
	 */
	$data = apply_filters( 'pinpress_rest_user_engagement', $data, $user_id );

	return rest_ensure_response( $data );
}

/**
 * Get batch user stats endpoint callback
 *
 * Returns stats for multiple users at once
 *
 * @param WP_REST_Request $request The REST request
 * @return WP_REST_Response|WP_Error Response or error
 */
function pinpress_get_batch_user_stats( WP_REST_Request $request ) {
	$user_ids = $request->get_json_params();

	if ( ! isset( $user_ids['user_ids'] ) || ! is_array( $user_ids['user_ids'] ) ) {
		return new WP_Error(
			'rest_invalid_param',
			__( 'Invalid user_ids parameter', 'pingrid-connect' ),
			array( 'status' => 400 )
		);
	}

	$user_ids = array_map( 'intval', $user_ids['user_ids'] );

	// Limit to 100 users per batch request
	if ( count( $user_ids ) > 100 ) {
		$user_ids = array_slice( $user_ids, 0, 100 );
	}

	$viewer_id = get_current_user_id();

	$stats = array();
	foreach ( $user_ids as $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			continue;
		}

		/*
		 * Enforce the same visibility rule as the single-user endpoint: a
		 * member's stats are returned only to themselves, to an administrator,
		 * or when their profile is public. Without this, any logged-in member
		 * could read follower and following counts for every private profile
		 * by listing IDs here.
		 */
		$can_view = ( $viewer_id === $user_id )
			|| current_user_can( 'manage_options' )
			|| ( function_exists( 'pinpress_can_view_user_data' ) && pinpress_can_view_user_data( $viewer_id, $user_id, 'profile' ) );

		if ( ! $can_view ) {
			continue;
		}

		$pins_created = count_user_posts( $user_id, 'post' );
		$followers    = function_exists( 'pinpress_get_follower_count' ) ? pinpress_get_follower_count( $user_id ) : 0;
		$following    = function_exists( 'pinpress_get_following_count' ) ? pinpress_get_following_count( $user_id ) : 0;

		// Honour the per-field privacy settings the single endpoint also respects.
		if ( function_exists( 'pinpress_can_view_user_data' ) ) {
			if ( ! pinpress_can_view_user_data( $viewer_id, $user_id, 'followers' ) ) {
				$followers = null;
			}
			if ( ! pinpress_can_view_user_data( $viewer_id, $user_id, 'following' ) ) {
				$following = null;
			}
		}

		$stats[ $user_id ] = array(
			'user_id'      => $user_id,
			'display_name' => $user->display_name,
			'pins_created' => $pins_created,
			'followers'    => $followers,
			'following'    => $following,
		);
	}

	return rest_ensure_response( $stats );
}
