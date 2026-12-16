<?php
/**
 * Template Data Providers.
 *
 * Functions that provide data to theme templates, keeping business logic
 * in the plugin and presentation in the theme.
 *
 * @package Pingrid_Core
 * @since 1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Get explore page data (topics, trending, popular, fresh, picked, creators, boards).
 */
function pinpress_get_explore_data( string $section = '' ): array {
    $data = array(
        'topics'           => array(),
        'trending_pins'    => array(),
        'popular_pins'     => array(),
        'fresh_pins'       => array(),
        'picked_pins'      => array(),
        'popular_creators' => array(),
        'active_boards'    => array(),
    );

    // Topics
    $data['topics'] = get_terms( array(
        'taxonomy'   => 'pinpress_topic',
        'orderby'    => 'count',
        'order'      => 'DESC',
        'number'     => $section === 'topics' ? 50 : 10,
        'hide_empty' => true,
    ) );

    /*
     * Trending.
     *
     * This asked for Pinpress_Trending, a class that lives in the unused
     * boilerplate and is never loaded, so class_exists was always false and
     * the explore page has been shipping an empty trending row. The live
     * implementation scores recent interactions and filters private boards,
     * which the old one did neither of.
     */
    if ( class_exists( 'Pinpress_Engagement_Score' ) ) {
        $data['trending_pins'] = Pinpress_Engagement_Score::get_trending_pins(
            $section === 'trending' ? 40 : 10,
            48,
            array(),
            get_current_user_id()
        );
    }

    // Popular this week (cached)
    $cache_key = 'pinpress_popular_week_pins';
    $popular   = get_transient( $cache_key );
    if ( false === $popular ) {
        $popular = get_posts( array(
            'post_type'      => 'post',
            'posts_per_page' => $section === 'popular' ? 40 : 10,
            'post_status'    => 'publish',
            'meta_key'       => '_pinpress_saves',
            'orderby'        => 'meta_value_num',
            'order'          => 'DESC',
            'date_query'     => array( array( 'after' => '1 week ago' ) ),
            'fields'         => 'ids',
            'suppress_filters' => false,
        ) );
        set_transient( $cache_key, $popular, 15 * MINUTE_IN_SECONDS );
    }
    $data['popular_pins'] = $popular;

    // Fresh pins
    $data['fresh_pins'] = get_posts( array(
        'post_type'      => 'post',
        'posts_per_page' => $section === 'fresh' ? 40 : 10,
        'post_status'    => 'publish',
        'orderby'        => 'date',
        'order'          => 'DESC',
        'fields'         => 'ids',
        'suppress_filters' => false,
    ) );

    // Picked for you (personalized)
    $data['picked_pins'] = pinpress_get_picked_pins( $section === 'picked' ? 40 : 10 );

    // Popular creators (cached)
    $creators_key = 'pinpress_popular_creators';
    $creators     = get_transient( $creators_key );
    if ( false === $creators ) {
        $creators = get_users( array(
            'meta_key' => '_pinpress_followers_count',
            'orderby'  => 'meta_value_num',
            'order'    => 'DESC',
            'number'   => $section === 'creators' ? 20 : 6,
        ) );
        set_transient( $creators_key, $creators, 30 * MINUTE_IN_SECONDS );
    }
    // Filter out private profiles from creator list
    if ( function_exists( 'pinpress_filter_public_user_objects' ) ) {
        $creators = pinpress_filter_public_user_objects( $creators );
    }
    $data['popular_creators'] = $creators;

    // Active boards. The candidate pool is cached site-wide and viewer-neutral;
    // the per-viewer privacy filter runs on every call, never from the transient,
    // so a board made private (or a collaborator removed) stops appearing at once
    // instead of lingering in a cached list for 30 minutes.
    $want       = ( $section === 'boards' ? 20 : 6 );
    $boards_key = 'pinpress_active_boards_pool';
    $boards     = get_transient( $boards_key );
    if ( false === $boards ) {
        $boards = get_terms( array(
            'taxonomy'   => 'pinpress_board',
            'orderby'    => 'count',
            'order'      => 'DESC',
            'number'     => 60, // Candidate pool; the privacy filter prunes it per viewer below.
            'hide_empty' => true,
        ) );
        if ( is_wp_error( $boards ) ) {
            $boards = array();
        }
        set_transient( $boards_key, $boards, 30 * MINUTE_IN_SECONDS );
    }

    // Filter out private boards (and their sections) the current viewer cannot
    // access. Runs every call, cache hit or miss.
    if ( ! empty( $boards ) && function_exists( 'pinpress_get_restricted_board_ids' ) ) {
        $restricted = pinpress_get_restricted_board_ids( get_current_user_id() );
        if ( ! empty( $restricted ) ) {
            $boards = array_values( array_filter( $boards, function ( $board ) use ( $restricted ) {
                return ! in_array( $board->term_id, $restricted, true );
            } ) );
        }
    }

    $data['active_boards'] = array_slice( $boards, 0, $want );

    return $data;
}

