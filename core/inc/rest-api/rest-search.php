<?php
/**
 * REST API Search Endpoint
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register search REST routes.
 */
function pinpress_register_search_routes() {
	register_rest_route(
		'pinpress/v1',
		'/search',
		array(
			'methods'             => 'GET',
			'callback'            => 'pinpress_rest_search',
			'permission_callback' => '__return_true',
			'args'                => array(
				'q'        => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'per_page' => array(
					'default'           => 10,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'page'     => array(
					'default'           => 1,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'type'     => array(
					'default'           => 'all',
					'type'              => 'string',
					'enum'              => array( 'all', 'pins', 'boards', 'users' ),
				),
			),
		)
	);

	// Autocomplete endpoint (lighter weight)
	register_rest_route(
		'pinpress/v1',
		'/search/autocomplete',
		array(
			'methods'             => 'GET',
			'callback'            => 'pinpress_rest_autocomplete',
			'permission_callback' => '__return_true',
			'args'                => array(
				'q' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);

	// Trending topics endpoint
	register_rest_route(
		'pinpress/v1',
		'/search/trending-topics',
		array(
			'methods'             => 'GET',
			'callback'            => 'pinpress_rest_trending_topics',
			'permission_callback' => '__return_true',
		)
	);
}
add_action( 'rest_api_init', 'pinpress_register_search_routes' );

/**
 * Handle trending topics REST request.
 *
 * @return WP_REST_Response
 */
function pinpress_rest_trending_topics() {
	$cached = get_transient( 'pinpress_trending_topics' );

	if ( false !== $cached ) {
		return rest_ensure_response( $cached );
	}

	$topics = get_terms( array(
		'taxonomy'   => 'pinpress_topic',
		'hide_empty' => true,
		'orderby'    => 'count',
		'order'      => 'DESC',
		'number'     => 8,
	) );

	$results = array();

	if ( ! is_wp_error( $topics ) ) {
		foreach ( $topics as $topic ) {
			$results[] = array(
				'id'        => $topic->term_id,
				'name'      => $topic->name,
				'slug'      => $topic->slug,
				'permalink' => get_term_link( $topic ),
				'count'     => $topic->count,
			);
		}
	}

	set_transient( 'pinpress_trending_topics', $results, 30 * MINUTE_IN_SECONDS );

	return rest_ensure_response( $results );
}

/**
 * Handle search REST request.
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error
 */
function pinpress_rest_search( $request ) {
	// Rate limiting: Limit search requests to prevent abuse
	$rate_limit_key = 'pinpress_search_' . pinpress_get_client_ip();
	$rate_limit     = get_transient( $rate_limit_key );
	$max_requests   = apply_filters( 'pinpress_search_rate_limit', 30 ); // 30 requests per minute

	if ( false === $rate_limit ) {
		set_transient( $rate_limit_key, 1, MINUTE_IN_SECONDS );
	} elseif ( $rate_limit >= $max_requests ) {
		return new WP_Error(
			'rate_limit_exceeded',
			__( 'Too many search requests. Please wait a moment before trying again.', 'pingrid-connect' ),
			array( 'status' => 429 )
		);
	} else {
		set_transient( $rate_limit_key, $rate_limit + 1, MINUTE_IN_SECONDS );
	}

	$query    = $request->get_param( 'q' );
	$per_page = min( $request->get_param( 'per_page' ), 50 ); // Max 50
	$page     = $request->get_param( 'page' );
	$type     = $request->get_param( 'type' );

	$results = array(
		'pins'   => array(),
		'boards' => array(),
		'users'  => array(),
		'total'  => 0,
	);

	// Search pins
	if ( 'all' === $type || 'pins' === $type ) {
		$pin_args = array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'has_password'   => false, // Never surface password-protected pins or their excerpts.
			'posts_per_page' => $per_page,
			'paged'          => $page,
		);

		// The index sees topics and alt text; WordPress search sees neither.
		$matches = class_exists( 'Pinpress_Search_Index' )
			? Pinpress_Search_Index::search( (string) $query )
			: array();

		if ( array() !== $matches ) {
			$pin_args['post__in'] = $matches;
			$pin_args['orderby']  = 'post__in';
		} else {
			$pin_args['s'] = $query;
		}

		$pin_query = new WP_Query( $pin_args );

		foreach ( $pin_query->posts as $post ) {
			$thumbnail_id  = get_post_thumbnail_id( $post->ID );
			$thumbnail_url = $thumbnail_id ? wp_get_attachment_image_url( $thumbnail_id, 'thumbnail' ) : '';
			$full_url      = $thumbnail_id ? wp_get_attachment_image_url( $thumbnail_id, 'full' ) : '';

			$results['pins'][] = array(
				'id'        => $post->ID,
				'title'     => get_the_title( $post->ID ),
				'excerpt'   => wp_trim_words( $post->post_content, 20, '...' ),
				'permalink' => get_permalink( $post->ID ),
				'image'     => array(
					'thumbnail' => $thumbnail_url,
					'full'      => $full_url,
				),
				'author'    => array(
					'id'     => $post->post_author,
					'name'   => get_the_author_meta( 'display_name', $post->post_author ),
					'avatar' => get_avatar_url( $post->post_author, array( 'size' => 48 ) ),
				),
				'stats'     => array(
					'likes' => (int) get_post_meta( $post->ID, '_pinpress_likes', true ),
					'saves' => (int) get_post_meta( $post->ID, '_pinpress_saves', true ),
				),
			);
		}

		$results['total'] += $pin_query->found_posts;
	}

	// Search boards
	if ( 'all' === $type || 'boards' === $type ) {
		$board_args = array(
			'taxonomy'   => 'pinpress_board',
			'search'     => $query,
			'hide_empty' => false,
			'number'     => $per_page,
			'offset'     => ( $page - 1 ) * $per_page,
		);

		$boards = get_terms( $board_args );

		if ( ! is_wp_error( $boards ) ) {
			$current_user_id = get_current_user_id();

			foreach ( $boards as $board ) {
				// Skip private boards the user cannot access
				if ( function_exists( 'pinpress_can_user_access_board' ) && ! pinpress_can_user_access_board( $current_user_id, $board->term_id ) ) {
					continue;
				}

				$cover_id  = get_term_meta( $board->term_id, '_pinpress_cover_image_id', true );
				$cover_url = $cover_id ? wp_get_attachment_image_url( $cover_id, 'thumbnail' ) : '';
				$owner_id  = get_term_meta( $board->term_id, '_pinpress_owner_id', true );

				$results['boards'][] = array(
					'id'          => $board->term_id,
					'name'        => $board->name,
					'description' => $board->description,
					'permalink'   => get_term_link( $board ),
					'cover'       => $cover_url,
					'pin_count'   => $board->count,
					'owner'       => array(
						'id'     => $owner_id,
						'name'   => get_the_author_meta( 'display_name', $owner_id ),
						'avatar' => get_avatar_url( $owner_id, array( 'size' => 48 ) ),
					),
				);
			}

			// Count only the boards the viewer may actually see, so the total
			// never reveals how many private boards were filtered out above.
			$results['total'] += count( $results['boards'] );
		}
	}

	// Search users
	if ( 'all' === $type || 'users' === $type ) {
		$user_args = array(
			'search'         => '*' . $query . '*',
			'search_columns' => array( 'user_login', 'user_nicename', 'display_name' ),
			'number'         => $per_page,
			'offset'         => ( $page - 1 ) * $per_page,
		);

		$user_query = new WP_User_Query( $user_args );

		foreach ( $user_query->get_results() as $user ) {
			// Skip users with private profiles
			if ( function_exists( 'pinpress_is_profile_public' ) && ! pinpress_is_profile_public( $user->ID ) ) {
				continue;
			}

			// Get user's pin count
			$pin_count = count_user_posts( $user->ID, 'post' );

			$results['users'][] = array(
				'id'        => $user->ID,
				'name'      => $user->display_name,
				'username'  => $user->user_nicename,
				'permalink' => get_author_posts_url( $user->ID ),
				'avatar'    => get_avatar_url( $user->ID, array( 'size' => 96 ) ),
				'pin_count' => $pin_count,
			);
		}

		// Count only the visible profiles, not every match, so the total does
		// not leak how many private profiles exist.
		$results['total'] += count( $results['users'] );
	}

	return rest_ensure_response( $results );
}

/**
 * Handle autocomplete REST request (simplified for speed).
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error
 */
function pinpress_rest_autocomplete( $request ) {
	// Rate limiting: Limit autocomplete requests (more lenient than full search)
	$rate_limit_key = 'pinpress_autocomplete_' . pinpress_get_client_ip();
	$rate_limit     = get_transient( $rate_limit_key );
	$max_requests   = apply_filters( 'pinpress_autocomplete_rate_limit', 60 ); // 60 requests per minute

	if ( false === $rate_limit ) {
		set_transient( $rate_limit_key, 1, MINUTE_IN_SECONDS );
	} elseif ( $rate_limit >= $max_requests ) {
		return new WP_Error(
			'rate_limit_exceeded',
			__( 'Too many requests. Please wait a moment.', 'pingrid-connect' ),
			array( 'status' => 429 )
		);
	} else {
		set_transient( $rate_limit_key, $rate_limit + 1, MINUTE_IN_SECONDS );
	}

	$query = $request->get_param( 'q' );

	if ( strlen( $query ) < 2 ) {
		return rest_ensure_response( array() );
	}

	$results = array();

	// Search topics first (lightweight)
	$topic_args = array(
		'taxonomy'   => 'pinpress_topic',
		'search'     => $query,
		'hide_empty' => false,
		'number'     => 3,
	);

	$topics = get_terms( $topic_args );

	if ( ! is_wp_error( $topics ) ) {
		foreach ( $topics as $topic ) {
			$results[] = array(
				'id'        => $topic->term_id,
				'title'     => $topic->name,
				'permalink' => get_term_link( $topic ),
				'image'     => null,
				'subtitle'  => $topic->count . ' ' . _n( 'pin', 'pins', $topic->count, 'pingrid-connect' ),
				'type'      => 'topic',
				'icon'      => 'tag',
			);
		}
	}

	// Search boards
	$board_args = array(
		'taxonomy'   => 'pinpress_board',
		'search'     => $query,
		'hide_empty' => false,
		'number'     => 3,
	);

	$boards = get_terms( $board_args );

	if ( ! is_wp_error( $boards ) ) {
		$current_user_id = get_current_user_id();

		foreach ( $boards as $board ) {
			// Skip private boards the user cannot access
			if ( function_exists( 'pinpress_can_user_access_board' ) && ! pinpress_can_user_access_board( $current_user_id, $board->term_id ) ) {
				continue;
			}

			// Get first pin image as board cover
			$cover_url = '';
			$board_pins = get_posts( array(
				'post_type'      => 'post',
				'posts_per_page' => 1,
				'tax_query'      => array(
					array(
						'taxonomy' => 'pinpress_board',
						'field'    => 'term_id',
						'terms'    => $board->term_id,
					),
				),
			) );

			if ( ! empty( $board_pins ) ) {
				$cover_url = get_the_post_thumbnail_url( $board_pins[0]->ID, 'thumbnail' );
			}

			$results[] = array(
				'id'        => $board->term_id,
				'title'     => $board->name,
				'permalink' => get_term_link( $board ),
				'image'     => array(
					'thumbnail' => $cover_url,
				),
				'subtitle'  => $board->count . ' ' . _n( 'pin', 'pins', $board->count, 'pingrid-connect' ),
				'type'      => 'board',
				'icon'      => 'board',
			);
		}
	}

	// Search pins (quick search)
	$pin_args = array(
		'post_type'      => 'post',
		'post_status'    => 'publish',
		'has_password'   => false, // Never surface password-protected pins.
		's'              => $query,
		'posts_per_page' => 5,
		'no_found_rows'  => true, // Speed optimization
	);

	$pin_query = new WP_Query( $pin_args );

	foreach ( $pin_query->posts as $post ) {
		$thumbnail_id  = get_post_thumbnail_id( $post->ID );
		$thumbnail_url = $thumbnail_id ? wp_get_attachment_image_url( $thumbnail_id, 'thumbnail' ) : '';

		$results[] = array(
			'id'        => $post->ID,
			'title'     => get_the_title( $post->ID ),
			'permalink' => get_permalink( $post->ID ),
			'image'     => array(
				'thumbnail' => $thumbnail_url,
			),
			'subtitle'  => get_the_author_meta( 'display_name', $post->post_author ),
			'type'      => 'pin',
			'icon'      => 'pin',
		);
	}

	return rest_ensure_response( $results );
}
