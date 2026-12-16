<?php
/**
 * Pinpress Core Helper Functions
 *
 * Standardized utility functions that ecosystem plugins can use to:
 * - Access user and pin statistics
 * - Check permissions
 * - Work with boards and taxonomies
 * - Perform common operations consistently
 *
 * @package Pinpress_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * =========================
 * SETTINGS FUNCTIONS
 * =========================
 */

/**
 * Helper function to get a Pingrid setting value.
 *
 * Works in both admin and frontend contexts by reading the option directly
 * when the settings class is not loaded.
 *
 * @param string $key     Setting key.
 * @param mixed  $default Optional default value.
 * @return mixed Setting value.
 */
function pinpress_get_setting( string $key, mixed $default = null ): mixed {
	if ( class_exists( 'Pinpress_Settings' ) ) {
		return Pinpress_Settings::get_instance()->get( $key, $default );
	}

	// Fallback: read option directly when settings class is not loaded (frontend/REST).
	static $defaults = [
		'pins_per_page'                 => 20,
		'enable_comments'               => true,
		'enable_likes'                  => true,
		'enable_saves'                  => true,
		'enable_follows'                => true,
		'enable_repins'                 => true,
		'pin_creation_role'             => 'all',
		'require_login_to_view'         => false,
		'max_file_size'                 => 5,
		'allowed_file_types'            => ['jpg', 'jpeg', 'png', 'gif', 'webp'],
		'max_image_width'               => 4096,
		'max_image_height'              => 4096,
		'generate_thumbnails'           => true,
		'grid_column_width'             => 236,
		'grid_gap'                      => 16,
		'show_pin_titles'               => false,
		'show_pin_authors'              => true,
		'lazy_load_images'              => true,
		'feed_type'                     => 'hybrid',
		'moderate_new_pins'             => false,
		'report_threshold'              => 5,
		'auto_hide_reported'            => true,
		'notify_admin_reports'          => true,
		'max_pins_per_day'              => 50,
		'default_board_privacy'         => 'public',
		'allow_private_boards'          => true,
		'show_user_stats'               => true,
		'enable_visual_search'          => false,
		'visual_search_credentials'      => [],
		'visual_search_max_labels'      => 10,
		'visual_search_min_confidence'  => 70,
		'visual_search_rate_limit'      => 10,
		'enable_skin_tone_search'       => true,
	];

	$settings = get_option( 'pinpress_settings', [] );
	return $settings[ $key ] ?? $default ?? $defaults[ $key ] ?? null;
}

/**
 * =========================
 * USER STATISTICS FUNCTIONS
 * =========================
 */

/**
 * Get follower count for a user
 *
 * @param int $user_id User ID
 * @return int Follower count
 */
function pinpress_get_user_followers_count( $user_id ) {
	return Pinpress_Relationships_Adapter::count_followers( (int) $user_id );
}

/**
 * Get following count for a user
 *
 * @param int $user_id User ID
 * @return int Following count
 */
function pinpress_get_user_following_count( $user_id ) {
	return Pinpress_Relationships_Adapter::count_following( (int) $user_id );
}

/**
 * Get total pins created by a user
 *
 * @param int $user_id User ID
 * @return int Total pins count
 */
function pinpress_get_user_pins_count( $user_id ) {
	return count_user_posts( $user_id, 'post' );
}

/**
 * Get total saves received by a user
 *
 * OPTIMIZED: Uses single aggregated query instead of N+1 queries
 *
 * @param int $user_id User ID
 * @return int Total saves count
 */
function pinpress_get_user_saves_count( $user_id ) {
	global $wpdb;

	// Single aggregated query: SUM metadata values for all user pins
	$total_saves = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COALESCE( SUM( CAST( pm.meta_value AS UNSIGNED ) ), 0 )
			FROM %i pm
			INNER JOIN %i p ON pm.post_id = p.ID
			WHERE p.post_author = %d
			AND p.post_type = 'post'
			AND p.post_status = 'publish'
			AND pm.meta_key = %s", $wpdb->postmeta, $wpdb->posts,
			$user_id,
			'_pinpress_saves'
		)
	);

	return intval( $total_saves );
}

/**
 * Get total likes received by a user
 *
 * OPTIMIZED: Uses single aggregated query instead of N+1 queries
 *
 * @param int $user_id User ID
 * @return int Total likes count
 */
function pinpress_get_user_likes_count( $user_id ) {
	global $wpdb;

	// Single aggregated query: SUM metadata values for all user pins
	$total_likes = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COALESCE( SUM( CAST( pm.meta_value AS UNSIGNED ) ), 0 )
			FROM %i pm
			INNER JOIN %i p ON pm.post_id = p.ID
			WHERE p.post_author = %d
			AND p.post_type = 'post'
			AND p.post_status = 'publish'
			AND pm.meta_key = %s", $wpdb->postmeta, $wpdb->posts,
			$user_id,
			'_pinpress_likes'
		)
	);

	return intval( $total_likes );
}

