<?php
/**
 * Pingrid Relationships Adapter
 *
 * Handles all CRUD operations for user follower/following relationships.
 * Replaces serialized array storage in usermeta with dedicated table.
 *
 * @package Pingrid_Core
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Class Pinpress_Relationships_Adapter
 *
 * Provides methods to manage user relationships (followers/following).
 */
class Pinpress_Relationships_Adapter {

	/**
	 * Add follow relationship
	 *
	 * @param int $follower_id User ID of the follower
	 * @param int $following_id User ID being followed
	 * @return bool True on success, false on failure
	 */
	public static function add_relationship( int $follower_id, int $following_id ): bool {
		global $wpdb;

		// Validate inputs
		if ( ! self::validate_relationship_inputs( $follower_id, $following_id ) ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		// Prevent self-follows
		if ( $follower_id === $following_id ) {
			return false;
		}

		// Prepare data
		$data = array(
			'follower_id'  => (int) $follower_id,
			'following_id' => (int) $following_id,
			'created_at'   => current_time( 'mysql' ),
		);

		$format = array( '%d', '%d', '%s' );

		// Use REPLACE to handle duplicate relationships
		$result = $wpdb->replace( $table, $data, $format );

		return false !== $result;
	}

	/**
	 * Remove follow relationship
	 *
	 * @param int $follower_id User ID of the follower
	 * @param int $following_id User ID being followed
	 * @return bool True on success, false on failure
	 */
	public static function remove_relationship( int $follower_id, int $following_id ): bool {
		global $wpdb;

		// Validate inputs
		if ( ! self::validate_relationship_inputs( $follower_id, $following_id ) ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		$where = array(
			'follower_id'  => (int) $follower_id,
			'following_id' => (int) $following_id,
		);

		$format = array( '%d', '%d' );

		$result = $wpdb->delete( $table, $where, $format );

		return false !== $result;
	}

	/**
	 * Check if one user follows another
	 *
	 * @param int $follower_id User ID of potential follower
	 * @param int $following_id User ID being checked for following
	 * @return bool True if relationship exists, false otherwise
	 */
	public static function is_following( int $follower_id, int $following_id ): bool {
		global $wpdb;

		// Validate inputs
		if ( ! self::validate_relationship_inputs( $follower_id, $following_id ) ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		// Use UNIQUE index on (follower_id, following_id) for O(1) lookup
		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE follower_id = %d AND following_id = %d", $table,
				$follower_id,
				$following_id
			)
		);

		return (int) $result > 0;
	}

	/**
	 * Get list of users that a user follows
	 *
	 * @param int $user_id User ID
	 * @param int $limit Number of results
	 * @param int $offset Offset for pagination
	 * @return array Array of user IDs being followed
	 */
	public static function get_following( int $user_id, int $limit = 100, int $offset = 0 ): array {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT following_id FROM %i
				 WHERE follower_id = %d
				 ORDER BY created_at DESC
				 LIMIT %d OFFSET %d", $table,
				$user_id,
				(int) $limit,
				(int) $offset
			)
		);

