<?php
/**
 * Related Pins Algorithm.
 *
 * Finds related pins using a multi-signal scoring system. The free build
 * scores on the two signals that need nothing but the site's own taxonomy:
 *
 * 1. Same board (strongest context signal)
 * 2. Same topic taxonomy
 *
 * The paid build adds visual-similarity and same-author signals through the
 * `pinpress_related_pins_scores` filter, and the cloud recommender plugs into
 * `pinpress_related_pins`. Neither of those ships in this build.
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get related pins for a given pin.
 *
 * The scored candidate pool is cached site-wide, but the per-viewer privacy
 * filter runs on every call and never from cache: a pin one member can see
 * through a private board must never reach another member because the first
 * warmed the transient.
 *
 * @param int   $pin_id    The pin ID to find related pins for.
 * @param int   $limit     Number of related pins to return.
 * @param array $exclude   Additional post IDs to exclude.
 * @param bool  $use_cache Whether to use cache (default true).
 * @return array Array of related pin IDs sorted by relevance score.
 */
function pinpress_get_related_pins( $pin_id, $limit = 20, $exclude = array(), $use_cache = true ) {
	$pin = get_post( $pin_id );
	if ( ! $pin || 'post' !== $pin->post_type || 'publish' !== $pin->post_status ) {
		// Only published pins have public related content. Refusing drafts,
		// pending and private pins stops a caller inferring a non-public pin's
		// boards and topics through the public related-pins endpoint.
		return array();
	}

	/*
	 * Refuse a pin the viewer can reach only through a private board they
	 * cannot access: returning its related pins would reveal that pin's topics
	 * and associations. A pin in no board, or in any board the viewer can see,
	 * passes this check.
	 */
	if ( empty( pinpress_filter_related_pins_for_viewer( array( (int) $pin_id ), get_current_user_id() ) ) ) {
		return array();
	}

	$limit        = max( 1, (int) $limit );
	$pool_size    = max( 50, $limit * 3 );
	$cache_key    = 'pinpress_related_' . $pin_id . '_' . $limit;
	$cache_expiry = apply_filters( 'pinpress_related_pins_cache_expiry', HOUR_IN_SECONDS );

	// Extra excludes make the result caller-specific, so that run is never cached.
	$cacheable = $use_cache && empty( array_diff( (array) $exclude, array( $pin_id ) ) );

	$candidate_ids = false;
	if ( $cacheable ) {
		$cached = get_transient( $cache_key );
		if ( false !== $cached && is_array( $cached ) ) {
			$candidate_ids = $cached;
		}
	}

	if ( false === $candidate_ids ) {
		$candidate_ids = pinpress_build_related_pin_pool( $pin, $pool_size, (array) $exclude );

		if ( $cacheable ) {
			set_transient( $cache_key, $candidate_ids, $cache_expiry );
		}
	}

	// Privacy filtering is per viewer and runs on every call, never from the
	// shared transient above.
	$viewer          = get_current_user_id();
	$related_pin_ids = pinpress_filter_related_pins_for_viewer( $candidate_ids, $viewer );
	$related_pin_ids = array_slice( $related_pin_ids, 0, $limit );

	// Top up with recent pins if the viewer's filtered set is short.
	if ( count( $related_pin_ids ) < $limit ) {
		$fill_count   = $limit - count( $related_pin_ids );
		$fill_exclude = array_merge( (array) $exclude, array( (int) $pin_id ), $related_pin_ids );

		$fill_pins = get_posts( array(
			'post_type'        => 'post',
			'has_password'     => false,
			'posts_per_page'   => $fill_count * 3,
			'post__not_in'     => $fill_exclude,
			'orderby'          => 'date',
			'order'            => 'DESC',
			'fields'           => 'ids',
			'suppress_filters' => false,
		) );

		$fill_pins       = pinpress_filter_related_pins_for_viewer( $fill_pins, $viewer );
		$related_pin_ids = array_slice( array_merge( $related_pin_ids, $fill_pins ), 0, $limit );
	}

	return $related_pin_ids;
}

/**
 * Build the scored, viewer-independent candidate pool for a pin.
 *
 * @param WP_Post $pin       The source pin.
 * @param int     $pool_size How many candidates to keep.
 * @param array   $exclude   Post IDs to exclude.
 * @return int[] Ordered candidate pin IDs.
 */