/**
 * Check if a user is following another user
 *
 * @param int $user_id User checking
 * @param int $target_user_id User being checked
 * @return bool True if following, false otherwise
 */
function pinpress_is_user_following( $user_id, $target_user_id ) {
	return Pinpress_Relationships_Adapter::is_following( (int) $user_id, (int) $target_user_id );
}

/**
 * Get user's engagement rate (average engagement per pin)
 *
 * @param int $user_id User ID
 * @return float Engagement rate (0-100)
 */
function pinpress_calculate_user_engagement_rate( $user_id ) {
	$pins_count = pinpress_get_user_pins_count( $user_id );

	if ( $pins_count === 0 ) {
		return 0;
	}

	$total_engagement = pinpress_get_user_likes_count( $user_id ) +
		pinpress_get_user_saves_count( $user_id ) +
		pinpress_get_user_followers_count( $user_id );

	return round( ( $total_engagement / $pins_count ), 2 );
}

/**
 * =========================
 * PIN STATISTICS FUNCTIONS
 * =========================
 */

/**
 * Get view count for a pin
 *
 * @param int    $pin_id Pin ID
 * @param string $period Optional period filter ('all', 'day', 'week', 'month')
 * @return int View count
 */
function pinpress_get_pin_views( $pin_id, $period = 'all' ) {
	return Pinpress_Stats_Updater::get_pin_stat( (int) $pin_id, 'view' );
}

/**
 * Get save count for a pin
 *
 * @param int $pin_id Pin ID
 * @return int Save count
 */
function pinpress_get_pin_saves( $pin_id ) {
	return Pinpress_Stats_Updater::get_pin_stat( (int) $pin_id, 'save' );
}

/**
 * Get like count for a pin
 *
 * @param int $pin_id Pin ID
 * @return int Like count
 */
function pinpress_get_pin_likes( $pin_id ) {
	return Pinpress_Stats_Updater::get_pin_stat( (int) $pin_id, 'like' );
}

/**
 * Get share count for a pin
 *
 * @param int $pin_id Pin ID
 * @return int Share count
 */
function pinpress_get_pin_shares( $pin_id ) {
	return Pinpress_Stats_Updater::get_pin_stat( (int) $pin_id, 'share' );
}

/**
 * Get comment count for a pin
 *
 * @param int $pin_id Pin ID
 * @return int Comment count
 */
function pinpress_get_pin_comments_count( $pin_id ) {
	return wp_count_comments( $pin_id )->approved;
}

/**
 * Check if a user has liked a pin
 *
 * @param int $pin_id Pin ID
 * @param int $user_id User ID
 * @return bool True if liked, false otherwise
 */
function pinpress_has_user_liked( $pin_id, $user_id ) {
	return Pinpress_Interactions_Adapter::has_interaction( (int) $user_id, (int) $pin_id, 'like' );
}

/**
 * Check if a user has saved a pin
 *
 * @param int $pin_id Pin ID
 * @param int $user_id User ID
 * @return bool True if saved, false otherwise
 */
function pinpress_has_user_saved( $pin_id, $user_id ) {
	return Pinpress_Interactions_Adapter::has_interaction( (int) $user_id, (int) $pin_id, 'save' );
}

/**
 * Calculate engagement rate for a pin
 *
 * @param int $pin_id Pin ID
 * @return float Engagement rate (0-100)
 */
function pinpress_calculate_engagement_rate( $pin_id ) {
	$views = pinpress_get_pin_views( $pin_id );

	if ( $views === 0 ) {
		return 0;
	}

	$total_engagement = pinpress_get_pin_likes( $pin_id ) +
		pinpress_get_pin_saves( $pin_id ) +
		pinpress_get_pin_shares( $pin_id ) +
		pinpress_get_pin_comments_count( $pin_id );

	return round( ( $total_engagement / $views ) * 100, 2 );
}

/**
 * Get trending score for a pin
 *
 * @param int $pin_id Pin ID
 * @return float Trending score
 */
function pinpress_get_pin_trending_score( $pin_id ) {
	$score = get_post_meta( $pin_id, '_pinpress_trending_score', true );
	return ! empty( $score ) ? floatval( $score ) : 0;
}

/**
 * Check if a pin is currently trending
 *
 * @param int $pin_id Pin ID
 * @return bool True if trending, false otherwise
 */
function pinpress_is_pin_trending( $pin_id ) {
	$trending_pins = get_transient( 'pinpress_trending_pins_10' );
	return ! empty( $trending_pins ) && in_array( $pin_id, $trending_pins, true );
}

/**
 * =========================
 * BOARD/TAXONOMY FUNCTIONS
 * =========================
 */

/**
 * Get board owner user ID
 *
 * @param int $board_id Board term ID
 * @return int User ID of board owner
 */