/**
 * Get personalized "picked for you" pins.
 */
function pinpress_get_picked_pins( int $limit = 10 ): array {
    if ( ! is_user_logged_in() ) {
        return pinpress_get_random_popular_pins( $limit );
    }

    $user_id    = get_current_user_id();
    $saved_pins = class_exists( 'Pinpress_Interactions_Adapter' )
        ? Pinpress_Interactions_Adapter::get_pins_by_user_interaction( $user_id, 'save', 50 )
        : array();

    if ( empty( $saved_pins ) ) {
        return pinpress_get_random_popular_pins( $limit );
    }

    // Get topics from saved pins.
    $saved_topics = array();
    foreach ( array_slice( $saved_pins, 0, 10 ) as $pin_id ) {
        $pin_topics = wp_get_post_terms( $pin_id, 'pinpress_topic', array( 'fields' => 'ids' ) );
        if ( ! is_wp_error( $pin_topics ) ) {
            $saved_topics = array_merge( $saved_topics, $pin_topics );
        }
    }
    $saved_topics = array_unique( $saved_topics );

    if ( empty( $saved_topics ) ) {
        return pinpress_get_random_popular_pins( $limit );
    }

    $picked = get_posts( array(
        'post_type'        => 'post',
        'posts_per_page'   => $limit,
        'post_status'      => 'publish',
        'orderby'          => 'rand',
        'suppress_filters' => false,
        'tax_query'        => array(
            array(
                'taxonomy' => 'pinpress_topic',
                'field'    => 'term_id',
                'terms'    => $saved_topics,
            ),
        ),
        'post__not_in' => $saved_pins,
        'fields'       => 'ids',
    ) );

    return ! empty( $picked ) ? $picked : pinpress_get_random_popular_pins( $limit );
}

/**
 * Fallback: random popular pins.
 */
function pinpress_get_random_popular_pins( int $limit = 10 ): array {
    return get_posts( array(
        'post_type'        => 'post',
        'posts_per_page'   => $limit,
        'post_status'      => 'publish',
        'meta_key'         => '_pinpress_saves',
        'orderby'          => 'rand',
        'fields'           => 'ids',
        'suppress_filters' => false,
    ) );
}

/**
 * Get dashboard data for a user.
 */
function pinpress_get_dashboard_data( int $user_id ): array {
    return array(
        'pins_created'   => (int) count_user_posts( $user_id, 'post' ),
        'saved_count'    => pinpress_get_user_saves_count( $user_id ),
        'liked_count'    => pinpress_get_user_likes_count( $user_id ),
        'follower_count' => pinpress_get_user_followers_count( $user_id ),
        'following_count' => pinpress_get_user_following_count( $user_id ),
        'boards'         => get_terms( array(
            'taxonomy'   => 'pinpress_board',
            'hide_empty' => false,
            'meta_query' => array(
                array( 'key' => '_pinpress_board_owner', 'value' => $user_id ),
            ),
        ) ),
        'recent_pins'    => get_posts( array(
            'post_type'        => 'post',
            'author'           => $user_id,
            'posts_per_page'   => 6,
            'orderby'          => 'date',
            'order'            => 'DESC',
            'suppress_filters' => false,
        ) ),
        'trash_count'    => (int) wp_count_posts( 'post' )->trash,
    );
}

/**
 * Get following feed pin IDs for a user.
 */
function pinpress_get_following_feed( int $user_id ): array {
    $following_ids = array();
    if ( class_exists( 'Pinpress_Relationships_Adapter' ) ) {
        $following_ids = Pinpress_Relationships_Adapter::get_following( $user_id, 1000, 0 );
    }
    return $following_ids;
}

/**
 * Build search query args from filter parameters.
 */
