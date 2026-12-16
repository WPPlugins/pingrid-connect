<?php
/**
 * AJAX Handler for Loading Pins via Infinite Scroll
 *
 * Handles AJAX requests for loading pins by author or saved status
 *
 * @package Pingrid
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Load pins via AJAX for infinite scroll
 */
function pinpress_ajax_load_pins() {
	// Verify nonce - reject if missing or invalid
	if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'pinpress_save_nonce' ) ) {
		wp_send_json_error( [
			'message' => __( 'Security verification failed. Please refresh the page and try again.', 'pingrid-connect' ),
		], 403 );
	}

	// Get parameters
	$author_id = isset( $_POST['author_id'] ) ? absint( $_POST['author_id'] ) : 0;
	$tab = isset( $_POST['tab'] ) ? sanitize_text_field( wp_unslash( $_POST['tab'] ) ) : 'created';
	$paged = isset( $_POST['paged'] ) ? absint( $_POST['paged'] ) : 1;
	$per_page = isset( $_POST['per_page'] ) ? absint( $_POST['per_page'] ) : 20;
	$feed_type = isset( $_POST['feed_type'] ) ? sanitize_text_field( wp_unslash( $_POST['feed_type'] ) ) : '';
	$taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';
	$term_id = isset( $_POST['term_id'] ) ? absint( $_POST['term_id'] ) : 0;

	// Search page parameters
	$is_search      = isset( $_POST['is_search'] ) && '1' === $_POST['is_search'];
	$search_query   = isset( $_POST['search_query'] ) ? sanitize_text_field( wp_unslash( $_POST['search_query'] ) ) : '';
	$search_date    = isset( $_POST['search_date'] ) ? sanitize_text_field( wp_unslash( $_POST['search_date'] ) ) : 'any';
	$search_sort    = isset( $_POST['search_sort'] ) ? sanitize_text_field( wp_unslash( $_POST['search_sort'] ) ) : 'relevant';
	$search_topic   = isset( $_POST['search_topic'] ) ? absint( $_POST['search_topic'] ) : 0;
	$search_content = isset( $_POST['search_content'] ) ? sanitize_text_field( wp_unslash( $_POST['search_content'] ) ) : 'all';
	$search_author  = isset( $_POST['search_author'] ) ? absint( $_POST['search_author'] ) : 0;

	// Handle search results page pagination
	if ( $is_search ) {
		$search_args = array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'posts_per_page'      => $per_page,
			'paged'               => $paged,
			'suppress_filters'    => false,
			'ignore_sticky_posts' => true,
		);

		// Only add search term if non-empty
		if ( ! empty( $search_query ) ) {
			$search_args['s'] = $search_query;
		}

		// Date filter
		switch ( $search_date ) {
			case 'day':
				$search_args['date_query'] = array( array( 'after' => '24 hours ago' ) );
				break;
			case 'week':
				$search_args['date_query'] = array( array( 'after' => '1 week ago' ) );
				break;
			case 'month':
				$search_args['date_query'] = array( array( 'after' => '1 month ago' ) );
				break;
			case 'year':
				$search_args['date_query'] = array( array( 'after' => '1 year ago' ) );
				break;
		}

		// Sort filter
		if ( 'newest' === $search_sort ) {
			$search_args['orderby'] = 'date';
			$search_args['order']   = 'DESC';
		} elseif ( 'saves' === $search_sort ) {
			$search_args['orderby']  = 'meta_value_num';
			$search_args['meta_key'] = '_pinpress_saves';
			$search_args['order']    = 'DESC';
		} elseif ( 'likes' === $search_sort ) {
			$search_args['orderby']  = 'meta_value_num';
			$search_args['meta_key'] = '_pinpress_likes';
			$search_args['order']    = 'DESC';
		}

		// Topic filter
		if ( $search_topic > 0 ) {
			$search_args['tax_query'] = array(
				array(
					'taxonomy' => 'pinpress_topic',
					'field'    => 'term_id',
					'terms'    => $search_topic,
				),
			);
		}

		// Content type filter
		if ( 'videos' === $search_content ) {
			$search_args['meta_query'] = array(
				array(
					'key'     => '_pinpress_is_video',
					'value'   => '1',
					'compare' => '=',
				),
			);
		} elseif ( 'images' === $search_content ) {
			$search_args['meta_query'] = array(
				'relation' => 'OR',
				array(
					'key'     => '_pinpress_is_video',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_pinpress_is_video',
					'value'   => '0',
					'compare' => '=',
				),
			);
		}

		// Author filter
		if ( $search_author > 0 ) {
			$search_args['author'] = $search_author;
		}

		$query = new WP_Query( $search_args );

		// Pre-fetch interaction states for all search result pins to avoid N+1 queries.
		if ( is_user_logged_in() && ! empty( $query->posts ) ) {
			$all_post_ids = wp_list_pluck( $query->posts, 'ID' );
			if ( function_exists( 'pinpress_batch_check_user_liked_pins' ) ) {
				pinpress_batch_check_user_liked_pins( $all_post_ids, get_current_user_id() );
			}
			if ( function_exists( 'pinpress_batch_check_user_saved_pins' ) ) {
				pinpress_batch_check_user_saved_pins( $all_post_ids, get_current_user_id() );
			}
		}

		$pins = array();
		if ( $query->have_posts() ) {
			while ( $query->have_posts() ) {
				$query->the_post();
				$pins[] = pinpress_prepare_pin_data( get_post() );
			}
			wp_reset_postdata();
		}

		$has_more = $query->found_posts > ( $paged * $per_page );

		wp_send_json_success( array(
			'pins'      => $pins,
			'has_more'  => $has_more,
			'total'     => $query->found_posts,
			'max_pages' => $query->max_num_pages,
		) );
	}

	// Use feed algorithm for homepage (no author_id, no special feed_type, no taxonomy filter).
	// Feed uses server-side batch caching — no exclude list needed from client.
	if ( ! $author_id && empty( $feed_type ) && ! $term_id && class_exists( 'Pinpress_Feed_Algorithm' ) ) {
		$user_id  = get_current_user_id();
		$feed_ids = Pinpress_Feed_Algorithm::get_feed( $user_id, $paged, $per_page + 1 );
		$has_more = count( $feed_ids ) > $per_page;
		$feed_ids = array_slice( $feed_ids, 0, $per_page );

		if ( ! empty( $feed_ids ) ) {
			// Fetch pin data for these IDs
			$query = new WP_Query( array(
				'post_type'      => 'post',
				'post__in'       => $feed_ids,
				'posts_per_page' => count( $feed_ids ),
				'orderby'        => 'post__in',
				'post_status'    => 'publish',
			) );

			// Pre-fetch interaction states for feed pins to avoid N+1 queries.
			if ( is_user_logged_in() && ! empty( $query->posts ) ) {
				$all_post_ids = wp_list_pluck( $query->posts, 'ID' );
				if ( function_exists( 'pinpress_batch_check_user_liked_pins' ) ) {
					pinpress_batch_check_user_liked_pins( $all_post_ids, get_current_user_id() );
				}
				if ( function_exists( 'pinpress_batch_check_user_saved_pins' ) ) {
					pinpress_batch_check_user_saved_pins( $all_post_ids, get_current_user_id() );
				}
			}

			$pins = array();
			if ( $query->have_posts() ) {
				while ( $query->have_posts() ) {
					$query->the_post();
					$pins[] = pinpress_prepare_pin_data( get_post() );
				}
				wp_reset_postdata();
			}

			wp_send_json_success( array(
				'pins'     => $pins,
				'has_more' => $has_more,
				'total'    => count( $feed_ids ),
			) );
		}

		// Fallback if feed algorithm returns empty
		wp_send_json_success( array(
			'pins'     => array(),
			'has_more' => false,
			'total'    => 0,
		) );
	}

	// Build WP_Query arguments for other cases (author pages, etc.)
	$args = array(
		'post_type'           => 'post',
		'posts_per_page'      => $per_page,
		'paged'               => $paged,
		'post_status'         => 'publish',
		'orderby'             => array( 'date' => 'DESC', 'ID' => 'DESC' ),
		'suppress_filters'    => false,
		'ignore_sticky_posts' => true,
		'cache_results'       => false,
	);

	// If taxonomy filter is provided (topic or board archive pages)
	$allowed_taxonomies = array( 'pinpress_topic', 'pinpress_board' );
	if ( $term_id && $taxonomy && in_array( $taxonomy, $allowed_taxonomies, true ) ) {
		$term = get_term( $term_id, $taxonomy );
		if ( $term && ! is_wp_error( $term ) ) {
			$args['tax_query'] = array(
				array(
					'taxonomy' => $taxonomy,
					'field'    => 'term_id',
					'terms'    => $term_id,
				),
			);
		}
	}

	// If author_id is provided, filter by author or saved pins
	if ( $author_id && get_user_by( 'id', $author_id ) ) {
		// Filter by tab
		if ( 'saved' === $tab ) {
			/*
			 * Respect the owner's "show saved pins" privacy toggle here, not only
			 * in the profile template: this endpoint (also registered for logged-out
			 * requests) returned a private user's saves to anyone who asked.
			 */
			// Saved-pins visibility is enforced below via pinpress_can_view_user_data().
			$saved_public     = ( ! function_exists( 'pinpress_can_view_user_data' ) || pinpress_can_view_user_data( get_current_user_id(), $author_id, 'saved_pins' ) );
			if ( $author_id !== get_current_user_id() && ! $saved_public && ! current_user_can( 'manage_options' ) ) {
				wp_send_json_success(
					array(
						'pins'     => array(),
						'has_more' => false,
						'total'    => 0,
					)
				);
			}

			// Get saved pins from interactions table (much faster than meta)
			$saved_pins = Pinpress_Interactions_Adapter::get_pins_by_user_interaction( $author_id, 'save', 200 );
			if ( ! empty( $saved_pins ) ) {
				$args['post__in'] = $saved_pins;
			} else {
				// No saved pins - return empty
				wp_send_json_success(
					array(
						'pins'     => array(),
						'has_more' => false,
						'total'    => 0,
					)
				);
			}
		} else {
			// Filter by author (created pins)
			$args['author'] = $author_id;
		}
	}

	// Following feed - get pins from users AND boards the current user follows
	if ( 'following' === $feed_type && is_user_logged_in() ) {
		$current_user_id = get_current_user_id();

		// Get followed users
		$following_user_ids = Pinpress_Relationships_Adapter::get_following( $current_user_id, 1000, 0 );

		// Get followed boards
		$following_board_ids = Pinpress_Relationships_Adapter::get_followed_boards( $current_user_id, 1000, 0 );

		$has_followed_users  = ! empty( $following_user_ids );
		$has_followed_boards = ! empty( $following_board_ids );

		if ( ! $has_followed_users && ! $has_followed_boards ) {
			// Not following anyone or any boards - return empty
			wp_send_json_success(
				array(
					'pins'     => array(),
					'has_more' => false,
					'total'    => 0,
					'message'  => __( 'Follow some users or boards to see their pins here!', 'pingrid-connect' ),
				)
			);
		}

		// Build query based on what user follows
		if ( $has_followed_users && $has_followed_boards ) {
			// Following both users and boards - need to get pins from either
			// Use post__in with IDs from both queries for proper merging
			$user_pins = get_posts( array(
				'post_type'        => 'post',
				'post_status'      => 'publish',
				'author__in'       => $following_user_ids,
				'posts_per_page'   => 500,
				'fields'           => 'ids',
				'suppress_filters' => false,
			) );

			$board_pins = get_posts( array(
				'post_type'        => 'post',
				'post_status'      => 'publish',
				'posts_per_page'   => 500,
				'fields'           => 'ids',
				'suppress_filters' => false,
				'tax_query'        => array(
					array(
						'taxonomy' => 'pinpress_board',
						'field'    => 'term_id',
						'terms'    => $following_board_ids,
					),
				),
			) );

			// Merge and deduplicate pin IDs
			$all_pin_ids = array_unique( array_merge( $user_pins, $board_pins ) );

			if ( ! empty( $all_pin_ids ) ) {
				$args['post__in'] = $all_pin_ids;
				$args['orderby']  = 'date';
			} else {
				wp_send_json_success(
					array(
						'pins'     => array(),
						'has_more' => false,
						'total'    => 0,
						'message'  => __( 'No pins from people or boards you follow yet.', 'pingrid-connect' ),
					)
				);
			}
		} elseif ( $has_followed_users ) {
			// Only following users
			$args['author__in'] = $following_user_ids;
		} elseif ( $has_followed_boards ) {
			// Only following boards
			$args['tax_query'] = array(
				array(
					'taxonomy' => 'pinpress_board',
					'field'    => 'term_id',
					'terms'    => $following_board_ids,
				),
			);
		}
	}
	// If no author_id, just load latest pins (for general pages)

	// Execute query
	$query = new WP_Query( $args );

	// Pre-fetch interaction states for all pins to avoid N+1 queries.
	if ( is_user_logged_in() && ! empty( $query->posts ) ) {
		$all_post_ids = wp_list_pluck( $query->posts, 'ID' );
		if ( function_exists( 'pinpress_batch_check_user_liked_pins' ) ) {
			pinpress_batch_check_user_liked_pins( $all_post_ids, get_current_user_id() );
		}
		if ( function_exists( 'pinpress_batch_check_user_saved_pins' ) ) {
			pinpress_batch_check_user_saved_pins( $all_post_ids, get_current_user_id() );
		}
	}

	// Prepare pins data
	$pins = array();
	if ( $query->have_posts() ) {
		while ( $query->have_posts() ) {
			$query->the_post();
			$pins[] = pinpress_prepare_pin_data( get_post() );
		}
		wp_reset_postdata();
	}

	// Determine if there are more pins
	$has_more = $query->found_posts > ( $paged * $per_page );

	// Return response
	wp_send_json_success(
		array(
			'pins'      => $pins,
			'has_more'  => $has_more,
			'total'     => $query->found_posts,
			'max_pages' => $query->max_num_pages,
		)
	);
}
add_action( 'wp_ajax_pinpress_load_pins', 'pinpress_ajax_load_pins' );
add_action( 'wp_ajax_nopriv_pinpress_load_pins', 'pinpress_ajax_load_pins' );