function pinpress_get_board_owner( $board_id ) {
	$owner = get_term_meta( $board_id, '_pinpress_owner_id', true );
	return ! empty( $owner ) ? absint( $owner ) : 0;
}

/**
 * Check if a board is private
 *
 * @param int $board_id Board term ID
 * @return bool True if private, false otherwise
 */
function pinpress_is_board_private( $board_id ) {
	$privacy = get_term_meta( $board_id, '_pinpress_privacy', true );
	return 'private' === $privacy;
}

/**
 * Check if a user can access a board
 *
 * @param int $user_id User ID
 * @param int $board_id Board term ID
 * @return bool True if user can access, false otherwise
 */
function pinpress_can_user_access_board( $user_id, $board_id ) {
	$owner = pinpress_get_board_owner( $board_id );
	$is_private = pinpress_is_board_private( $board_id );

	// Public boards accessible to everyone
	if ( ! $is_private ) {
		return true;
	}

	// Admins always have access
	if ( $user_id && user_can( $user_id, 'manage_options' ) ) {
		return true;
	}

	// Owner always has access
	if ( (int) $user_id === (int) $owner ) {
		return true;
	}

	// Check collaborator status for private boards
	if ( $user_id && class_exists( 'Pinpress_Collaborators_Adapter' ) ) {
		return Pinpress_Collaborators_Adapter::is_collaborator( $board_id, $user_id, true );
	}

	return false;
}

/**
 * Monotonic version stamp for the board-privacy caches.
 *
 * The restricted-board lists are cached per viewer in the object cache. With a
 * persistent object cache that 5-minute TTL is long enough for a board turned
 * private (or a collaborator removed) to keep leaking its pins until it expires.
 * Folding this version into the cache key lets a privacy change invalidate every
 * viewer's cached list at once by bumping the stamp.
 *
 * @return int Current version stamp.
 */
function pinpress_boards_privacy_version() {
	return (int) get_option( 'pinpress_boards_privacy_version', 1 );
}

/**
 * Invalidate every cached restricted-board list.
 *
 * Called whenever something that changes board visibility happens: a board's
 * privacy or owner meta changes, a section is added or removed, a collaborator
 * is added or removed, or a board term is deleted.
 */
function pinpress_bump_boards_privacy_version() {
	update_option( 'pinpress_boards_privacy_version', pinpress_boards_privacy_version() + 1, false );
}

/**
 * Expand a set of board term IDs to include their section (child) term IDs.
 *
 * Sections are child terms of a board in the `pinpress_board` taxonomy, and a
 * pin placed in a section carries only the section's term ID, not the parent
 * board's. A private board's sections do not carry their own privacy meta, so
 * without this expansion a pin in a private board's section would slip past the
 * restricted-board filter. Descendants are resolved recursively.
 *
 * @param array $board_ids Board term IDs.
 * @return array Board term IDs plus all their descendant section term IDs.
 */
function pinpress_expand_boards_with_sections( $board_ids ) {
	$board_ids = array_map( 'intval', (array) $board_ids );
	if ( empty( $board_ids ) ) {
		return $board_ids;
	}

	$expanded = $board_ids;
	foreach ( $board_ids as $board_id ) {
		$children = get_term_children( $board_id, 'pinpress_board' );
		if ( ! is_wp_error( $children ) && ! empty( $children ) ) {
			$expanded = array_merge( $expanded, array_map( 'intval', $children ) );
		}
	}

	return array_values( array_unique( $expanded ) );
}

/**
 * Get private board IDs the user CANNOT access.
 *
 * Returns an array of board term IDs - including the sections (child terms) of
 * each private board - that are private and not accessible to the given user.
 * Uses object cache with 5-minute TTL, keyed by a privacy version stamp so a
 * visibility change invalidates every viewer's list at once.
 *
 * @param int $user_id User ID (0 for logged-out users).
 * @return array Array of restricted board term IDs.
 */