function pinpress_build_related_pin_pool( $pin, $pool_size, $exclude = array() ) {
	$pin_id    = (int) $pin->ID;
	$author_id = (int) $pin->post_author;
	$exclude   = array_merge( array( $pin_id ), array_map( 'absint', (array) $exclude ) );

	$related_scores = array();

	$weights = array(
		'same_board' => 10,
		'same_topic' => 7,
	);

	// Get pin's boards.
	$boards    = wp_get_post_terms( $pin_id, 'pinpress_board', array( 'fields' => 'ids' ) );
	$board_ids = ! is_wp_error( $boards ) ? $boards : array();

	// Get pin's topics (not post_tag).
	$topics    = wp_get_post_terms( $pin_id, 'pinpress_topic', array( 'fields' => 'ids' ) );
	$topic_ids = ! is_wp_error( $topics ) ? $topics : array();

	// ── Signal 1: Same board (strongest context) ──────────────────
	if ( ! empty( $board_ids ) ) {
		$board_pins = get_posts( array(
			'post_type'        => 'post',
			'posts_per_page'   => 50,
			'post__not_in'     => $exclude,
			'fields'           => 'ids',
			'suppress_filters' => false,
			'has_password'     => false,
			'tax_query'        => array(
				array(
					'taxonomy' => 'pinpress_board',
					'field'    => 'term_id',
					'terms'    => $board_ids,
				),
			),
		) );

		foreach ( $board_pins as $related_id ) {
			if ( ! isset( $related_scores[ $related_id ] ) ) {
				$related_scores[ $related_id ] = 0;
			}
			$related_scores[ $related_id ] += $weights['same_board'];
		}
	}

	// ── Signal 2: Same topic taxonomy ─────────────────────────────
	if ( ! empty( $topic_ids ) ) {
		$topic_pins = get_posts( array(
			'post_type'        => 'post',
			'posts_per_page'   => 50,
			'post__not_in'     => $exclude,
			'fields'           => 'ids',
			'suppress_filters' => false,
			'has_password'     => false,
			'tax_query'        => array(
				array(
					'taxonomy' => 'pinpress_topic',
					'field'    => 'term_id',
					'terms'    => $topic_ids,
				),
			),
		) );

		if ( ! empty( $topic_pins ) ) {
			update_object_term_cache( $topic_pins, 'post' );
		}

		foreach ( $topic_pins as $related_id ) {
			if ( ! isset( $related_scores[ $related_id ] ) ) {
				$related_scores[ $related_id ] = 0;
			}
			// Bonus for multiple matching topics.
			$related_topics = wp_get_post_terms( $related_id, 'pinpress_topic', array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $related_topics ) ) {
				$matching = count( array_intersect( $topic_ids, $related_topics ) );
				$related_scores[ $related_id ] += $matching * $weights['same_topic'];
			}
		}
	}

	/**
	 * Filter the related-pin score map before it is ranked.
	 *
	 * The paid build hooks this to add visual-similarity and same-author
	 * signals. Nothing in the free build touches it.
	 *
	 * @since 2.0.0
	 *
	 * @param array<int,int> $related_scores Map of candidate pin ID to score.
	 * @param int            $pin_id         The source pin ID.
	 * @param int            $author_id      The source pin's author.
	 * @param int[]          $exclude        Excluded pin IDs.
	 */
	$related_scores = (array) apply_filters( 'pinpress_related_pins_scores', $related_scores, $pin_id, $author_id, $exclude );

	// Sort by score (highest first).
	arsort( $related_scores );

	$pool = array_slice( array_keys( $related_scores ), 0, $pool_size );

	/**
	 * Filter the related pins pool.
	 *
	 * The seam a better source replaces the local scoring through, without
	 * this function having to know anything about it. The per-viewer privacy
	 * filter runs after this pool is returned, so a source here does not need
	 * to know the viewer, but must still return only publishable pins.
	 *
	 * @since 2.0.0
	 *
	 * @param int[] $pool   Ordered candidate pin IDs.
	 * @param int   $pin_id The pin they relate to.
	 * @param int   $limit  How many candidates were asked for.
	 */
	$filtered = apply_filters( 'pinpress_related_pins', $pool, $pin_id, $pool_size );

	if ( is_array( $filtered ) ) {
		$pool = array_slice( array_values( array_map( 'absint', $filtered ) ), 0, $pool_size );
	}

	return $pool;
}

/**
 * Remove pins the given viewer may not see through a private board.
 *
 * A pin that lives only in boards the viewer cannot read is dropped; a pin
 * that is also in at least one readable board is kept.
 *
 * @param int[] $pin_ids Candidate pin IDs.
 * @param int   $user_id Current viewer (0 for anonymous).
 * @return int[] Filtered, re-indexed pin IDs.
 */
