<?php
/**
 * Custom REST API fields for Pingrid
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Register custom REST fields for the 'post' (pin) post type.
 */
function pinpress_register_rest_fields() {
	// Thumbnail URL
	register_rest_field(
		'post',
		'thumbnail_url',
		array(
			'get_callback'    => 'pinpress_get_rest_thumbnail_url',
			'update_callback' => null,
			'schema'          => null,
		)
	);

	// Thumbnail Height
	register_rest_field(
		'post',
		'thumbnail_height',
		array(
			'get_callback'    => 'pinpress_get_rest_thumbnail_height',
			'update_callback' => null,
			'schema'          => null,
		)
	);
    
    // Thumbnail Width
	register_rest_field(
		'post',
		'thumbnail_width',
		array(
			'get_callback'    => 'pinpress_get_rest_thumbnail_width',
			'update_callback' => null,
			'schema'          => null,
		)
	);

	// Author Display Name
	register_rest_field(
		'post',
		'author_display_name',
		array(
			'get_callback'    => 'pinpress_get_rest_author_name',
			'update_callback' => null,
			'schema'          => null,
		)
	);

	// Permalink
	register_rest_field(
		'post',
		'permalink',
		array(
			'get_callback'    => 'pinpress_get_rest_permalink',
			'update_callback' => null,
			'schema'          => null,
		)
	);

	// Media Type (image or video)
	register_rest_field(
		'post',
		'media_type',
		array(
			'get_callback'    => 'pinpress_get_rest_media_type',
			'update_callback' => null,
			'schema'          => null,
		)
	);

	// Video URL (for video pins)
	register_rest_field(
		'post',
		'video_url',
		array(
			'get_callback'    => 'pinpress_get_rest_video_url',
			'update_callback' => null,
			'schema'          => null,
		)
	);

	// Source URL
	register_rest_field(
		'post',
		'source_url',
		array(
			'get_callback'    => 'pinpress_get_rest_source_url',
			'update_callback' => null,
			'schema'          => null,
		)
	);

	// User Liked (whether current user has liked this pin)
	register_rest_field(
		'post',
		'user_liked',
		array(
			'get_callback'    => 'pinpress_get_rest_user_liked',
			'update_callback' => null,
			'schema'          => null,
		)
	);

	// User Saved (whether current user has saved this pin)
	register_rest_field(
		'post',
		'user_saved',
		array(
			'get_callback'    => 'pinpress_get_rest_user_saved',
			'update_callback' => null,
			'schema'          => null,
		)
	);

	// Pin Stats (from stats table)
	register_rest_field(
		'post',
		'stats',
		array(
			'get_callback'    => 'pinpress_get_rest_pin_stats',
			'update_callback' => null,
			'schema'          => null,
		)
	);
}
add_action( 'rest_api_init', 'pinpress_register_rest_fields' );

/**
 * Get thumbnail URL.
 */
function pinpress_get_rest_thumbnail_url( $object, $field_name, $request ) {
	if ( has_post_thumbnail( $object['id'] ) ) {
		return get_the_post_thumbnail_url( $object['id'], 'full' );
	}
	return '';
}

/**
 * Get thumbnail height.
 */
function pinpress_get_rest_thumbnail_height( $object, $field_name, $request ) {
	if ( has_post_thumbnail( $object['id'] ) ) {
		$img_data = wp_get_attachment_metadata( get_post_thumbnail_id( $object['id'] ) );
		return isset( $img_data['height'] ) ? $img_data['height'] : 0;
	}
	return 0;
}

/**
 * Get thumbnail width.
 */
function pinpress_get_rest_thumbnail_width( $object, $field_name, $request ) {
	if ( has_post_thumbnail( $object['id'] ) ) {
		$img_data = wp_get_attachment_metadata( get_post_thumbnail_id( $object['id'] ) );
		return isset( $img_data['width'] ) ? $img_data['width'] : 0;
	}
	return 0;
}

/**
 * Get author display name.
 */
function pinpress_get_rest_author_name( $object, $field_name, $request ) {
	return get_the_author_meta( 'display_name', $object['author'] );
}

/**
 * Get permalink.
 */
function pinpress_get_rest_permalink( $object, $field_name, $request ) {
	return get_permalink( $object['id'] );
}

/**
 * Get media type (image or video).
 * Defaults to 'image' for backwards compatibility with existing pins.
 */
function pinpress_get_rest_media_type( $object, $field_name, $request ) {
	$media_type = get_post_meta( $object['id'], '_pinpress_media_type', true );
	return $media_type ? $media_type : 'image';
}

/**
 * Get video URL for video pins.
 * Returns empty string for image pins.
 */
function pinpress_get_rest_video_url( $object, $field_name, $request ) {
	if ( function_exists( 'pinpress_is_video_pin' ) && pinpress_is_video_pin( $object['id'] ) ) {
		if ( function_exists( 'pinpress_get_video_url' ) ) {
			return pinpress_get_video_url( $object['id'] );
		}

		$video_id = get_post_meta( $object['id'], '_pinpress_video_id', true );
		return $video_id ? wp_get_attachment_url( $video_id ) : '';
	}

	return '';
}

/**
 * Get source URL.
 */
function pinpress_get_rest_source_url( $object, $field_name, $request ) {
	return get_post_meta( $object['id'], '_pinpress_source_url', true );
}

/**
 * Get whether current user has liked this pin.
 */
function pinpress_get_rest_user_liked( $object, $field_name, $request ) {
	if ( ! is_user_logged_in() ) {
		return false;
	}
	$user_id = get_current_user_id();
	// Use adapter for O(1) lookup instead of array search
	return Pinpress_Interactions_Adapter::has_interaction( $user_id, $object['id'], 'like' );
}