function pinpress_get_restricted_board_ids( $user_id = 0 ) {
	$user_id   = absint( $user_id );
	$cache_key = 'pinpress_restricted_boards_' . $user_id . '_v' . pinpress_boards_privacy_version();

	$cached = wp_cache_get( $cache_key, 'pinpress' );
	if ( false !== $cached ) {
		return $cached;
	}

	// Admins see everything
	if ( $user_id && user_can( $user_id, 'manage_options' ) ) {
		wp_cache_set( $cache_key, array(), 'pinpress', 5 * MINUTE_IN_SECONDS );
		return array();
	}

	// Get all private boards
	$private_boards = get_terms( array(
		'taxonomy'   => 'pinpress_board',
		'hide_empty' => false,
		'fields'     => 'ids',
		'meta_query' => array(
			array(
				'key'   => '_pinpress_privacy',
				'value' => 'private',
			),
		),
	) );

	if ( is_wp_error( $private_boards ) || empty( $private_boards ) ) {
		wp_cache_set( $cache_key, array(), 'pinpress', 5 * MINUTE_IN_SECONDS );
		return array();
	}

	$private_boards = array_map( 'intval', $private_boards );

	// Logged-out users are restricted from all private boards (and their sections).
	if ( ! $user_id ) {
		$private_boards = pinpress_expand_boards_with_sections( $private_boards );
		wp_cache_set( $cache_key, $private_boards, 'pinpress', 5 * MINUTE_IN_SECONDS );
		return $private_boards;
	}

	// For logged-in users, exclude boards they own or collaborate on
	$restricted = array();

	// Get boards this user collaborates on (accepted only)
	$collaborative_boards = array();
	if ( class_exists( 'Pinpress_Collaborators_Adapter' ) ) {
		$collaborative_boards = Pinpress_Collaborators_Adapter::get_user_collaborative_boards( $user_id, 'accepted' );
	}

	foreach ( $private_boards as $board_id ) {
		$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );

		// User owns this board - not restricted
		if ( $owner_id === $user_id ) {
			continue;
		}

		// User is a collaborator - not restricted
		if ( in_array( $board_id, $collaborative_boards, true ) ) {
			continue;
		}

		$restricted[] = $board_id;
	}

	// Include the sections (child terms) of every restricted board.
	$restricted = pinpress_expand_boards_with_sections( $restricted );

	wp_cache_set( $cache_key, $restricted, 'pinpress', 5 * MINUTE_IN_SECONDS );

	return $restricted;
}

/**
 * Invalidate the board-privacy caches when board visibility changes.
 *
 * Bumps the version stamp folded into every restricted-board cache key so a
 * board turned private, a removed collaborator, or an added/removed section
 * stops showing at once instead of lingering for the cache TTL.
 */
function pinpress_watch_board_privacy_meta( $meta_id, $object_id, $meta_key ) {
	if ( '_pinpress_privacy' === $meta_key || '_pinpress_owner_id' === $meta_key ) {
		pinpress_bump_boards_privacy_version();
	}
}
add_action( 'added_term_meta', 'pinpress_watch_board_privacy_meta', 10, 3 );
add_action( 'updated_term_meta', 'pinpress_watch_board_privacy_meta', 10, 3 );
add_action( 'deleted_term_meta', 'pinpress_watch_board_privacy_meta', 10, 3 );
add_action( 'delete_pinpress_board', 'pinpress_bump_boards_privacy_version' );
add_action( 'pinpress_section_created', 'pinpress_bump_boards_privacy_version' );
add_action( 'pinpress_section_deleted', 'pinpress_bump_boards_privacy_version' );
add_action( 'pinpress_collaborator_removed', 'pinpress_bump_boards_privacy_version' );
add_action( 'pinpress_collaboration_accepted', 'pinpress_bump_boards_privacy_version' );

/**
 * Get pins in a board
 *
 * @param int $board_id Board term ID
 * @param int $limit Optional limit (default: -1 for all)
 * @return array Array of WP_Post objects
 */
function pinpress_get_board_pins( $board_id, $limit = -1 ) {
	$args = array(
		'post_type'      => 'post',
		'post_status'    => 'publish',
		'posts_per_page' => $limit,
		'tax_query'      => array(
			array(
				'taxonomy' => 'pinpress_board',
				'field'    => 'term_id',
				'terms'    => $board_id,
			),
		),
	);

	return get_posts( $args );
}

/**
 * Get pin count in a board
 *
 * @param int $board_id Board term ID
 * @return int Pin count
 */
function pinpress_get_board_pin_count( $board_id ) {
	$term = get_term( $board_id, 'pinpress_board' );
	return ! empty( $term ) ? $term->count : 0;
}

/**
 * =========================
 * PERMISSION FUNCTIONS
 * =========================
 */

/**
 * Check if user can create pins based on the role-based setting.
 *
 * @param int $user_id User ID
 * @return bool True if can create, false otherwise
 */
function pinpress_can_user_create_pin( $user_id ) {
	if ( ! is_user_logged_in() || (int) $user_id <= 0 ) {
		return false;
	}

	$required_role = pinpress_get_setting( 'pin_creation_role', 'all' );
	$role_map = array(
		'all'           => 'read',
		'contributor'   => 'edit_posts',
		'author'        => 'publish_posts',
		'editor'        => 'edit_others_posts',
		'administrator' => 'manage_options',
	);
	$required_cap = $role_map[ $required_role ] ?? 'read';

	$can_create = user_can( $user_id, $required_cap );

	return apply_filters( 'pinpress_user_can_create_pin', $can_create, $user_id );
}

/**
 * Check if the current user can create a pin.
 *
 * Convenience wrapper for use in theme templates via function_exists() guard.
 *
 * @return bool True if the current user can create pins.
 */
function pinpress_user_can_create_pin(): bool {
	if ( ! is_user_logged_in() ) {
		return false;
	}
	return pinpress_can_user_create_pin( get_current_user_id() );
}