function pinpress_filter_related_pins_for_viewer( $pin_ids, $user_id ) {
	$pin_ids = array_values( array_filter( array_map( 'absint', (array) $pin_ids ) ) );

	if ( empty( $pin_ids ) ) {
		return $pin_ids;
	}

	/*
	 * Drop anything that is no longer a published, non-password-protected pin.
	 * Candidate lists can be served from a transient cache, so a pin that was
	 * unpublished, trashed or password-protected after it was cached must not
	 * leak now. This runs on every call, cache hit or miss.
	 */
	$pin_ids = array_values(
		array_filter(
			$pin_ids,
			function ( $pid ) {
				$p = get_post( $pid );
				return $p && 'post' === $p->post_type && 'publish' === $p->post_status && '' === $p->post_password;
			}
		)
	);

	if ( empty( $pin_ids ) || ! function_exists( 'pinpress_get_restricted_board_ids' ) ) {
		return $pin_ids;
	}

	$restricted = pinpress_get_restricted_board_ids( $user_id );
	if ( empty( $restricted ) ) {
		return $pin_ids;
	}

	// Prime term cache for the privacy check.
	update_object_term_cache( $pin_ids, 'post' );

	$pin_ids = array_filter(
		$pin_ids,
		function ( $pid ) use ( $restricted ) {
			$pin_boards = wp_get_post_terms( $pid, 'pinpress_board', array( 'fields' => 'ids' ) );
			if ( is_wp_error( $pin_boards ) || empty( $pin_boards ) ) {
				return true;
			}
			return count( array_diff( $pin_boards, $restricted ) ) > 0;
		}
	);

	return array_values( $pin_ids );
}

/**
 * Clear related pins cache for a specific pin.
 *
 * @param int $pin_id The pin ID to clear cache for.
 */
function pinpress_clear_related_pins_cache( $pin_id ) {
	$common_limits = array( 10, 20, 30, 50 );
	foreach ( $common_limits as $limit ) {
		delete_transient( 'pinpress_related_' . $pin_id . '_' . $limit );
	}
}

/**
 * Clear related pins cache when a pin is updated.
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    Post object.
 */
function pinpress_clear_related_cache_on_update( $post_id, $post ) {
	if ( 'post' !== $post->post_type ) {
		return;
	}
	pinpress_clear_related_pins_cache( $post_id );
}
add_action( 'save_post', 'pinpress_clear_related_cache_on_update', 10, 2 );

/**
 * Clear related pins cache when a pin is deleted.
 *
 * @param int $post_id Post ID.
 */
function pinpress_clear_related_cache_on_delete( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post || 'post' !== $post->post_type ) {
		return;
	}
	pinpress_clear_related_pins_cache( $post_id );
}
add_action( 'before_delete_post', 'pinpress_clear_related_cache_on_delete' );

/**
 * Get related pins with full data.
 *
 * @param int $pin_id The pin ID.
 * @param int $limit  Number of pins.
 * @return array Array of pin data.
 */
function pinpress_get_related_pins_data( $pin_id, $limit = 20 ) {
	$related_ids = pinpress_get_related_pins( $pin_id, $limit );

	if ( empty( $related_ids ) ) {
		return array();
	}

	update_meta_cache( 'post', $related_ids );

	$pins = array();

	foreach ( $related_ids as $id ) {
		$pin = get_post( $id );
		if ( ! $pin ) {
			continue;
		}

		$thumbnail_id = get_post_thumbnail_id( $id );
		$img_meta     = wp_get_attachment_metadata( $thumbnail_id );

		$pins[] = array(
			'id'         => $id,
			'title'      => $pin->post_title,
			'permalink'  => get_permalink( $id ),
			'thumbnail'  => get_the_post_thumbnail_url( $id, 'pin-medium' ),
			'full_image' => get_the_post_thumbnail_url( $id, 'full' ),
			'width'      => isset( $img_meta['width'] ) ? $img_meta['width'] : 236,
			'height'     => isset( $img_meta['height'] ) ? $img_meta['height'] : 300,
			'author'     => array(
				'id'     => $pin->post_author,
				'name'   => get_the_author_meta( 'display_name', $pin->post_author ),
				'avatar' => get_avatar_url( $pin->post_author, array( 'size' => 32 ) ),
			),
		);
	}

	return $pins;
}

/**
 * REST API endpoint for related pins.
 */
function pinpress_register_related_pins_endpoint() {
	register_rest_route(
		'pinpress/v1',
		'/pins/(?P<id>\d+)/related',
		array(
			'methods'             => 'GET',
			'callback'            => 'pinpress_rest_get_related_pins',
			/*
			 * A public read endpoint: related pins of a public pin are public
			 * content. The response is still privacy-filtered per viewer by
			 * pinpress_get_related_pins(), so an anonymous caller (user 0) is
			 * filtered against every private board exactly as a logged-out
			 * page view would be.
			 */
			'permission_callback' => '__return_true',
			'args'                => array(
				'id'    => array(
					'required'          => true,
					'validate_callback' => function ( $param ) {
						return is_numeric( $param );
					},
				),
				'limit' => array(
					'default'           => 20,
					'validate_callback' => function ( $param ) {
						return is_numeric( $param ) && $param > 0 && $param <= 50;
					},
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'pinpress_register_related_pins_endpoint' );

/**
 * REST callback for related pins.
 *
 * @param WP_REST_Request $request The request.
 * @return WP_REST_Response
 */
function pinpress_rest_get_related_pins( $request ) {
	$pin_id = (int) $request->get_param( 'id' );
	$limit  = (int) $request->get_param( 'limit' );

	$pins = pinpress_get_related_pins_data( $pin_id, $limit );

	return rest_ensure_response( $pins );
}