function pinpress_build_search_args( array $params ): array {
    $args = array(
        'post_type'           => 'post',
        'posts_per_page'      => 20,
        'post_status'         => 'publish',
        'ignore_sticky_posts' => true,
        'suppress_filters'    => false,
    );

    // Search term
    if ( ! empty( $params['s'] ) ) {
        /*
         * Through the index when there is one. WordPress search reads
         * post_content, which a pin does not have, and never reads taxonomy
         * terms, so the topics and alt text this site produced were both
         * invisible to its own search box.
         *
         * Falls back to the old behaviour whenever the index has nothing to
         * say, which covers a site not yet backfilled and a query whose
         * every word was too short to index.
         */
        $matches = class_exists( 'Pinpress_Search_Index' )
            ? Pinpress_Search_Index::search( (string) $params['s'] )
            : array();

        if ( array() !== $matches ) {
            $args['post__in'] = $matches;
            $args['orderby']  = 'post__in';
        } else {
            $args['s'] = $params['s'];
        }
    }

    // Date filter
    $date = $params['date'] ?? 'any';
    $date_map = array(
        'day'   => '24 hours ago',
        'week'  => '1 week ago',
        'month' => '1 month ago',
        'year'  => '1 year ago',
    );
    if ( isset( $date_map[ $date ] ) ) {
        $args['date_query'] = array( array( 'after' => $date_map[ $date ] ) );
    }

    // Sort
    $sort = $params['sort'] ?? 'relevant';
    if ( 'newest' === $sort ) {
        $args['orderby'] = 'date';
        $args['order']   = 'DESC';
    } elseif ( 'saves' === $sort ) {
        $args['orderby']  = 'meta_value_num';
        $args['meta_key'] = '_pinpress_saves';
        $args['order']    = 'DESC';
    } elseif ( 'likes' === $sort ) {
        $args['orderby']  = 'meta_value_num';
        $args['meta_key'] = '_pinpress_likes';
        $args['order']    = 'DESC';
    }

    // Content type
    $content = $params['content'] ?? 'all';
    $meta_query = array();
    if ( 'videos' === $content ) {
        $meta_query[] = array( 'key' => '_pinpress_is_video', 'value' => '1' );
    } elseif ( 'images' === $content ) {
        $meta_query[] = array(
            'relation' => 'OR',
            array( 'key' => '_pinpress_is_video', 'compare' => 'NOT EXISTS' ),
            array( 'key' => '_pinpress_is_video', 'value' => '0' ),
        );
    }

    // Skin tone
    $skin_tones = $params['skin_tones'] ?? array();
    if ( ! empty( $skin_tones ) ) {
        $meta_query[] = array( 'key' => '_pinpress_skin_pixels', 'value' => '1' );
        $tone_conds = array( 'relation' => 'OR' );
        foreach ( $skin_tones as $tone ) {
            $tone_conds[] = array( 'key' => '_pinpress_skin_tones', 'value' => 'i:' . absint( $tone ) . ';', 'compare' => 'LIKE' );
        }
        $meta_query[] = $tone_conds;
    }

    if ( ! empty( $meta_query ) ) {
        $args['meta_query'] = $meta_query;
    }

    // Topic filter
    $topic = $params['topic'] ?? 0;
    if ( $topic > 0 ) {
        $args['tax_query'] = array(
            array( 'taxonomy' => 'pinpress_topic', 'field' => 'term_id', 'terms' => $topic ),
        );
    }

    // Author filter
    $author = $params['author'] ?? 0;
    if ( $author > 0 ) {
        $args['author'] = $author;
    }

    return $args;
}

/**
 * Get search result counts by type.
 */
function pinpress_get_search_counts( string $query ): array {
    $pin_query = new WP_Query( array(
        's'         => $query,
        'post_type' => 'post',
        'fields'    => 'ids',
        'posts_per_page' => 1,
    ) );

    $user_query = new WP_User_Query( array(
        'search'         => '*' . $query . '*',
        'search_columns' => array( 'user_login', 'user_nicename', 'display_name' ),
        'count_total'    => true,
        'number'         => 1,
    ) );

    $board_count = get_terms( array(
        'taxonomy'   => 'pinpress_board',
        'search'     => $query,
        'hide_empty' => false,
        'fields'     => 'count',
    ) );

    return array(
        'pins'   => $pin_query->found_posts,
        'users'  => $user_query->get_total(),
        'boards' => is_numeric( $board_count ) ? (int) $board_count : 0,
    );
}