/**
 * Check if user can edit a pin
 *
 * @param int $user_id User ID
 * @param int $pin_id Pin ID
 * @return bool True if can edit, false otherwise
 */
function pinpress_can_user_edit_pin( $user_id, $pin_id ) {
	$post = get_post( $pin_id );

	if ( ! $post || 'post' !== $post->post_type ) {
		return false;
	}

	$can_edit = (int) $post->post_author === (int) $user_id || current_user_can( 'edit_others_posts' );

	return apply_filters( 'pinpress_user_can_edit_pin', $can_edit, $user_id, $pin_id );
}

/**
 * Check if user can delete a pin
 *
 * @param int $user_id User ID
 * @param int $pin_id Pin ID
 * @return bool True if can delete, false otherwise
 */
function pinpress_can_user_delete_pin( $user_id, $pin_id ) {
	$post = get_post( $pin_id );

	if ( ! $post || 'post' !== $post->post_type ) {
		return false;
	}

	$can_delete = (int) $post->post_author === (int) $user_id || current_user_can( 'delete_others_posts' );

	return apply_filters( 'pinpress_user_can_delete_pin', $can_delete, $user_id, $pin_id );
}

/**
 * Check if user can moderate content
 *
 * @param int $user_id User ID
 * @return bool True if can moderate, false otherwise
 */
function pinpress_can_user_moderate( $user_id ) {
	$user = get_userdata( $user_id );
	return ! empty( $user ) && ( user_can( $user, 'moderate_comments' ) || user_can( $user, 'manage_options' ) );
}

/**
 * Generic permission check with filters
 *
 * @param string $action Action to check ('create_pin', 'edit_pin', 'delete_pin', etc.)
 * @param int    $user_id User ID
 * @param int    $object_id Optional object ID for context-specific checks
 * @return bool True if allowed, false otherwise
 */
function pinpress_user_can_perform_action( $action, $user_id, $object_id = null ) {
	// Default: only logged-in users can perform actions
	$can_perform = is_user_logged_in() && (int) $user_id > 0;

	return apply_filters( "pinpress_user_can_{$action}", $can_perform, $user_id, $object_id );
}

/**
 * =========================
 * PIN MEDIA FUNCTIONS
 * =========================
 */

/**
 * Check if a pin is a video pin
 *
 * @param int $pin_id Pin ID
 * @return bool True if video pin, false otherwise
 */
function pinpress_is_video_pin( $pin_id ) {
	return get_post_meta( $pin_id, '_pinpress_media_type', true ) === 'video';
}

/**
 * Get video URL for a video pin
 *
 * @param int $pin_id Pin ID
 * @return string Video URL or empty string
 */
function pinpress_get_video_url( $pin_id ) {
	if ( ! pinpress_is_video_pin( $pin_id ) ) {
		return '';
	}

	$video_id = get_post_meta( $pin_id, '_pinpress_video_id', true );
	return ! empty( $video_id ) ? wp_get_attachment_url( $video_id ) : '';
}

/**
 * Get the ordered slide attachment IDs for a carousel (multi-image) pin.
 *
 * The list is stored cover-first (the featured image is slide one). A pin is
 * only a carousel when it has at least two slides; anything less returns an
 * empty array so callers can render a normal single image.
 *
 * @param int $pin_id Pin ID.
 * @return int[] Attachment IDs, or empty array when not a carousel.
 */
function pinpress_get_carousel_images( $pin_id ) {
	if ( pinpress_is_video_pin( $pin_id ) ) {
		return array();
	}

	$raw = get_post_meta( $pin_id, '_pinpress_carousel_images', true );
	if ( empty( $raw ) ) {
		return array();
	}

	$ids = array_values( array_filter( array_map( 'absint', explode( ',', (string) $raw ) ) ) );

	return count( $ids ) >= 2 ? $ids : array();
}

/**
 * Whether a pin is a carousel (has two or more image slides).
 *
 * @param int $pin_id Pin ID.
 * @return bool
 */
function pinpress_is_carousel_pin( $pin_id ) {
	return count( pinpress_get_carousel_images( $pin_id ) ) >= 2;
}

/**
 * Get pin thumbnail/featured image URL
 *
 * @param int    $pin_id Pin ID
 * @param string $size Optional image size ('thumbnail', 'medium', 'large', 'full')
 * @return string Image URL or empty string
 */
function pinpress_get_pin_image_url( $pin_id, $size = 'full' ) {
	$image_id = get_post_thumbnail_id( $pin_id );

	if ( empty( $image_id ) ) {
		return '';
	}

	return wp_get_attachment_image_url( $image_id, $size );
}

/**
 * =========================
 * MODERATION FUNCTIONS
 * =========================
 */

/**
 * Get moderation status for a pin
 *
 * @param int $pin_id Pin ID
 * @return string Moderation status ('approved', 'pending', 'rejected', 'hidden')
 */