		return $results ? array_map( 'intval', $results ) : array();
	}

	/**
	 * Get list of users following a user
	 *
	 * @param int $user_id User ID
	 * @param int $limit Number of results
	 * @param int $offset Offset for pagination
	 * @return array Array of user IDs following this user
	 */
	public static function get_followers( int $user_id, int $limit = 100, int $offset = 0 ): array {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT follower_id FROM %i
				 WHERE following_id = %d
				 ORDER BY created_at DESC
				 LIMIT %d OFFSET %d", $table,
				$user_id,
				(int) $limit,
				(int) $offset
			)
		);

		return $results ? array_map( 'intval', $results ) : array();
	}

	/**
	 * Count followers for a user
	 *
	 * @param int $user_id User ID
	 * @return int Number of followers
	 */
	public static function count_followers( int $user_id ): int {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return 0;
		}

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE following_id = %d", $table,
				$user_id
			)
		);

		return (int) $result;
	}

	/**
	 * Count users being followed by a user
	 *
	 * @param int $user_id User ID
	 * @return int Number of users being followed
	 */
	public static function count_following( int $user_id ): int {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return 0;
		}

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE follower_id = %d", $table,
				$user_id
			)
		);

		return (int) $result;
	}

	/**
	 * Get mutual followers (users that both follow each other)
	 *
	 * @param int $user_id_1 First user ID
	 * @param int $user_id_2 Second user ID
	 * @return array Array of mutual relationships
	 */
	public static function get_mutual_followers( int $user_id_1, int $user_id_2 ): array {
		global $wpdb;

		if ( ! self::validate_relationship_inputs( $user_id_1, $user_id_2 ) ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r1.* FROM %i r1
				 INNER JOIN %i r2 ON r1.follower_id = r2.following_id
				 AND r1.following_id = r2.follower_id
				 WHERE r1.follower_id = %d AND r1.following_id = %d", $table, $table,
				$user_id_1,
				$user_id_2
			)
		);

		return $results ? $results : array();
	}

	/**
	 * Check if two users are mutual followers
	 *
	 * @param int $user_id_1 First user ID
	 * @param int $user_id_2 Second user ID
	 * @return bool True if mutual follow exists
	 */
	public static function are_mutual_followers( int $user_id_1, int $user_id_2 ): bool {
		global $wpdb;

		if ( ! self::validate_relationship_inputs( $user_id_1, $user_id_2 ) ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i r1
				 INNER JOIN %i r2 ON r1.follower_id = r2.following_id
				 AND r1.following_id = r2.follower_id
				 WHERE r1.follower_id = %d AND r1.following_id = %d", $table, $table,
				$user_id_1,
				$user_id_2
			)
		);

		return (int) $result > 0;
	}

	/**
	 * Get followers in common between two users
	 *
	 * @param int $user_id_1 First user ID
	 * @param int $user_id_2 Second user ID
	 * @param int $limit Number of results
	 * @return array Array of common follower user IDs
	 */
	public static function get_common_followers( int $user_id_1, int $user_id_2, int $limit = 20 ): array {
		global $wpdb;

		if ( ! self::validate_relationship_inputs( $user_id_1, $user_id_2 ) ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT r1.follower_id FROM %i r1
				 INNER JOIN %i r2 ON r1.follower_id = r2.follower_id
				 WHERE r1.following_id = %d AND r2.following_id = %d
				 LIMIT %d", $table, $table,
				$user_id_1,
				$user_id_2,
				(int) $limit
			)
		);

		return $results ? array_map( 'intval', $results ) : array();
	}

	/**
	 * Delete all relationships for a user
	 *
	 * Called when user is deleted. Removes both following and follower relationships.
	 *
	 * @param int $user_id User ID
	 * @return bool True on success
	 */
	public static function delete_user_relationships( int $user_id ): bool {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		// Delete relationships where user is the follower
		$wpdb->delete(
			$table,
			array( 'follower_id' => $user_id ),
			array( '%d' )
		);

		// Delete relationships where user is being followed
		$wpdb->delete(
			$table,
			array( 'following_id' => $user_id ),
			array( '%d' )
		);

		return true;
	}

	/**
	 * Get recent followers
	 *
	 * @param int $user_id User ID
	 * @param int $days Number of days to look back
	 * @param int $limit Number of results
	 * @return array Array of recent follower user IDs
	 */
	public static function get_recent_followers( int $user_id, int $days = 30, int $limit = 20 ): array {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT follower_id FROM %i
				 WHERE following_id = %d
				 AND created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)
				 ORDER BY created_at DESC
				 LIMIT %d", $table,
				$user_id,
				(int) $days,
				(int) $limit
			)
		);

		return $results ? array_map( 'intval', $results ) : array();
	}

	/**
	 * Get most followed users
	 *
	 * @param int $limit Number of results
	 * @param int $days Number of days to look back (optional)
	 * @return array Array of user IDs with highest follower counts
	 */
	public static function get_most_followed_users( int $limit = 20, ?int $days = null ): array {
		global $wpdb;

		$table = Pinpress_Database::get_table_name( 'user_relationships' );

		if ( $days ) {
			$results = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT following_id FROM %i
					 WHERE created_at >= DATE_SUB(NOW(), INTERVAL %d DAY)
					 GROUP BY following_id
					 ORDER BY COUNT(*) DESC
					 LIMIT %d", $table,
					(int) $days,
					(int) $limit
				)
			);
		} else {
			$results = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT following_id FROM %i
					 GROUP BY following_id
					 ORDER BY COUNT(*) DESC
					 LIMIT %d", $table,
					(int) $limit
				)
			);
		}

		return $results ? array_map( 'intval', $results ) : array();
	}

	/**
	 * Validate relationship input parameters
	 *
	 * @param int $user_id_1 First user ID
	 * @param int $user_id_2 Second user ID
	 * @return bool True if valid, false otherwise
	 */
	private static function validate_relationship_inputs( int $user_id_1, int $user_id_2 ): bool {
		// Validate both user IDs
		if ( ! is_int( $user_id_1 ) || $user_id_1 <= 0 ) {
			return false;
		}

		if ( ! is_int( $user_id_2 ) || $user_id_2 <= 0 ) {
			return false;
		}

		// Both IDs must be different
		if ( $user_id_1 === $user_id_2 ) {
			return false;
		}

		return true;
	}

	// =========================================================================
	// BOARD FOLLOWING METHODS
	// =========================================================================

	/**
	 * Follow a board
	 *
	 * @param int $user_id  User ID of the follower.
	 * @param int $board_id Board term ID to follow.
	 * @return bool True on success, false on failure.
	 */
	public static function follow_board( int $user_id, int $board_id ): bool {
		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}
		if ( ! is_int( $board_id ) || $board_id <= 0 ) {
			return false;
		}

		// Verify board exists
		$board = get_term( $board_id, 'pinpress_board' );
		if ( ! $board || is_wp_error( $board ) ) {
			return false;
		}

		// Don't allow following own boards
		$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
		if ( $owner_id === $user_id ) {
			return false;
		}

		// Get current followers
		$followers = self::get_board_followers_raw( $board_id );

		// Check if already following
		if ( in_array( $user_id, $followers, true ) ) {
			return true; // Already following
		}

		// Add follower
		$followers[] = $user_id;
		update_term_meta( $board_id, '_pinpress_followers', $followers );

		// Update follower count
		update_term_meta( $board_id, '_pinpress_follower_count', count( $followers ) );

		// Store in user meta for quick lookup of followed boards
		$user_followed_boards = get_user_meta( $user_id, '_pinpress_followed_boards', true );
		if ( ! is_array( $user_followed_boards ) ) {
			$user_followed_boards = array();
		}
		if ( ! in_array( $board_id, $user_followed_boards, true ) ) {
			$user_followed_boards[] = $board_id;
			update_user_meta( $user_id, '_pinpress_followed_boards', $user_followed_boards );
		}

		/**
		 * Fires after a user follows a board.
		 *
		 * @param int $user_id  The user ID.
		 * @param int $board_id The board ID.
		 */
		do_action( 'pinpress_board_followed', $user_id, $board_id );

		return true;
	}

	/**
	 * Unfollow a board
	 *
	 * @param int $user_id  User ID of the follower.
	 * @param int $board_id Board term ID to unfollow.
	 * @return bool True on success, false on failure.
	 */
	public static function unfollow_board( int $user_id, int $board_id ): bool {
		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}
		if ( ! is_int( $board_id ) || $board_id <= 0 ) {
			return false;
		}

		// Get current followers
		$followers = self::get_board_followers_raw( $board_id );

		// Remove follower
		$key = array_search( $user_id, $followers, true );
		if ( false === $key ) {
			return true; // Not following anyway
		}

		unset( $followers[ $key ] );
		$followers = array_values( $followers ); // Re-index
		update_term_meta( $board_id, '_pinpress_followers', $followers );

		// Update follower count
		update_term_meta( $board_id, '_pinpress_follower_count', count( $followers ) );

		// Remove from user meta
		$user_followed_boards = get_user_meta( $user_id, '_pinpress_followed_boards', true );
		if ( is_array( $user_followed_boards ) ) {
			$key = array_search( $board_id, $user_followed_boards, true );
			if ( false !== $key ) {
				unset( $user_followed_boards[ $key ] );
				update_user_meta( $user_id, '_pinpress_followed_boards', array_values( $user_followed_boards ) );
			}
		}

		/**
		 * Fires after a user unfollows a board.
		 *
		 * @param int $user_id  The user ID.
		 * @param int $board_id The board ID.
		 */
		do_action( 'pinpress_board_unfollowed', $user_id, $board_id );

		return true;
	}

	/**
	 * Check if user follows a board
	 *
	 * @param int $user_id  User ID.
	 * @param int $board_id Board term ID.
	 * @return bool True if following.
	 */
	public static function is_following_board( int $user_id, int $board_id ): bool {
		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}
		if ( ! is_int( $board_id ) || $board_id <= 0 ) {
			return false;
		}

		// Quick check via user meta
		$user_followed_boards = get_user_meta( $user_id, '_pinpress_followed_boards', true );
		if ( is_array( $user_followed_boards ) ) {
			return in_array( $board_id, $user_followed_boards, true );
		}

		return false;
	}

	/**
	 * Get followers of a board
	 *
	 * @param int $board_id Board term ID.
	 * @param int $limit    Number of results.
	 * @param int $offset   Offset for pagination.
	 * @return array Array of user IDs.
	 */
	public static function get_board_followers( int $board_id, int $limit = 100, int $offset = 0 ): array {
		$followers = self::get_board_followers_raw( $board_id );

		// Apply pagination
		return array_slice( $followers, $offset, $limit );
	}

	/**
	 * Get raw board followers array
	 *
	 * @param int $board_id Board term ID.
	 * @return array Array of user IDs.
	 */
	private static function get_board_followers_raw( int $board_id ): array {
		$followers = get_term_meta( $board_id, '_pinpress_followers', true );
		return is_array( $followers ) ? array_map( 'intval', $followers ) : array();
	}

	/**
	 * Get boards followed by a user
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Number of results.
	 * @param int $offset  Offset for pagination.
	 * @return array Array of board term IDs.
	 */
	public static function get_followed_boards( int $user_id, int $limit = 100, int $offset = 0 ): array {
		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return array();
		}

		$boards = get_user_meta( $user_id, '_pinpress_followed_boards', true );
		if ( ! is_array( $boards ) ) {
			return array();
		}

		$boards = array_map( 'intval', $boards );

		// Apply pagination
		return array_slice( $boards, $offset, $limit );
	}

	/**
	 * Count followers of a board
	 *
	 * @param int $board_id Board term ID.
	 * @return int Number of followers.
	 */
	public static function count_board_followers( int $board_id ): int {
		if ( ! is_int( $board_id ) || $board_id <= 0 ) {
			return 0;
		}

		// Use cached count if available
		$count = get_term_meta( $board_id, '_pinpress_follower_count', true );
		if ( '' !== $count ) {
			return (int) $count;
		}

		// Calculate from followers array
		$followers = self::get_board_followers_raw( $board_id );
		$count = count( $followers );

		// Cache the count
		update_term_meta( $board_id, '_pinpress_follower_count', $count );

		return $count;
	}

	/**
	 * Count boards followed by a user
	 *
	 * @param int $user_id User ID.
	 * @return int Number of boards followed.
	 */
	public static function count_followed_boards( int $user_id ): int {
		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return 0;
		}

		$boards = get_user_meta( $user_id, '_pinpress_followed_boards', true );
		return is_array( $boards ) ? count( $boards ) : 0;
	}

	/**
	 * Get most followed boards
	 *
	 * @param int $limit Number of results.
	 * @return array Array of board term objects with follower counts.
	 */
	public static function get_most_followed_boards( int $limit = 20 ): array {
		$boards = get_terms( array(
			'taxonomy'   => 'pinpress_board',
			'hide_empty' => false,
			'meta_key'   => '_pinpress_follower_count',
			'orderby'    => 'meta_value_num',
			'order'      => 'DESC',
			'number'     => $limit,
		) );

		if ( is_wp_error( $boards ) ) {
			return array();
		}

		return $boards;
	}

	/**
	 * Delete all board follow relationships for a user
	 *
	 * @param int $user_id User ID.
	 * @return bool True on success.
	 */
	public static function delete_user_board_follows( int $user_id ): bool {
		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}

		$followed_boards = get_user_meta( $user_id, '_pinpress_followed_boards', true );
		if ( is_array( $followed_boards ) ) {
			foreach ( $followed_boards as $board_id ) {
				self::unfollow_board( $user_id, (int) $board_id );
			}
		}

		delete_user_meta( $user_id, '_pinpress_followed_boards' );

		return true;
	}
}