/**
 * Get board collaborator IDs for a user (replaces direct $wpdb in author.php).
 */
function pinpress_get_user_collab_board_ids( int $user_id ): array {
    if ( class_exists( 'Pinpress_Collaborators_Adapter' ) && method_exists( 'Pinpress_Collaborators_Adapter', 'get_user_boards' ) ) {
        return Pinpress_Collaborators_Adapter::get_user_boards( $user_id );
    }

    global $wpdb;
    return $wpdb->get_col( $wpdb->prepare(
        "SELECT term_id FROM %i WHERE meta_key = 'board_collaborators' AND meta_value LIKE %s", $wpdb->termmeta,
        '%"' . absint( $user_id ) . '"%'
    ) );
}

/**
 * Get a page URL by slug (replaces hardcoded home_url('/slug')).
 * Wraps in function_exists to avoid collision with auth-handler.php's version.
 */
if ( ! function_exists( 'pinpress_get_page_url' ) ) {
    function pinpress_get_page_url( string $slug ): string {
        static $cache = array();
        if ( isset( $cache[ $slug ] ) ) {
            return $cache[ $slug ];
        }

        $page = get_page_by_path( $slug );
        $url  = $page ? get_permalink( $page ) : home_url( '/' . $slug );
        $cache[ $slug ] = $url;

        return $url;
    }
}

/**
 * Register the feed query modification hook.
 * Called from the theme to let the plugin handle main query modification.
 */
function pinpress_register_feed_query_hooks(): void {
	add_action( 'pre_get_posts', 'pinpress_modify_main_query' );
}

/**
 * Modify the main query to show pins on the homepage and taxonomy archives.
 *
 * @param WP_Query $query The WordPress query object.
 */
function pinpress_modify_main_query( $query ): void {
	if ( is_admin() || ! $query->is_main_query() ) {
		return;
	}

	// Topic and board taxonomy archives
	if ( $query->is_tax( 'pinpress_topic' ) || $query->is_tax( 'pinpress_board' ) ) {
		$settings = get_option( 'pinpress_settings', array() );
		$per_page = isset( $settings['pins_per_page'] ) ? absint( $settings['pins_per_page'] ) : 20;
		$query->set( 'posts_per_page', $per_page );
		return;
	}

	if ( ! $query->is_home() ) {
		return;
	}

	// Use the feed algorithm if available
	if ( class_exists( 'Pinpress_Feed_Algorithm' ) ) {
		Pinpress_Feed_Algorithm::modify_main_query( $query );
		return;
	}

	// Fallback to chronological order
	$query->set( 'post_type', 'post' );
	$query->set( 'posts_per_page', 20 );
	$query->set( 'orderby', array( 'date' => 'DESC', 'ID' => 'DESC' ) );
	$query->set( 'ignore_sticky_posts', true );
}

/**
 * Get random pins for the 404 page.
 *
 * @param int $limit Number of pins to return.
 * @return array Array of WP_Post objects.
 */
function pinpress_get_random_pins( int $limit = 8 ): array {
	return get_posts( array(
		'post_type'        => 'post',
		'posts_per_page'   => $limit,
		'orderby'          => 'rand',
		'suppress_filters' => false,
	) );
}

/**
 * Get cover pin thumbnail URLs for a taxonomy term (topic or board).
 *
 * @param int    $term_id  The term ID.
 * @param string $taxonomy The taxonomy name.
 * @param int    $limit    Number of cover pins.
 * @return array Array of thumbnail URLs.
 */
function pinpress_get_term_cover_pins( int $term_id, string $taxonomy = 'pinpress_topic', int $limit = 3 ): array {
	$pins = get_posts( array(
		'post_type'        => 'post',
		'posts_per_page'   => $limit,
		'post_status'      => 'publish',
		'orderby'          => 'rand',
		'fields'           => 'ids',
		'suppress_filters' => false,
		'tax_query'        => array(
			array(
				'taxonomy' => $taxonomy,
				'field'    => 'term_id',
				'terms'    => $term_id,
			),
		),
	) );

	$covers = array();
	foreach ( $pins as $pin_id ) {
		$thumb = get_the_post_thumbnail_url( $pin_id, 'medium' );
		if ( $thumb ) {
			$covers[] = $thumb;
		}
	}
	return $covers;
}