function pinpress_get_pin_moderation_status( $pin_id ) {
	$status = get_post_meta( $pin_id, '_pinpress_moderation_status', true );
	return ! empty( $status ) ? $status : 'approved';
}

/**
 * Set moderation status for a pin
 *
 * @param int    $pin_id Pin ID
 * @param string $status Status to set ('approved', 'pending', 'rejected', 'hidden')
 * @return bool Success or failure
 */
function pinpress_set_pin_moderation_status( $pin_id, $status ) {
	$allowed_statuses = array( 'approved', 'pending', 'rejected', 'hidden' );

	if ( ! in_array( $status, $allowed_statuses, true ) ) {
		return false;
	}

	return update_post_meta( $pin_id, '_pinpress_moderation_status', $status );
}

/**
 * Get report count for a pin
 *
 * @param int $pin_id Pin ID
 * @return int Report count
 */
function pinpress_get_pin_report_count( $pin_id ) {
	$count = get_post_meta( $pin_id, '_pinpress_report_count', true );
	return ! empty( $count ) ? intval( $count ) : 0;
}

/**
 * Get reports for a pin using new adapter
 *
 * @param int $pin_id The pin ID.
 * @return array Array of report objects
 */
function pinpress_get_pin_reports( $pin_id ) {
	return Pinpress_Reports_Adapter::get_pin_reports( (int) $pin_id );
}

/**
 * Get report count for a pin using new adapter
 *
 * @param int $pin_id The pin ID.
 * @return int
 */
function pinpress_get_report_count( $pin_id ) {
	return Pinpress_Reports_Adapter::count_pin_reports( (int) $pin_id );
}

/**
 * Clear reports for a pin (admin action) using new adapter
 *
 * @param int $pin_id The pin ID.
 * @return bool
 */
function pinpress_clear_pin_reports( $pin_id ) {
	return Pinpress_Reports_Adapter::delete_pin_reports( (int) $pin_id );
}

/**
 * =========================
 * UTILITY FUNCTIONS
 * =========================
 */

/**
 * Format a large number as human-readable (e.g., 1000 -> 1K, 1000000 -> 1M)
 *
 * @param int $number Number to format
 * @return string Formatted number
 */
function pinpress_format_number( $number ) {
	$number = (int) $number;

	if ( $number >= 1000000 ) {
		return round( $number / 1000000, 1 ) . 'M';
	}

	if ( $number >= 1000 ) {
		return round( $number / 1000, 1 ) . 'K';
	}

	return (string) $number;
}

/**
 * Increment a post meta counter
 *
 * @param int    $post_id Post ID
 * @param string $meta_key Meta key to increment
 * @param int    $increment Amount to increment (default: 1)
 * @return int New value
 */
function pinpress_increment_post_meta( $post_id, $meta_key, $increment = 1 ) {
	$current = get_post_meta( $post_id, $meta_key, true );
	$new_value = ! empty( $current ) ? intval( $current ) + $increment : $increment;
	update_post_meta( $post_id, $meta_key, $new_value );
	return $new_value;
}

/**
 * Decrement a post meta counter
 *
 * @param int    $post_id Post ID
 * @param string $meta_key Meta key to decrement
 * @param int    $decrement Amount to decrement (default: 1)
 * @return int New value (minimum 0)
 */
function pinpress_decrement_post_meta( $post_id, $meta_key, $decrement = 1 ) {
	$current = get_post_meta( $post_id, $meta_key, true );
	$new_value = max( 0, ! empty( $current ) ? intval( $current ) - $decrement : 0 );
	update_post_meta( $post_id, $meta_key, $new_value );
	return $new_value;
}

/**
 * Log an activity event for debugging/analytics
 *
 * @param string $action Action being performed
 * @param int    $user_id User ID (optional)
 * @param int    $object_id Object ID (optional - pin ID, user ID, etc.)
 * @param array  $data Additional data (optional)
 * @return void
 */
function pinpress_log_activity( $action, $user_id = 0, $object_id = 0, $data = array() ) {
	$log_data = array(
		'action'     => $action,
		'user_id'    => $user_id,
		'object_id'  => $object_id,
		'timestamp'  => current_time( 'mysql' ),
		'data'       => $data,
	);

	// Allow plugins to capture/process activity logs
	do_action( 'pinpress_activity_logged', $log_data );

	// Optionally log to error log for debugging
	if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( 'Pinpress Activity: ' . wp_json_encode( $log_data ) ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate: every one of these sits behind a WP_DEBUG guard and is the only way to report a failure that has no user-facing surface
	}
}

/**
 * =========================
 * RATE LIMITING FUNCTIONS
 * =========================
 */

/**
 * Check if user is within rate limit for an action
 *
 * Uses transients to track action count per user per time period
 *
 * @param int    $user_id User ID
 * @param string $action Action type (create_pin, like_pin, comment, etc.)
 * @param int    $limit Maximum allowed actions per period
 * @param int    $period Time period in seconds (default: 1 hour)
 * @return bool True if within limit, false if exceeded
 */