/**
 * Get whether current user has saved this pin.
 */
function pinpress_get_rest_user_saved( $object, $field_name, $request ) {
	if ( ! is_user_logged_in() ) {
		return false;
	}
	$user_id = get_current_user_id();
	// Use adapter for O(1) lookup instead of array search
	return Pinpress_Interactions_Adapter::has_interaction( $user_id, $object['id'], 'save' );
}

/**
 * Get pin statistics from stats table
 */
function pinpress_get_rest_pin_stats( $object, $field_name, $request ) {
	$stats = Pinpress_Stats_Updater::get_all_pin_stats( $object['id'] );

	if ( ! $stats ) {
		return array(
			'likes'       => 0,
			'saves'       => 0,
			'views'       => 0,
			'shares'      => 0,
			'comments'    => 0,
			'reports'     => 0,
		);
	}

	return array(
		'likes'       => (int) $stats->like_count,
		'saves'       => (int) $stats->save_count,
		'views'       => (int) $stats->view_count,
		'shares'      => (int) $stats->share_count,
		'comments'    => wp_count_comments( $object['id'] )->approved,
		'reports'     => (int) $stats->report_count,
	);
}

/**
 * Register custom REST parameter for saved pins filtering.
 */
function pinpress_register_rest_saved_pins_param() {
	register_rest_field(
		'post',
		'saved_by_user',
		array(
			'get_callback'    => null,
			'update_callback' => null,
			'schema'          => array(
				'type'        => 'boolean',
				'description' => 'Whether current user has saved this pin',
				'context'     => array( 'view' ),
			),
		)
	);
}
add_action( 'rest_api_init', 'pinpress_register_rest_saved_pins_param' );

/**
 * Filter REST API queries to support saved pins filtering.
 * This allows filtering pins by the user who saved them.
 */
function pinpress_rest_query_filter( $args, $post_type ) {
	if ( 'post' !== $post_type ) {
		return $args;
	}

	// Check if we have the author_saved parameter
	if ( ! isset( $args['author_saved'] ) ) {
		return $args;
	}

	$user_id = intval( $args['author_saved'] );
	if ( $user_id <= 0 ) {
		return $args;
	}

	/*
	 * Respect the owner's "show saved pins" privacy toggle - this public REST
	 * collection otherwise exposed a private user's saves via
	 * /wp/v2/posts?author_saved=<id>, bypassing the profile template's check.
	 */
	// Saved-pins visibility is enforced below via pinpress_can_view_user_data().
	$saved_public     = ( ! function_exists( 'pinpress_can_view_user_data' ) || pinpress_can_view_user_data( get_current_user_id(), $user_id, 'saved_pins' ) );
	if ( $user_id !== get_current_user_id() && ! $saved_public && ! current_user_can( 'manage_options' ) ) {
		$args['post__in'] = array( 0 );
		unset( $args['author_saved'] );
		return $args;
	}

	// Get saved pins for this user using adapter (much faster than meta query)
	$saved_pins = Pinpress_Interactions_Adapter::get_pins_by_user_interaction( $user_id, 'save', 10000 );

	if ( ! empty( $saved_pins ) ) {
		$args['post__in'] = $saved_pins;
	} else {
		// If no saved pins, return empty result
		$args['post__in'] = array( 0 );
	}

	// Remove the custom parameter so it doesn't interfere with WP_Query
	unset( $args['author_saved'] );

	return $args;
}
add_filter( 'rest_post_query_args', 'pinpress_rest_query_filter', 10, 2 );

/**
 * Register the author_saved parameter in REST API collection params.
 */
function pinpress_add_rest_collection_params( $params, $post_type ) {
	if ( 'post' !== $post_type ) {
		return $params;
	}

	$params['author_saved'] = array(
		'description'       => 'Get pins saved by a specific user',
		'type'              => 'integer',
		'sanitize_callback' => 'absint',
		'validate_callback' => 'rest_validate_request_arg',
	);

	return $params;
}
add_filter( 'rest_post_collection_params', 'pinpress_add_rest_collection_params', 10, 2 );

/**
 * Prime caches for pin REST API responses to prevent N+1 queries.
 *
 * Hooks into 'the_posts' so caches are warm before REST field callbacks run.
 * Batch-fetches post meta, term data, and thumbnail attachment meta.
 *
 * @param WP_Post[]  $posts Array of post objects.
 * @param WP_Query   $query The WP_Query instance.
 * @return WP_Post[] Unmodified posts array.
 */
function pinpress_prime_rest_pin_caches( $posts, $query ) {
	if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
		return $posts;
	}

	if ( empty( $posts ) || 'post' !== $query->get( 'post_type' ) ) {
		return $posts;
	}

	$pin_ids = wp_list_pluck( $posts, 'ID' );

	update_meta_cache( 'post', $pin_ids );
	update_object_term_cache( $pin_ids, 'post' );

	// Prime thumbnail attachment meta cache.
	$thumbnail_ids = array();
	foreach ( $pin_ids as $pin_id ) {
		$thumb_id = get_post_thumbnail_id( $pin_id );
		if ( $thumb_id ) {
			$thumbnail_ids[] = (int) $thumb_id;
		}
	}
	if ( ! empty( $thumbnail_ids ) ) {
		update_meta_cache( 'post', $thumbnail_ids );
	}

	return $posts;
}
add_filter( 'the_posts', 'pinpress_prime_rest_pin_caches', 10, 2 );
