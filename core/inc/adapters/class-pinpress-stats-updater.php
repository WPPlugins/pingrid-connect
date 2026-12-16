<?php
/**
 * Pingrid Stats Updater
 *
 * Manages aggregated statistics for pins and users.
 * Updates counters in pin_stats and user_stats tables.
 *
 * @package Pingrid_Core
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Class Pinpress_Stats_Updater
 *
 * Provides methods to update and retrieve aggregated statistics.
 */
class Pinpress_Stats_Updater {

	/**
	 * Increment pin stat counter
	 *
	 * Uses atomic INSERT ... ON DUPLICATE KEY UPDATE to avoid race conditions.
	 *
	 * @param int    $pin_id Pin ID
	 * @param string $stat_type Type of stat: 'like', 'save', 'view', 'share', 'comment', 'report', 'repin'
	 * @return bool True on success
	 */
	public static function increment_pin_stat( int $pin_id, string $stat_type ): bool {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return false;
		}

		$stat_type = sanitize_text_field( $stat_type );

		// Map interaction type to column name
		$column = self::get_stat_column( $stat_type );
		if ( ! $column ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'pin_stats' );

		// Atomic upsert: insert row with count=1, or increment if row exists
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (pin_id, %i, updated_at)
				 VALUES (%d, 1, %s)
				 ON DUPLICATE KEY UPDATE %i = %i + 1, updated_at = VALUES(updated_at)", $table, $column,
				$pin_id,
				current_time( 'mysql' )
			, $column, $column)
		);

		return false !== $result;
	}

	/**
	 * Decrement pin stat counter
	 *
	 * Uses atomic UPDATE with GREATEST to avoid race conditions
	 * and prevent the counter from going below 0.
	 *
	 * @param int    $pin_id Pin ID
	 * @param string $stat_type Type of stat
	 * @return bool True on success
	 */
	public static function decrement_pin_stat( int $pin_id, string $stat_type ): bool {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return false;
		}

		$stat_type = sanitize_text_field( $stat_type );

		// Map interaction type to column name
		$column = self::get_stat_column( $stat_type );
		if ( ! $column ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'pin_stats' );

		// Atomic decrement (floor at 0, no separate ensure step needed)
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET %i = GREATEST(%i - 1, 0),
				     updated_at = %s
				 WHERE pin_id = %d", $table, $column, $column,
				current_time( 'mysql' ),
				$pin_id
			)
		);

		return false !== $result;
	}

	/**
	 * Increment user stat counter
	 *
	 * Uses atomic INSERT ... ON DUPLICATE KEY UPDATE to avoid race conditions.
	 *
	 * @param int    $user_id User ID
	 * @param string $stat_type Type of stat: 'pin_created', 'pin_liked', 'pin_saved'
	 * @return bool True on success
	 */
	public static function increment_user_stat( int $user_id, string $stat_type ): bool {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}

		$stat_type = sanitize_text_field( $stat_type );

		// Map stat type to column name
		$column = self::get_user_stat_column( $stat_type );
		if ( ! $column ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'user_stats' );

		// Atomic upsert: insert row with count=1, or increment if row exists
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (user_id, %i, updated_at)
				 VALUES (%d, 1, %s)
				 ON DUPLICATE KEY UPDATE %i = %i + 1, updated_at = VALUES(updated_at)", $table, $column,
				$user_id,
				current_time( 'mysql' )
			, $column, $column)
		);

		return false !== $result;
	}

	/**
	 * Decrement user stat counter
	 *
	 * Uses atomic UPDATE with GREATEST to avoid race conditions
	 * and prevent the counter from going below 0.
	 *
	 * @param int    $user_id User ID
	 * @param string $stat_type Type of stat
	 * @return bool True on success
	 */
	public static function decrement_user_stat( int $user_id, string $stat_type ): bool {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}

		$stat_type = sanitize_text_field( $stat_type );

		// Map stat type to column name
		$column = self::get_user_stat_column( $stat_type );
		if ( ! $column ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'user_stats' );

		// Atomic decrement (floor at 0, no separate ensure step needed)
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET %i = GREATEST(%i - 1, 0),
				     updated_at = %s
				 WHERE user_id = %d", $table, $column, $column,
				current_time( 'mysql' ),
				$user_id
			)
		);

		return false !== $result;
	}

	/**
	 * Get pin stat value
	 *
	 * @param int    $pin_id Pin ID
	 * @param string $stat_type Type of stat
	 * @return int Stat value or 0 if not found
	 */
	public static function get_pin_stat( int $pin_id, string $stat_type ): int {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return 0;
		}

		$stat_type = sanitize_text_field( $stat_type );

		// Map stat type to column name
		$column = self::get_stat_column( $stat_type );
		if ( ! $column ) {
			return 0;
		}

		$table = Pinpress_Database::get_table_name( 'pin_stats' );

		$result = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT %i FROM %i WHERE pin_id = %d',
				$column,
				$table,
				$pin_id
			)
		);

		return (int) $result;
	}

	/**
	 * Get user stat value
	 *
	 * @param int    $user_id User ID
	 * @param string $stat_type Type of stat
	 * @return int Stat value or 0 if not found
	 */
	public static function get_user_stat( int $user_id, string $stat_type ): int {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return 0;
		}

		$stat_type = sanitize_text_field( $stat_type );

		// Map stat type to column name
		$column = self::get_user_stat_column( $stat_type );
		if ( ! $column ) {
			return 0;
		}

		$table = Pinpress_Database::get_table_name( 'user_stats' );

		$result = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT %i FROM %i WHERE user_id = %d',
				$column,
				$table,
				$user_id
			)
		);

		return (int) $result;
	}

	/**
	 * Get all stats for a pin
	 *
	 * @param int $pin_id Pin ID
	 * @return object|null Stats object or null if not found
	 */
	public static function get_all_pin_stats( int $pin_id ): ?object {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return null;
		}

		$table = Pinpress_Database::get_table_name( 'pin_stats' );

		$result = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE pin_id = %d", $table,
				$pin_id
			)
		);

		return $result;
	}

	/**
	 * Get all stats for a user
	 *
	 * @param int $user_id User ID
	 * @return object|null Stats object or null if not found
	 */
	public static function get_all_user_stats( int $user_id ): ?object {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return null;
		}

		$table = Pinpress_Database::get_table_name( 'user_stats' );

		$result = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE user_id = %d", $table,
				$user_id
			)
		);

		return $result;
	}

	/**
	 * Update pin trending score
	 *
	 * @param int   $pin_id Pin ID
	 * @param float $score Trending score
	 * @return bool True on success
	 */
	public static function update_pin_trending_score( int $pin_id, float $score ): bool {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'pin_stats' );

		// Ensure pin stats row exists
		self::ensure_pin_stats_row( $pin_id );

		$result = $wpdb->update(
			$table,
			array(
				'trending_score' => (float) $score,
				'updated_at'     => current_time( 'mysql' ),
			),
			array( 'pin_id' => $pin_id ),
			array( '%f', '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Update user engagement rate
	 *
	 * @param int   $user_id User ID
	 * @param float $rate Engagement rate
	 * @return bool True on success
	 */
	public static function update_user_engagement_rate( int $user_id, float $rate ): bool {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'user_stats' );

		// Ensure user stats row exists
		self::ensure_user_stats_row( $user_id );

		$result = $wpdb->update(
			$table,
			array(
				'engagement_rate' => (float) $rate,
				'updated_at'      => current_time( 'mysql' ),
			),
			array( 'user_id' => $user_id ),
			array( '%f', '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Recalculate all stats for a pin
	 *
	 * Rebuilds stats from interactions table
	 *
	 * @param int $pin_id Pin ID
	 * @return bool True on success
	 */
	public static function recalculate_pin_stats( int $pin_id ): bool {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return false;
		}

		$interactions_table = Pinpress_Database::get_table_name( 'interactions' );
		$stats_table        = Pinpress_Database::get_table_name( 'pin_stats' );

		// Count interactions by type
		$likes = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE pin_id = %d AND interaction_type = 'like'", $interactions_table,
				$pin_id
			)
		);

		$saves = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE pin_id = %d AND interaction_type = 'save'", $interactions_table,
				$pin_id
			)
		);

		$views = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE pin_id = %d AND interaction_type = 'view'", $interactions_table,
				$pin_id
			)
		);

		// Update stats
		self::ensure_pin_stats_row( $pin_id );

		$result = $wpdb->update(
			$stats_table,
			array(
				'like_count' => $likes,
				'save_count' => $saves,
				'view_count' => $views,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'pin_id' => $pin_id ),
			array( '%d', '%d', '%d', '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Recalculate all stats for a user
	 *
	 * Rebuilds stats from interactions and relationships tables
	 *
	 * @param int $user_id User ID
	 * @return bool True on success
	 */
	public static function recalculate_user_stats( int $user_id ): bool {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}

		$interactions_table   = Pinpress_Database::get_table_name( 'interactions' );
		$relationships_table  = Pinpress_Database::get_table_name( 'user_relationships' );
		$stats_table          = Pinpress_Database::get_table_name( 'user_stats' );

		// Count user's interactions
		$pins_liked = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE user_id = %d AND interaction_type = 'like'", $interactions_table,
				$user_id
			)
		);

		$pins_saved = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE user_id = %d AND interaction_type = 'save'", $interactions_table,
				$user_id
			)
		);

		// Count user's relationships
		$follower_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE following_id = %d", $relationships_table,
				$user_id
			)
		);

		$following_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE follower_id = %d", $relationships_table,
				$user_id
			)
		);

		// Update stats
		self::ensure_user_stats_row( $user_id );

		$result = $wpdb->update(
			$stats_table,
			array(
				'pins_liked'       => $pins_liked,
				'pins_saved'       => $pins_saved,
				'follower_count'   => $follower_count,
				'following_count'  => $following_count,
				'updated_at'       => current_time( 'mysql' ),
			),
			array( 'user_id' => $user_id ),
			array( '%d', '%d', '%d', '%d', '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Delete stats for a pin
	 *
	 * @param int $pin_id Pin ID
	 * @return bool True on success
	 */
	public static function delete_pin_stats( int $pin_id ): bool {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'pin_stats' );

		$result = $wpdb->delete(
			$table,
			array( 'pin_id' => $pin_id ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Delete stats for a user
	 *
	 * @param int $user_id User ID
	 * @return bool True on success
	 */
	public static function delete_user_stats( int $user_id ): bool {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'user_stats' );

		$result = $wpdb->delete(
			$table,
			array( 'user_id' => $user_id ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Ensure pin stats row exists
	 *
	 * Creates row if it doesn't exist
	 *
	 * @param int $pin_id Pin ID
	 * @return bool True on success
	 */
	private static function ensure_pin_stats_row( int $pin_id ): bool {
		global $wpdb;

		$table = Pinpress_Database::get_table_name( 'pin_stats' );

		// Check if row exists
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE pin_id = %d", $table,
				$pin_id
			)
		);

		if ( $exists ) {
			return true;
		}

		// Create new row
		$result = $wpdb->insert(
			$table,
			array(
				'pin_id'    => $pin_id,
				'updated_at' => current_time( 'mysql' ),
			),
			array( '%d', '%s' )
		);

		return false !== $result;
	}

	/**
	 * Ensure user stats row exists
	 *
	 * Creates row if it doesn't exist
	 *
	 * @param int $user_id User ID
	 * @return bool True on success
	 */
	private static function ensure_user_stats_row( int $user_id ): bool {
		global $wpdb;

		$table = Pinpress_Database::get_table_name( 'user_stats' );

		// Check if row exists
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE user_id = %d", $table,
				$user_id
			)
		);

		if ( $exists ) {
			return true;
		}

		// Create new row
		$result = $wpdb->insert(
			$table,
			array(
				'user_id'   => $user_id,
				'updated_at' => current_time( 'mysql' ),
			),
			array( '%d', '%s' )
		);

		return false !== $result;
	}

	/**
	 * Map interaction type to pin stat column name
	 *
	 * @param string $type Interaction type
	 * @return string|null Column name or null if invalid
	 */
	private static function get_stat_column( string $type ): ?string {
		$map = array(
			'like'    => 'like_count',
			'save'    => 'save_count',
			'view'    => 'view_count',
			'share'   => 'share_count',
			'comment' => 'comment_count',
			'repin'   => 'repin_count',
			'report'  => 'report_count',
		);

		return isset( $map[ $type ] ) ? $map[ $type ] : null;
	}

	/**
	 * Map stat type to user stat column name
	 *
	 * @param string $type Stat type
	 * @return string|null Column name or null if invalid
	 */
	private static function get_user_stat_column( string $type ): ?string {
		$map = array(
			'pin_created' => 'pins_created',
			'pin_liked'   => 'pins_liked',
			'pin_saved'   => 'pins_saved',
		);

		return isset( $map[ $type ] ) ? $map[ $type ] : null;
	}
}