function pinpress_check_rate_limit( $user_id, $action, $limit = 5, $period = HOUR_IN_SECONDS ) {
	$transient_key = 'pinpress_rate_limit_' . $user_id . '_' . $action;

	// Get current count from transient
	$count = get_transient( $transient_key );

	// If no transient exists yet, start at 0
	if ( false === $count ) {
		$count = 0;
	}

	// Check if limit exceeded
	if ( $count >= $limit ) {
		return false; // Rate limit exceeded
	}

	// Increment count
	$count++;

	// Update transient (expires after time period)
	set_transient( $transient_key, $count, $period );

	return true; // Within rate limit
}

/**
 * Get remaining actions allowed for user within rate limit
 *
 * @param int    $user_id User ID
 * @param string $action Action type
 * @param int    $limit Maximum allowed actions per period
 * @param int    $period Time period in seconds
 * @return int Number of remaining actions allowed
 */
function pinpress_get_rate_limit_remaining( $user_id, $action, $limit = 5, $period = HOUR_IN_SECONDS ) {
	$transient_key = 'pinpress_rate_limit_' . $user_id . '_' . $action;
	$count = get_transient( $transient_key );

	if ( false === $count ) {
		return $limit;
	}

	return max( 0, $limit - $count );
}

/**
 * =========================
 * BOARD PRIVACY CACHE
 * =========================
 */

/**
 * Invalidate the restricted boards cache for affected users.
 *
 * Called when board privacy changes or collaborator status changes.
 *
 * @param int $board_id Board term ID.
 */
function pinpress_invalidate_restricted_boards_cache( $board_id ) {
	// Clear cache for board owner
	$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
	if ( $owner_id ) {
		wp_cache_delete( 'pinpress_restricted_boards_' . $owner_id, 'pinpress' );
	}

	// Clear cache for all collaborators on this board
	if ( class_exists( 'Pinpress_Collaborators_Adapter' ) ) {
		$collaborators = Pinpress_Collaborators_Adapter::get_board_collaborators( $board_id );
		foreach ( $collaborators as $collab ) {
			wp_cache_delete( 'pinpress_restricted_boards_' . $collab->user_id, 'pinpress' );
		}
	}

	// Clear cache for logged-out users
	wp_cache_delete( 'pinpress_restricted_boards_0', 'pinpress' );
}

/**
 * Invalidate restricted boards cache when a collaborator is added.
 *
 * @param int    $board_id The board ID.
 * @param int    $user_id  The invited user ID.
 */
function pinpress_on_collaborator_invited( $board_id, $user_id ) {
	wp_cache_delete( 'pinpress_restricted_boards_' . $user_id, 'pinpress' );
}
add_action( 'pinpress_collaborator_invited', 'pinpress_on_collaborator_invited', 10, 2 );

/**
 * Invalidate restricted boards cache when a collaborator is removed.
 *
 * @param int $board_id The board ID.
 * @param int $user_id  The removed user ID.
 */
function pinpress_on_collaborator_removed( $board_id, $user_id ) {
	wp_cache_delete( 'pinpress_restricted_boards_' . $user_id, 'pinpress' );
}
add_action( 'pinpress_collaborator_removed', 'pinpress_on_collaborator_removed', 10, 2 );

/**
 * Invalidate restricted boards cache when a collaboration is accepted.
 *
 * @param int $board_id The board ID.
 * @param int $user_id  The user ID.
 */
function pinpress_on_collaboration_accepted( $board_id, $user_id ) {
	wp_cache_delete( 'pinpress_restricted_boards_' . $user_id, 'pinpress' );
}
add_action( 'pinpress_collaboration_accepted', 'pinpress_on_collaboration_accepted', 10, 2 );

/* =========================================================================
   USER PRIVACY HELPERS
   ========================================================================= */

/**
 * Check if a viewer can see a specific type of user data.
 *
 * Centralized privacy check — use this everywhere instead of checking
 * meta directly, so privacy logic is consistent across the entire codebase.
 *
 * @param int    $viewer_id  The user viewing the data (0 for logged-out).
 * @param int    $user_id    The user whose data is being viewed.
 * @param string $data_type  What data: 'profile', 'saved_pins', 'liked_pins', 'followers', 'following'.
 * @return bool True if the viewer can see this data.
 */