/**
 * Get filtered pin count for a taxonomy term (with thumbnail check).
 *
 * @param int    $term_id  The term ID.
 * @param string $taxonomy The taxonomy name.
 * @return int Actual pin count.
 */
function pinpress_get_term_pin_count( int $term_id, string $taxonomy = 'pinpress_topic' ): int {
	$query = new WP_Query( array(
		'post_type'        => 'post',
		'post_status'      => 'publish',
		'posts_per_page'   => 1,
		'fields'           => 'ids',
		'no_found_rows'    => false,
		'suppress_filters' => false,
		'tax_query'        => array(
			array(
				'taxonomy' => $taxonomy,
				'field'    => 'term_id',
				'terms'    => $term_id,
			),
		),
		'meta_query'       => array(
			array(
				'key'     => '_thumbnail_id',
				'compare' => 'EXISTS',
			),
		),
	) );
	return (int) $query->found_posts;
}

/**
 * Get pins for a dashboard tab.
 *
 * @param int    $user_id The user ID.
 * @param string $tab     The tab name (pins, saved, liked, trash).
 * @param int    $limit   Max pins to return.
 * @return array Array of WP_Post objects.
 */
function pinpress_get_dashboard_tab_pins( int $user_id, string $tab, int $limit = 20 ): array {
	switch ( $tab ) {
		case 'pins':
			return get_posts( array(
				'post_type'        => 'post',
				'author'           => $user_id,
				'posts_per_page'   => $limit,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'suppress_filters' => false,
			) );

		case 'saved':
			$saved = class_exists( 'Pinpress_Interactions_Adapter' )
				? Pinpress_Interactions_Adapter::get_pins_by_user_interaction( $user_id, 'save', $limit )
				: array();
			if ( empty( $saved ) ) {
				return array();
			}
			return get_posts( array(
				'post_type'        => 'post',
				'post__in'         => $saved,
				'posts_per_page'   => $limit,
				'orderby'          => 'post__in',
				'suppress_filters' => false,
			) );

		case 'liked':
			$liked = class_exists( 'Pinpress_Interactions_Adapter' )
				? Pinpress_Interactions_Adapter::get_pins_by_user_interaction( $user_id, 'like', $limit )
				: array();
			if ( empty( $liked ) ) {
				return array();
			}
			return get_posts( array(
				'post_type'        => 'post',
				'post__in'         => $liked,
				'posts_per_page'   => $limit,
				'orderby'          => 'post__in',
				'suppress_filters' => false,
			) );

		case 'trash':
			return get_posts( array(
				'post_type'        => 'post',
				'author'           => $user_id,
				'post_status'      => 'trash',
				'posts_per_page'   => $limit,
				'orderby'          => 'modified',
				'order'            => 'DESC',
				'suppress_filters' => false,
			) );

		default:
			return array();
	}
}

/**
 * Get board cover pin thumbnails for dashboard board grid.
 *
 * @param int $board_id The board term ID.
 * @param int $limit    Number of cover pins.
 * @return array Array of thumbnail URLs.
 */
function pinpress_get_board_cover_pins( int $board_id, int $limit = 4 ): array {
	return pinpress_get_term_cover_pins( $board_id, 'pinpress_board', $limit );
}

/**
 * Add core navigation items to the sidebar.
 *
 * Adds the "Following" link for logged-in users.
 *
 * @param array $items Existing nav items.
 * @return array Modified nav items.
 */
function pinpress_core_sidebar_nav_items( array $items ): array {
	if ( ! is_user_logged_in() ) {
		return $items;
	}

	$following_page = get_page_by_path( 'following' );
	if ( ! $following_page || 'publish' !== $following_page->post_status ) {
		return $items;
	}

	// Insert Following at the beginning (before commerce items).
	array_unshift( $items, array(
		'label'     => __( 'Following', 'pingrid-connect' ),
		'url'       => get_permalink( $following_page ),
		'icon'      => '<svg class="w-6 h-6" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5c-1.66 0-3 1.34-3 3s1.34 3 3 3zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5C6.34 5 5 6.34 5 8s1.34 3 3 3zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 3.45V19h6v-2.5c0-2.33-4.67-3.5-7-3.5z"/></svg>',
		'is_active' => is_page( $following_page->ID ),
	) );

	return $items;
}
add_filter( 'pinpress_sidebar_nav_items', 'pinpress_core_sidebar_nav_items', 5 );
