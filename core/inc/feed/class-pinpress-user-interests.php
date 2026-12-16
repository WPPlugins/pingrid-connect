<?php
/**
 * User Interests Tracker
 *
 * Tracks and manages user affinity scores for topics, boards, and users.
 * Used by the feed algorithm for content personalization.
 *
 * @package Pingrid_Core
 * @since 2.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Pinpress_User_Interests
 *
 * Handles tracking and retrieval of user interest data.
 */
class Pinpress_User_Interests {

	/**
	 * Affinity boosts for different actions.
	 *
	 * @var array
	 */
	private static $affinity_boosts = array(
		'save'         => 5,
		'repin'        => 4,
		'comment'      => 4,
		'like'         => 3,
		'share'        => 3,
		'view'         => 1,
		'follow_board' => 10,
		'follow_user'  => 8,
	);

	/**
	 * Decay factor for existing affinity (applied before adding new).
	 * Value of 0.95 means 5% decay per interaction.
	 *
	 * @var float
	 */
	private static $decay_factor = 0.95;

	/**
	 * Cache TTL in seconds (15 minutes).
	 *
	 * @var int
	 */
	private static $cache_ttl = 15 * MINUTE_IN_SECONDS;

	/**
	 * Record an interest signal from user action.
	 *
	 * @param int    $user_id     The user ID.
	 * @param string $action_type The action type (save, like, repin, view, follow_board, follow_user).
	 * @param int    $object_id   The object ID (pin_id, board_id, or user_id depending on action).
	 */
	public static function record_interest( $user_id, $action_type, $object_id ) {
		$user_id   = absint( $user_id );
		$object_id = absint( $object_id );

		if ( ! $user_id || ! $object_id ) {
			return;
		}

		// Determine what interests to update based on action
		switch ( $action_type ) {
			case 'save':
			case 'like':
			case 'repin':
			case 'view':
			case 'comment':
			case 'share':
				// For pin interactions, update interests for the pin's topics and boards
				self::record_pin_interest( $user_id, $action_type, $object_id );
				break;

			case 'follow_board':
				// Direct board interest
				self::update_affinity( $user_id, 'board', $object_id, $action_type );
				break;

			case 'follow_user':
				// Direct user interest
				self::update_affinity( $user_id, 'user', $object_id, $action_type );
				break;
		}

		// Invalidate user's interest cache
		self::invalidate_cache( $user_id );
	}