function pinpress_can_view_user_data( int $viewer_id, int $user_id, string $data_type = 'profile' ): bool {
	// Users can always see their own data.
	if ( $viewer_id === $user_id && $viewer_id > 0 ) {
		return true;
	}

	// Admins can always see everything.
	if ( $viewer_id > 0 && user_can( $viewer_id, 'manage_options' ) ) {
		return true;
	}

	/*
	 * Each preference is stored as an explicit '1' or '0'. Only an explicit
	 * '0' hides the data; a value that was never set (empty string) keeps the
	 * default, which is visible. This is deliberately strict: the old "empty
	 * string counts as visible" test let a setting the member had switched off
	 * - which update_user_meta() stores as an empty string - still read as
	 * visible and leak.
	 */
	switch ( $data_type ) {
		case 'profile':
			return '0' !== (string) get_user_meta( $user_id, '_pinpress_profile_public', true );

		case 'saved_pins':
			return '0' !== (string) get_user_meta( $user_id, '_pinpress_show_saved_pins', true );

		case 'liked_pins':
			return '0' !== (string) get_user_meta( $user_id, '_pinpress_show_liked_pins', true );

		case 'followers':
			return '0' !== (string) get_user_meta( $user_id, '_pinpress_show_followers', true );

		case 'following':
			return '0' !== (string) get_user_meta( $user_id, '_pinpress_show_following', true );

		default:
			return true;
	}
}

/**
 * Check if a user's profile is public.
 *
 * @param int $user_id The user ID.
 * @return bool True if public.
 */
function pinpress_is_profile_public( int $user_id ): bool {
	return pinpress_can_view_user_data( 0, $user_id, 'profile' );
}

/**
 * Filter an array of user IDs to only include users with public profiles.
 *
 * @param array $user_ids Array of user IDs.
 * @return array Filtered array with only public profile users.
 */
function pinpress_filter_public_users( array $user_ids ): array {
	return array_filter( $user_ids, function( $uid ) {
		return pinpress_is_profile_public( (int) $uid );
	} );
}

/**
 * Filter a WP_User_Query result or array of WP_User objects to only public profiles.
 *
 * @param array $users Array of WP_User objects or user data arrays.
 * @return array Filtered array.
 */
function pinpress_filter_public_user_objects( array $users ): array {
	return array_filter( $users, function( $user ) {
		$user_id = is_object( $user ) ? (int) $user->ID : (int) ( $user['id'] ?? $user['ID'] ?? 0 );
		return $user_id > 0 && pinpress_is_profile_public( $user_id );
	} );
}

/**
 * Stop an AJAX request unless the member may create a pin right now.
 *
 * Bundles the three checks that every pin-creating endpoint needs: the role
 * the site requires, the daily cap, and being signed in at all. Sends a JSON
 * error and exits when any of them fails.
 *
 * @since 2.0.0
 *
 * @param bool $count_against_limit Whether to consume a slot in the daily cap.
 * @return void
 */
function pinpress_require_pin_creation_rights( bool $count_against_limit = true ): void {
	if ( ! is_user_logged_in() ) {
		wp_send_json_error( array( 'message' => __( 'You must be logged in to create pins.', 'pingrid-connect' ) ), 403 );
	}

	$role_map = array(
		'all'           => 'read',
		'contributor'   => 'edit_posts',
		'author'        => 'publish_posts',
		'editor'        => 'edit_others_posts',
		'administrator' => 'manage_options',
	);

	$required_role = pinpress_get_setting( 'pin_creation_role', 'all' );
	$required_cap  = $role_map[ $required_role ] ?? 'read';

	if ( ! current_user_can( $required_cap ) ) {
		wp_send_json_error( array( 'message' => __( 'You do not have permission to create pins.', 'pingrid-connect' ) ), 403 );
	}

	if ( ! $count_against_limit ) {
		return;
	}

	$max_daily = (int) pinpress_get_setting( 'max_pins_per_day', 50 );

	if ( $max_daily > 0 && ! pinpress_check_rate_limit( get_current_user_id(), 'create_pin', $max_daily, DAY_IN_SECONDS ) ) {
		wp_send_json_error(
			array(
				'message' => sprintf(
					/* translators: %d: maximum pins per day. */
					__( 'You have reached the daily limit of %d pins.', 'pingrid-connect' ),
					$max_daily
				),
			),
			429
		);
	}
}

/**
 * Boards owned by a member.
 *
 * The board list was previously built inline inside the AJAX handler, which
 * left templates with no way to ask the same question.
 *
 * @since 2.0.0
 *
 * @param int $user_id User ID. Defaults to the current member.
 * @param int $limit   Maximum boards to return.
 * @return WP_Term[] Board terms, empty when the member owns none.
 */
function pinpress_get_user_boards( int $user_id = 0, int $limit = 100 ): array {
	$user_id = $user_id > 0 ? $user_id : get_current_user_id();

	if ( $user_id < 1 ) {
		return array();
	}

	$boards = get_terms(
		array(
			'taxonomy'   => 'pinpress_board',
			'hide_empty' => false,
			'number'     => max( 1, $limit ),
			'orderby'    => 'name',
			'order'      => 'ASC',
			'meta_query' => array(
				array(
					'key'   => '_pinpress_owner_id',
					'value' => $user_id,
				),
			),
		)
	);

	if ( is_wp_error( $boards ) || ! is_array( $boards ) ) {
		return array();
	}

	return $boards;
}
