<?php
/**
 * Pingrid Interactions Adapter
 *
 * Handles all CRUD operations for user-to-pin interactions (likes, saves, views).
 * Replaces serialized array storage in usermeta with dedicated table.
 *
 * @package Pingrid_Core
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Class Pinpress_Interactions_Adapter
 *
 * Provides methods to manage user interactions with pins.
 */
class Pinpress_Interactions_Adapter {

	/**
	 * Add or update user interaction
	 *
	 * @param int    $user_id User ID
	 * @param int    $pin_id Pin ID
	 * @param string $type Interaction type: 'like', 'save', 'view'
	 * @param int    $board_id Board ID (optional, only for 'save' type)
	 * @return bool True on success, false on failure
	 */
	public static function add_interaction( int $user_id, int $pin_id, string $type, ?int $board_id = null ): bool {
		global $wpdb;

		// Validate inputs
		if ( ! self::validate_inputs( $user_id, $pin_id, $type ) ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'interactions' );

		/*
		 * board_id is 0, never NULL, for interactions that have no board.
		 * MySQL treats NULLs in a unique index as distinct, so a nullable
		 * column here let duplicate likes and shares through.
		 */
		$data = array(
			'user_id'          => (int) $user_id,
			'pin_id'           => (int) $pin_id,
			'interaction_type' => sanitize_text_field( $type ),
			'board_id'         => $board_id ? (int) $board_id : 0,
			'created_at'       => current_time( 'mysql' ),
			'updated_at'       => current_time( 'mysql' ),
		);

		$format = array( '%d', '%d', '%s', '%d', '%s', '%s' );

		// Use REPLACE to handle duplicate interactions
		$result = $wpdb->replace( $table, $data, $format );

		if ( false === $result ) {
			return false;
		}

		return true;
	}

	/**
	 * Remove user interaction
	 *
	 * @param int    $user_id User ID
	 * @param int    $pin_id Pin ID
	 * @param string $type Interaction type
	 * @param int    $board_id Board ID (optional, only for 'save' type)
	 * @return bool True on success, false on failure
	 */
	public static function remove_interaction( int $user_id, int $pin_id, string $type, ?int $board_id = null ): bool {
		global $wpdb;

		// Validate inputs
		if ( ! self::validate_inputs( $user_id, $pin_id, $type ) ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'interactions' );

		$where = array(
			'user_id'          => (int) $user_id,
			'pin_id'           => (int) $pin_id,
			'interaction_type' => sanitize_text_field( $type ),
		);

		if ( $board_id ) {
			$where['board_id'] = (int) $board_id;
		}

		$format = array( '%d', '%d', '%s' );
		if ( $board_id ) {
			$format[] = '%d';
		}

		$result = $wpdb->delete( $table, $where, $format );

		return false !== $result;
	}