/**
 * Prepare pin data for JSON response
 *
 * @param WP_Post $post Pin post object.
 * @return array Pin data.
 */
function pinpress_prepare_pin_data( $post ) {
	$thumbnail_id = get_post_thumbnail_id( $post->ID );
	$thumbnail_url = '';
	$thumbnail_width = 236;
	$thumbnail_height = 300;

	if ( $thumbnail_id ) {
		$full_image = wp_get_attachment_image_src( $thumbnail_id, 'full' );
		if ( $full_image ) {
			$thumbnail_url = $full_image[0];
			$thumbnail_width = $full_image[1];
			$thumbnail_height = $full_image[2];
		}
	}

	// Get user interaction state using adapters (O(1) lookups)
	$current_user_id = get_current_user_id();
	$user_liked = false;
	$user_saved = false;

	if ( $current_user_id ) {
		// Use adapters for O(1) interaction checks instead of array searches
		$user_liked = Pinpress_Interactions_Adapter::has_interaction( $current_user_id, $post->ID, 'like' );
		$user_saved = Pinpress_Interactions_Adapter::has_interaction( $current_user_id, $post->ID, 'save' );
	}

	// Get pin statistics from stats table
	$pin_stats = Pinpress_Stats_Updater::get_all_pin_stats( $post->ID );

	// Get board
	$boards = get_the_terms( $post->ID, 'pinpress_board' );
	$board_data = null;
	if ( $boards && ! is_wp_error( $boards ) && ! empty( $boards ) ) {
		$board = $boards[0];
		$board_link = get_term_link( $board );
		$board_data = array(
			'id'   => $board->term_id,
			'name' => $board->name,
			'url'  => is_wp_error( $board_link ) ? '' : $board_link,
		);
	}

	// Get tags (topics taxonomy)
	$tags = get_the_terms( $post->ID, 'pinpress_topic' );
	$tags_data = array();
	if ( $tags && ! is_wp_error( $tags ) ) {
		foreach ( array_slice( $tags, 0, 3 ) as $tag ) {
			$tags_data[] = array(
				'id'   => $tag->term_id,
				'name' => $tag->name,
				'slug' => $tag->slug,
				'url'  => get_term_link( $tag ),
			);
		}
	}

	$comments_count = (int) get_comments_number( $post->ID );

	$author = get_user_by( 'id', $post->post_author );

	return array(
		'id'                => $post->ID,
		'title'             => array( 'rendered' => get_the_title( $post->ID ) ),
		'thumbnail_url'     => $thumbnail_url,
		'thumbnail_width'   => $thumbnail_width,
		'thumbnail_height'  => $thumbnail_height,
		'permalink'         => get_permalink( $post->ID ),
		'source_url'        => get_post_meta( $post->ID, '_pinpress_source_url', true ),
		'media_type'        => ( $media_type = get_post_meta( $post->ID, '_pinpress_media_type', true ) ) ? $media_type : 'image',
		'video_url'         => ( $video_id = get_post_meta( $post->ID, '_pinpress_video_id', true ) ) ? wp_get_attachment_url( $video_id ) : '',
		'video_duration'    => get_post_meta( $post->ID, '_pinpress_video_duration', true ),
		'user_liked'        => $user_liked,
		'user_saved'        => $user_saved,
		'board'             => $board_data,
		'tags'              => $tags_data,
		'comments_count'    => $comments_count,
		// Stats from new optimized stats table
		'stats'             => array(
			'likes'       => $pin_stats ? (int) $pin_stats->like_count : 0,
			'saves'       => $pin_stats ? (int) $pin_stats->save_count : 0,
			'views'       => $pin_stats ? (int) $pin_stats->view_count : 0,
			'shares'      => $pin_stats ? (int) $pin_stats->share_count : 0,
			'comments'    => $comments_count,
		),
		'author'            => array(
			'id'     => $author->ID,
			'name'   => $author->display_name,
			'avatar' => get_avatar_url( $author->ID ),
		),
	);
}
