<?php
/**
 * Pingrid Collaborators Adapter
 *
 * Handles collaborative board functionality - inviting users to boards,
 * managing permissions, and checking access.
 *
 * @package Pingrid_Core
 * @since 2.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Pinpress_Collaborators_Adapter
 */
class Pinpress_Collaborators_Adapter {

	/**
	 * Table name.
	 *
	 * @var string
	 */
	private static $table_name = 'pinpress_board_collaborators';

	/**
	 * Collaborator roles.
	 */
	const ROLE_VIEWER      = 'viewer';      // Can view private board
	const ROLE_CONTRIBUTOR = 'contributor'; // Can add/remove own pins
	const ROLE_ADMIN       = 'admin';       // Can manage board settings and collaborators

	/**
	 * Invitation statuses.
	 */
	const STATUS_PENDING  = 'pending';
	const STATUS_ACCEPTED = 'accepted';
	const STATUS_DECLINED = 'declined';

	/**
	 * Get the full table name with prefix.
	 *
	 * @return string
	 */
	public static function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::$table_name;
	}

	/**
	 * Create the collaborators table.
	 *
	 * Called during plugin activation.
	 */
	public static function create_table(): void {
		global $wpdb;

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE IF NOT EXISTS {$table_name} (
			id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
			board_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			role VARCHAR(20) DEFAULT 'contributor',
			invited_by BIGINT UNSIGNED,
			status VARCHAR(20) DEFAULT 'pending',
			created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			UNIQUE KEY board_user (board_id, user_id),
			INDEX idx_user (user_id),
			INDEX idx_board (board_id),
			INDEX idx_status (status)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Add a collaborator to a board.
	 *
	 * @param int    $board_id   Board term ID.
	 * @param int    $user_id    User ID to add.
	 * @param string $role       Role (viewer, contributor, admin).
	 * @param int    $invited_by User ID who sent the invitation.
	 * @return int|false Insert ID or false on failure.
	 */
	public static function add_collaborator( int $board_id, int $user_id, string $role = 'contributor', int $invited_by = 0 ) {
		global $wpdb;

		// Validate inputs
		if ( ! $board_id || ! $user_id ) {
			return false;
		}

		// Validate role
		$valid_roles = array( self::ROLE_VIEWER, self::ROLE_CONTRIBUTOR, self::ROLE_ADMIN );
		if ( ! in_array( $role, $valid_roles, true ) ) {
			$role = self::ROLE_CONTRIBUTOR;
		}

		// Check if board exists
		$board = get_term( $board_id, 'pinpress_board' );
		if ( ! $board || is_wp_error( $board ) ) {
			return false;
		}

		// Check if user exists
		if ( ! get_userdata( $user_id ) ) {
			return false;
		}

		// Can't add board owner as collaborator
		$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
		if ( $owner_id === $user_id ) {
			return false;
		}

		$table = self::get_table_name();

		// Use INSERT ... ON DUPLICATE KEY UPDATE
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (board_id, user_id, role, invited_by, status, created_at)
				 VALUES (%d, %d, %s, %d, %s, %s)
				 ON DUPLICATE KEY UPDATE role = VALUES(role), invited_by = VALUES(invited_by), status = %s, updated_at = %s", $table,
				$board_id,
				$user_id,
				$role,
				$invited_by ?: get_current_user_id(),
				self::STATUS_PENDING,
				current_time( 'mysql' ),
				self::STATUS_PENDING,
				current_time( 'mysql' )
			)
		);

		if ( false === $result ) {
			return false;
		}

		/**
		 * Fires after a collaborator is invited to a board.
		 *
		 * @param int    $board_id   The board ID.
		 * @param int    $user_id    The invited user ID.
		 * @param string $role       The role assigned.
		 * @param int    $invited_by The inviting user ID.
		 */
		do_action( 'pinpress_collaborator_invited', $board_id, $user_id, $role, $invited_by );

		return $wpdb->insert_id ?: true;
	}

	/**
	 * Remove a collaborator from a board.
	 *
	 * @param int $board_id Board term ID.
	 * @param int $user_id  User ID to remove.
	 * @return bool True on success.
	 */
	public static function remove_collaborator( int $board_id, int $user_id ): bool {
		global $wpdb;

		$table = self::get_table_name();

		$result = $wpdb->delete(
			$table,
			array(
				'board_id' => $board_id,
				'user_id'  => $user_id,
			),
			array( '%d', '%d' )
		);

		if ( $result ) {
			/**
			 * Fires after a collaborator is removed from a board.
			 *
			 * @param int $board_id The board ID.
			 * @param int $user_id  The removed user ID.
			 */
			do_action( 'pinpress_collaborator_removed', $board_id, $user_id );
		}

		return false !== $result;
	}

	/**
	 * Update collaborator role.
	 *
	 * @param int    $board_id Board term ID.
	 * @param int    $user_id  User ID.
	 * @param string $role     New role.
	 * @return bool True on success.
	 */
	public static function update_role( int $board_id, int $user_id, string $role ): bool {
		global $wpdb;

		$valid_roles = array( self::ROLE_VIEWER, self::ROLE_CONTRIBUTOR, self::ROLE_ADMIN );
		if ( ! in_array( $role, $valid_roles, true ) ) {
			return false;
		}

		$table = self::get_table_name();

		$result = $wpdb->update(
			$table,
			array( 'role' => $role ),
			array(
				'board_id' => $board_id,
				'user_id'  => $user_id,
			),
			array( '%s' ),
			array( '%d', '%d' )
		);

		return false !== $result;
	}

	/**
	 * Accept a collaboration invitation.
	 *
	 * @param int $board_id Board term ID.
	 * @param int $user_id  User ID accepting.
	 * @return bool True on success.
	 */
	public static function accept_invitation( int $board_id, int $user_id ): bool {
		global $wpdb;

		$table = self::get_table_name();

		$result = $wpdb->update(
			$table,
			array( 'status' => self::STATUS_ACCEPTED ),
			array(
				'board_id' => $board_id,
				'user_id'  => $user_id,
				'status'   => self::STATUS_PENDING,
			),
			array( '%s' ),
			array( '%d', '%d', '%s' )
		);

		if ( $result ) {
			/**
			 * Fires after a user accepts a board collaboration invitation.
			 *
			 * @param int $board_id The board ID.
			 * @param int $user_id  The user ID.
			 */
			do_action( 'pinpress_collaboration_accepted', $board_id, $user_id );
		}

		return false !== $result && $result > 0;
	}

	/**
	 * Decline a collaboration invitation.
	 *
	 * @param int $board_id Board term ID.
	 * @param int $user_id  User ID declining.
	 * @return bool True on success.
	 */
	public static function decline_invitation( int $board_id, int $user_id ): bool {
		global $wpdb;

		$table = self::get_table_name();

		$result = $wpdb->update(
			$table,
			array( 'status' => self::STATUS_DECLINED ),
			array(
				'board_id' => $board_id,
				'user_id'  => $user_id,
				'status'   => self::STATUS_PENDING,
			),
			array( '%s' ),
			array( '%d', '%d', '%s' )
		);

		return false !== $result;
	}

	/**
	 * Check if user is a collaborator on a board.
	 *
	 * @param int  $board_id      Board term ID.
	 * @param int  $user_id       User ID.
	 * @param bool $accepted_only Only count accepted collaborations.
	 * @return bool True if collaborator.
	 */
	public static function is_collaborator( int $board_id, int $user_id, bool $accepted_only = true ): bool {
		global $wpdb;

		$table = self::get_table_name();

		$status_clause = $accepted_only ? "AND status = '" . self::STATUS_ACCEPTED . "'" : '';

		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table}
				 WHERE board_id = %d AND user_id = %d {$status_clause}",
				$board_id,
				$user_id
			)
		);

		return (int) $result > 0;
	}

	/**
	 * Get collaborator role for a board.
	 *
	 * @param int $board_id Board term ID.
	 * @param int $user_id  User ID.
	 * @return string|false Role or false if not a collaborator.
	 */
	public static function get_role( int $board_id, int $user_id ) {
		global $wpdb;

		$table = self::get_table_name();

		return $wpdb->get_var(
			$wpdb->prepare(
				"SELECT role FROM %i
				 WHERE board_id = %d AND user_id = %d AND status = %s", $table,
				$board_id,
				$user_id,
				self::STATUS_ACCEPTED
			)
		);
	}

	/**
	 * Get all collaborators for a board.
	 *
	 * @param int    $board_id Board term ID.
	 * @param string $status   Filter by status (optional).
	 * @return array Array of collaborator objects.
	 */
	public static function get_board_collaborators( int $board_id, ?string $status = null ): array {
		global $wpdb;

		$table = self::get_table_name();

		$status_clause = '';
		if ( $status ) {
			$status_clause = $wpdb->prepare( ' AND status = %s', $status );
		}

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE board_id = %d {$status_clause}
				 ORDER BY created_at DESC",
				$board_id
			)
		);

		return $results ?: array();
	}

	/**
	 * Get boards where user is a collaborator.
	 *
	 * @param int    $user_id User ID.
	 * @param string $status  Filter by status (optional).
	 * @return array Array of board IDs.
	 */
	public static function get_user_collaborative_boards( int $user_id, ?string $status = null ): array {
		global $wpdb;

		$table = self::get_table_name();

		$status_clause = '';
		if ( $status ) {
			$status_clause = $wpdb->prepare( ' AND status = %s', $status );
		}

		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT board_id FROM {$table}
				 WHERE user_id = %d {$status_clause}
				 ORDER BY created_at DESC",
				$user_id
			)
		);

		return $results ? array_map( 'intval', $results ) : array();
	}

	/**
	 * Get pending invitations for a user.
	 *
	 * @param int $user_id User ID.
	 * @return array Array of invitation objects.
	 */
	public static function get_pending_invitations( int $user_id ): array {
		global $wpdb;

		$table = self::get_table_name();

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE user_id = %d AND status = %s
				 ORDER BY created_at DESC", $table,
				$user_id,
				self::STATUS_PENDING
			)
		);
	}

	/**
	 * Check if user can add pins to a board.
	 *
	 * @param int $user_id  User ID.
	 * @param int $board_id Board term ID.
	 * @return bool True if user can add pins.
	 */
	public static function can_add_to_board( int $user_id, int $board_id ): bool {
		// Board owner can always add
		$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
		if ( $owner_id === $user_id ) {
			return true;
		}

		// Check collaborator permissions
		$role = self::get_role( $board_id, $user_id );
		if ( ! $role ) {
			return false;
		}

		// Contributors and admins can add pins
		return in_array( $role, array( self::ROLE_CONTRIBUTOR, self::ROLE_ADMIN ), true );
	}

	/**
	 * Check if user can manage board settings.
	 *
	 * @param int $user_id  User ID.
	 * @param int $board_id Board term ID.
	 * @return bool True if user can manage settings.
	 */
	public static function can_manage_board( int $user_id, int $board_id ): bool {
		// Board owner can always manage
		$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
		if ( $owner_id === $user_id ) {
			return true;
		}

		// Check for admin role
		$role = self::get_role( $board_id, $user_id );
		return self::ROLE_ADMIN === $role;
	}

	/**
	 * Check if user can view a board.
	 *
	 * @param int $user_id  User ID.
	 * @param int $board_id Board term ID.
	 * @return bool True if user can view.
	 */
	public static function can_view_board( int $user_id, int $board_id ): bool {
		// Check if board is public
		$privacy = get_term_meta( $board_id, '_pinpress_privacy', true );
		if ( 'private' !== $privacy ) {
			return true;
		}

		// Board owner can always view
		$owner_id = (int) get_term_meta( $board_id, '_pinpress_owner_id', true );
		if ( $owner_id === $user_id ) {
			return true;
		}

		// Any collaborator role can view
		return self::is_collaborator( $board_id, $user_id, true );
	}

	/**
	 * Count collaborators for a board.
	 *
	 * @param int $board_id Board term ID.
	 * @return int Number of collaborators.
	 */
	public static function count_collaborators( int $board_id ): int {
		global $wpdb;

		$table = self::get_table_name();

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE board_id = %d AND status = %s", $table,
				$board_id,
				self::STATUS_ACCEPTED
			)
		);
	}

	/**
	 * Delete all collaborations for a board.
	 *
	 * Called when a board is deleted.
	 *
	 * @param int $board_id Board term ID.
	 * @return bool True on success.
	 */
	public static function delete_board_collaborations( int $board_id ): bool {
		global $wpdb;

		$table = self::get_table_name();

		return false !== $wpdb->delete(
			$table,
			array( 'board_id' => $board_id ),
			array( '%d' )
		);
	}

	/**
	 * Delete all collaborations for a user.
	 *
	 * Called when a user is deleted.
	 *
	 * @param int $user_id User ID.
	 * @return bool True on success.
	 */
	public static function delete_user_collaborations( int $user_id ): bool {
		global $wpdb;

		$table = self::get_table_name();

		return false !== $wpdb->delete(
			$table,
			array( 'user_id' => $user_id ),
			array( '%d' )
		);
	}
}