	/**
	 * Seed an interest for onboarding (explicit user selection).
	 *
	 * Inserts directly with the given score. Skips if a record already exists
	 * to avoid overwriting learned affinities.
	 *
	 * @param int    $user_id     The user ID.
	 * @param string $object_type The object type (topic, board, user).
	 * @param int    $object_id   The object ID.
	 * @param float  $score       The affinity score to seed (default 10.0).
	 */
	public static function seed_interest( $user_id, $object_type, $object_id, $score = 10.0 ) {
		global $wpdb;

		$user_id   = absint( $user_id );
		$object_id = absint( $object_id );

		if ( ! $user_id || ! $object_id ) {
			return;
		}

		$table_name = $wpdb->prefix . 'pinpress_user_interests';
		$now        = current_time( 'mysql' );

		// Skip if record already exists (don't overwrite learned affinities)
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i
				WHERE user_id = %d AND object_type = %s AND object_id = %d", $table_name,
				$user_id,
				$object_type,
				$object_id
			)
		);

		if ( $existing ) {
			return;
		}

		$wpdb->insert(
			$table_name,
			array(
				'user_id'           => $user_id,
				'object_type'       => $object_type,
				'object_id'         => $object_id,
				'affinity_score'    => (float) $score,
				'interaction_count' => 1,
				'last_interaction'  => $now,
				'created_at'        => $now,
			),
			array( '%d', '%s', '%d', '%f', '%d', '%s', '%s' )
		);

		self::invalidate_cache( $user_id );
	}

	/**
	 * Record interests from a pin interaction.
	 *
	 * @param int    $user_id     The user ID.
	 * @param string $action_type The action type.
	 * @param int    $pin_id      The pin ID.
	 */
	private static function record_pin_interest( $user_id, $action_type, $pin_id ) {
		// Get pin's topics
		$topics = wp_get_post_terms( $pin_id, 'pinpress_topic', array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $topics ) && ! empty( $topics ) ) {
			foreach ( $topics as $topic_id ) {
				self::update_affinity( $user_id, 'topic', $topic_id, $action_type );
			}
		}

		// Get pin's boards
		$boards = wp_get_post_terms( $pin_id, 'pinpress_board', array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $boards ) && ! empty( $boards ) ) {
			foreach ( $boards as $board_id ) {
				self::update_affinity( $user_id, 'board', $board_id, $action_type );
			}
		}

		// Get pin's author (implicit interest in creator)
		$pin = get_post( $pin_id );
		if ( $pin && $pin->post_author != $user_id ) {
			// Lower weight for implicit author interest
			self::update_affinity( $user_id, 'user', $pin->post_author, $action_type, 0.5 );
		}
	}

	/**
	 * Update affinity score for a user-object pair.
	 *
	 * @param int    $user_id      The user ID.
	 * @param string $object_type  The object type (topic, board, user).
	 * @param int    $object_id    The object ID.
	 * @param string $action_type  The action type.
	 * @param float  $multiplier   Optional score multiplier.
	 */
	private static function update_affinity( $user_id, $object_type, $object_id, $action_type, $multiplier = 1.0 ) {
		global $wpdb;

		$table_name = $wpdb->prefix . 'pinpress_user_interests';
		$boost      = isset( self::$affinity_boosts[ $action_type ] )
			? self::$affinity_boosts[ $action_type ] * $multiplier
			: 1 * $multiplier;
		$now        = current_time( 'mysql' );

		// Check if record exists
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, affinity_score, interaction_count FROM %i
				WHERE user_id = %d AND object_type = %s AND object_id = %d", $table_name,
				$user_id,
				$object_type,
				$object_id
			)
		);

		if ( $existing ) {
			// Apply decay to existing score, then add new boost
			$new_score = ( $existing->affinity_score * self::$decay_factor ) + $boost;
			$new_count = $existing->interaction_count + 1;

			$wpdb->update(
				$table_name,
				array(
					'affinity_score'   => $new_score,
					'interaction_count' => $new_count,
					'last_interaction' => $now,
				),
				array( 'id' => $existing->id ),
				array( '%f', '%d', '%s' ),
				array( '%d' )
			);
		} else {
			// Insert new record
			$wpdb->insert(
				$table_name,
				array(
					'user_id'          => $user_id,
					'object_type'      => $object_type,
					'object_id'        => $object_id,
					'affinity_score'   => $boost,
					'interaction_count' => 1,
					'last_interaction' => $now,
					'created_at'       => $now,
				),
				array( '%d', '%s', '%d', '%f', '%d', '%s', '%s' )
			);
		}
	}

	/**
	 * Get user's top interests by type.
	 *
	 * @param int    $user_id     The user ID.
	 * @param string $object_type The object type (topic, board, user, or 'all').
	 * @param int    $limit       Number of interests to return.
	 * @param bool   $use_cache   Whether to use cache.
	 * @return array Array of objects with object_id and affinity_score.
	 */
	public static function get_top_interests( $user_id, $object_type = 'all', $limit = 10, $use_cache = true ) {
		$user_id   = absint( $user_id );
		$cache_key = "pinpress_interests_{$user_id}_{$object_type}_{$limit}";

		if ( $use_cache ) {
			$cached = get_transient( $cache_key );
			if ( false !== $cached ) {
				return $cached;
			}
		}

		global $wpdb;
		$table_name = $wpdb->prefix . 'pinpress_user_interests';

		if ( 'all' === $object_type ) {
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT object_type, object_id, affinity_score
					FROM %i
					WHERE user_id = %d
					ORDER BY affinity_score DESC
					LIMIT %d", $table_name,
					$user_id,
					$limit
				)
			);
		} else {
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT object_id, affinity_score
					FROM %i
					WHERE user_id = %d AND object_type = %s
					ORDER BY affinity_score DESC
					LIMIT %d", $table_name,
					$user_id,
					$object_type,
					$limit
				)
			);
		}

		set_transient( $cache_key, $results, self::$cache_ttl );

		return $results;
	}

	/**
	 * Get user's top topic IDs.
	 *
	 * @param int  $user_id   The user ID.
	 * @param int  $limit     Number of topics to return.
	 * @param bool $use_cache Whether to use cache.
	 * @return array Array of topic IDs.
	 */
	public static function get_top_topics( $user_id, $limit = 10, $use_cache = true ) {
		$interests = self::get_top_interests( $user_id, 'topic', $limit, $use_cache );
		return wp_list_pluck( $interests, 'object_id' );
	}

	/**
	 * Get user's top board IDs.
	 *
	 * @param int  $user_id   The user ID.
	 * @param int  $limit     Number of boards to return.
	 * @param bool $use_cache Whether to use cache.
	 * @return array Array of board IDs.
	 */
	public static function get_top_boards( $user_id, $limit = 10, $use_cache = true ) {
		$interests = self::get_top_interests( $user_id, 'board', $limit, $use_cache );
		return wp_list_pluck( $interests, 'object_id' );
	}

	/**
	 * Get personalization readiness score for a user.
	 *
	 * Returns a value 0-100 indicating how much personalization data is available.
	 *
	 * @param int $user_id The user ID.
	 * @return int Readiness percentage (0-100).
	 */
	public static function get_readiness_score( $user_id ) {
		$user_id   = absint( $user_id );
		$cache_key = "pinpress_readiness_{$user_id}";

		$cached = get_transient( $cache_key );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		// Count different signals
		$followed_users  = self::count_followed_users( $user_id );
		$followed_boards = self::count_followed_boards( $user_id );
		$liked_pins      = self::count_user_likes( $user_id );
		$saved_pins      = self::count_user_saves( $user_id );

		// Raw score from signals
		$raw_score = ( $followed_users * 3 ) +
			( $followed_boards * 3 ) +
			( $liked_pins * 1 ) +
			( $saved_pins * 2 );

		// Logarithmic ramp: requires ~150 points for readiness 100
		// At 10 points: readiness ~46, At 50 points: readiness ~78, At 150 points: readiness ~100
		$readiness = min( 100, (int) ( 20 * log( max( 1, $raw_score ) + 1 ) ) );

		set_transient( $cache_key, $readiness, self::$cache_ttl );

		return $readiness;
	}

	/**
	 * Get the personalized/discovery ratio for a user.
	 *
	 * @param int $user_id The user ID.
	 * @return array Array with 'personalized' and 'discovery' ratios (0-1).
	 */
	public static function get_feed_ratio( $user_id ) {
		$readiness = self::get_readiness_score( $user_id );

		// Max personalized ratio is 70%
		$personalized = ( $readiness / 100 ) * 0.70;
		$discovery    = 1 - $personalized;

		return array(
			'personalized' => round( $personalized, 2 ),
			'discovery'    => round( $discovery, 2 ),
		);
	}

	/**
	 * Count users followed by a user.
	 *
	 * @param int $user_id The user ID.
	 * @return int Count of followed users.
	 */
	private static function count_followed_users( $user_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'pinpress_user_relationships';

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE follower_id = %d", $table_name,
				$user_id
			)
		);
	}

	/**
	 * Count boards followed by a user.
	 *
	 * @param int $user_id The user ID.
	 * @return int Count of followed boards.
	 */
	private static function count_followed_boards( $user_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'pinpress_user_interests';

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				WHERE user_id = %d AND object_type = 'board'", $table_name,
				$user_id
			)
		);
	}

	/**
	 * Count pins liked by a user.
	 *
	 * @param int $user_id The user ID.
	 * @return int Count of liked pins.
	 */
	private static function count_user_likes( $user_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'pinpress_interactions';

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				WHERE user_id = %d AND interaction_type = 'like'", $table_name,
				$user_id
			)
		);
	}

	/**
	 * Count pins saved by a user.
	 *
	 * @param int $user_id The user ID.
	 * @return int Count of saved pins.
	 */
	private static function count_user_saves( $user_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'pinpress_interactions';

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				WHERE user_id = %d AND interaction_type = 'save'", $table_name,
				$user_id
			)
		);
	}

	/**
	 * Invalidate cache for a user.
	 *
	 * @param int $user_id The user ID.
	 */
	public static function invalidate_cache( $user_id ) {
		global $wpdb;

		$user_id = absint( $user_id );

		// Delete all interest-related transients for this user
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i
				WHERE option_name LIKE %s
				OR option_name LIKE %s", $wpdb->options,
				'_transient_pinpress_interests_' . $user_id . '%',
				'_transient_timeout_pinpress_interests_' . $user_id . '%'
			)
		);

		// Also delete readiness cache
		delete_transient( 'pinpress_readiness_' . $user_id );
	}

	/**
	 * Get followed user IDs for a user.
	 *
	 * @param int $user_id The user ID.
	 * @return array Array of followed user IDs.
	 */
	public static function get_followed_users( $user_id ) {
		global $wpdb;

		$user_id    = absint( $user_id );
		$table_name = $wpdb->prefix . 'pinpress_user_relationships';
		$cache_key  = "pinpress_following_{$user_id}";

		$cached = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT following_id FROM %i WHERE follower_id = %d", $table_name,
				$user_id
			)
		);

		$results = array_map( 'absint', $results );

		set_transient( $cache_key, $results, self::$cache_ttl );

		return $results;
	}

	/**
	 * Get followed board IDs for a user (from term relationships).
	 *
	 * @param int $user_id The user ID.
	 * @return array Array of followed board term IDs.
	 */
	public static function get_followed_boards( $user_id ) {
		$user_id   = absint( $user_id );
		$cache_key = "pinpress_following_boards_{$user_id}";

		$cached = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		// Get boards with high affinity (followed or heavily interacted)
		$interests = self::get_top_interests( $user_id, 'board', 20, false );
		$board_ids = array();

		foreach ( $interests as $interest ) {
			// Only include boards with significant affinity
			if ( $interest->affinity_score >= 5 ) {
				$board_ids[] = (int) $interest->object_id;
			}
		}

		set_transient( $cache_key, $board_ids, self::$cache_ttl );

		return $board_ids;
	}
}