	/**
	 * Check if user has interaction with pin
	 *
	 * @param int    $user_id User ID
	 * @param int    $pin_id Pin ID
	 * @param string $type Interaction type
	 * @return bool True if interaction exists, false otherwise
	 */
	public static function has_interaction( int $user_id, int $pin_id, string $type ): bool {
		global $wpdb;

		// Validate inputs
		if ( ! self::validate_inputs( $user_id, $pin_id, $type ) ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'interactions' );

		// Use index on (user_id, pin_id, interaction_type) for O(1) lookup
		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE user_id = %d AND pin_id = %d AND interaction_type = %s", $table,
				$user_id,
				$pin_id,
				$type
			)
		);

		return (int) $result > 0;
	}

	/**
	 * Get user interactions of specific type
	 *
	 * @param int    $user_id User ID
	 * @param string $type Interaction type
	 * @param int    $limit Number of results to return
	 * @param int    $offset Offset for pagination
	 * @return array Array of interaction objects or empty array
	 */
	public static function get_user_interactions( int $user_id, string $type, int $limit = 20, int $offset = 0 ): array {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return array();
		}

		if ( ! is_string( $type ) || empty( $type ) ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'interactions' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE user_id = %d AND interaction_type = %s
				 ORDER BY created_at DESC
				 LIMIT %d OFFSET %d", $table,
				$user_id,
				$type,
				(int) $limit,
				(int) $offset
			)
		);

		return $results ? $results : array();
	}

	/**
	 * Get all interactions for a pin
	 *
	 * @param int    $pin_id Pin ID
	 * @param string $type Interaction type (optional)
	 * @param int    $limit Number of results
	 * @param int    $offset Offset for pagination
	 * @return array Array of interaction objects
	 */
	public static function get_pin_interactions( int $pin_id, ?string $type = null, int $limit = 100, int $offset = 0 ): array {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'interactions' );

		if ( $type ) {
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					 WHERE pin_id = %d AND interaction_type = %s
					 ORDER BY created_at DESC
					 LIMIT %d OFFSET %d", $table,
					$pin_id,
					$type,
					(int) $limit,
					(int) $offset
				)
			);
		} else {
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					 WHERE pin_id = %d
					 ORDER BY created_at DESC
					 LIMIT %d OFFSET %d", $table,
					$pin_id,
					(int) $limit,
					(int) $offset
				)
			);
		}

		return $results ? $results : array();
	}

	/**
	 * Count interactions for a pin
	 *
	 * @param int    $pin_id Pin ID
	 * @param string $type Interaction type (optional)
	 * @return int Count of interactions
	 */
	public static function count_pin_interactions( int $pin_id, ?string $type = null ): int {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return 0;
		}

		$table = Pinpress_Database::get_table_name( 'interactions' );

		if ( $type ) {
			$result = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					 WHERE pin_id = %d AND interaction_type = %s", $table,
					$pin_id,
					$type
				)
			);
		} else {
			$result = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					 WHERE pin_id = %d", $table,
					$pin_id
				)
			);
		}

		return (int) $result;
	}

	/**
	 * Count interactions for a user
	 *
	 * @param int    $user_id User ID
	 * @param string $type Interaction type (optional)
	 * @return int Count of interactions
	 */
	public static function count_user_interactions( int $user_id, ?string $type = null ): int {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return 0;
		}

		$table = Pinpress_Database::get_table_name( 'interactions' );

		if ( $type ) {
			$result = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					 WHERE user_id = %d AND interaction_type = %s", $table,
					$user_id,
					$type
				)
			);
		} else {
			$result = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					 WHERE user_id = %d", $table,
					$user_id
				)
			);
		}

		return (int) $result;
	}

	/**
	 * Get users who interacted with a pin
	 *
	 * @param int    $pin_id Pin ID
	 * @param string $type Interaction type
	 * @param int    $limit Number of results
	 * @return array Array of user IDs
	 */
	public static function get_users_by_interaction( int $pin_id, string $type, int $limit = 100 ): array {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return array();
		}

		if ( ! is_string( $type ) || empty( $type ) ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'interactions' );

		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT user_id FROM %i
				 WHERE pin_id = %d AND interaction_type = %s
				 ORDER BY created_at DESC
				 LIMIT %d", $table,
				$pin_id,
				$type,
				(int) $limit
			)
		);

		return $results ? array_map( 'intval', $results ) : array();
	}

	/**
	 * Get pins that user interacted with
	 *
	 * @param int    $user_id User ID
	 * @param string $type Interaction type
	 * @param int    $limit Number of results
	 * @param int    $offset Offset for pagination
	 * @return array Array of pin IDs
	 */
	public static function get_pins_by_user_interaction( int $user_id, string $type, int $limit = 100, int $offset = 0 ): array {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return array();
		}

		if ( ! is_string( $type ) || empty( $type ) ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'interactions' );

		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pin_id FROM %i
				 WHERE user_id = %d AND interaction_type = %s
				 ORDER BY created_at DESC
				 LIMIT %d OFFSET %d", $table,
				$user_id,
				$type,
				(int) $limit,
				(int) $offset
			)
		);

		return $results ? array_map( 'intval', $results ) : array();
	}

	/**
	 * Delete all interactions for a pin
	 *
	 * Called when pin is deleted
	 *
	 * @param int $pin_id Pin ID
	 * @return bool True on success
	 */
	public static function delete_pin_interactions( int $pin_id ): bool {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'interactions' );

		$result = $wpdb->delete(
			$table,
			array( 'pin_id' => $pin_id ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Delete all interactions for a user
	 *
	 * Called when user is deleted
	 *
	 * @param int $user_id User ID
	 * @return bool True on success
	 */
	public static function delete_user_interactions( int $user_id ): bool {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'interactions' );

		$result = $wpdb->delete(
			$table,
			array( 'user_id' => $user_id ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Validate input parameters
	 *
	 * @param int    $user_id User ID
	 * @param int    $pin_id Pin ID
	 * @param string $type Interaction type
	 * @return bool True if valid, false otherwise
	 */
	private static function validate_inputs( int $user_id, int $pin_id, string $type ): bool {
		// Validate user ID
		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}

		// Validate pin ID
		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return false;
		}

		// Validate type
		if ( ! is_string( $type ) || empty( $type ) ) {
			return false;
		}

		// Allowed interaction types
		$allowed_types = array( 'like', 'save', 'view', 'comment', 'share', 'repin', 'reaction' );
		if ( ! in_array( $type, $allowed_types, true ) ) {
			return false;
		}

		return true;
	}
}
