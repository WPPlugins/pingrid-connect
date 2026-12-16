<?php
/**
 * Pingrid Reports Adapter
 *
 * Handles all CRUD operations for content reports.
 * Replaces serialized array storage in postmeta with dedicated table.
 *
 * @package Pingrid_Core
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Class Pinpress_Reports_Adapter
 *
 * Provides methods to manage content reports.
 */
class Pinpress_Reports_Adapter {

	/**
	 * Valid report types
	 *
	 * @var array
	 */
	private static $valid_types = array( 'spam', 'inappropriate', 'copyright', 'harassment', 'other' );

	/**
	 * Duplicate-report cooldown in seconds.
	 *
	 * A report by the same user against the same target with the same type
	 * is rejected if another such report was created within this window.
	 * Prevents spam-clicking the report button.
	 *
	 * @var int
	 */
	private const DUPLICATE_COOLDOWN_SECONDS = 60;

	/**
	 * Valid report statuses
	 *
	 * @var array
	 */
	private static $valid_statuses = array( 'pending', 'reviewed', 'dismissed', 'actioned' );

	/**
	 * Add content report
	 *
	 * @param int    $pin_id Target ID — pin ID for pin reports, message ID for message reports.
	 * @param int    $user_id User ID of reporter
	 * @param string $type Report type / reason: 'spam', 'inappropriate', 'copyright', 'harassment', 'other'
	 * @param string $details Report details (optional)
	 * @param string $target_type What kind of target the report is about: 'pin' (default) or 'message'.
	 * @return int|bool Report ID on success, false on failure
	 */
	public static function add_report( int $pin_id, int $user_id, string $type, ?string $details = null, string $target_type = 'pin' ) {
		global $wpdb;

		// Validate inputs
		if ( ! self::validate_report_inputs( $pin_id, $user_id, $type ) ) {
			return false;
		}

		// Whitelist target_type so callers can't write arbitrary strings.
		$target_type = in_array( $target_type, array( 'pin', 'message' ), true ) ? $target_type : 'pin';

		$table = Pinpress_Database::get_table_name( 'reports' );

		// Reject duplicate reports within the cooldown window.
		// Same reporter + same target (pin_id + target_type) + same type within DUPLICATE_COOLDOWN_SECONDS = blocked.
		$recent = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE pin_id = %d AND user_id = %d AND report_type = %s AND target_type = %s AND created_at > DATE_SUB( NOW(), INTERVAL %d SECOND ) LIMIT 1", $table, // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$pin_id,
				$user_id,
				$type,
				$target_type,
				self::DUPLICATE_COOLDOWN_SECONDS
			)
		);

		if ( $recent ) {
			return false;
		}

		// Get IP address
		$ip_address = self::get_client_ip();

		// Prepare data
		$data = array(
			'pin_id'        => (int) $pin_id,
			'user_id'       => (int) $user_id,
			'target_type'   => $target_type,
			'report_type'   => sanitize_text_field( $type ),
			'report_details' => $details ? sanitize_textarea_field( $details ) : null,
			'ip_address'    => $ip_address,
			'status'        => 'pending',
			'created_at'    => current_time( 'mysql' ),
		);

		$format = array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s' );

		// Insert report
		$result = $wpdb->insert( $table, $data, $format );

		if ( false === $result ) {
			return false;
		}

		// Return the inserted report ID
		return $wpdb->insert_id;
	}

	/**
	 * Check whether the same user recently reported the same target with the same type.
	 *
	 * Used by callers to surface a friendly "you already reported this" message
	 * instead of a generic failure when add_report() returns false.
	 *
	 * @param int    $pin_id Target ID (pin or, for messaging, message ID).
	 * @param int    $user_id Reporter user ID.
	 * @param string $type Report type / reason.
	 * @param string $target_type 'pin' (default) or 'message'.
	 * @return bool True if a duplicate exists within the cooldown window.
	 */
	public static function has_recent_report( int $pin_id, int $user_id, string $type, string $target_type = 'pin' ): bool {
		global $wpdb;

		$target_type = in_array( $target_type, array( 'pin', 'message' ), true ) ? $target_type : 'pin';
		$table       = Pinpress_Database::get_table_name( 'reports' );

		$recent = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE pin_id = %d AND user_id = %d AND report_type = %s AND target_type = %s AND created_at > DATE_SUB( NOW(), INTERVAL %d SECOND ) LIMIT 1", $table, // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$pin_id,
				$user_id,
				$type,
				$target_type,
				self::DUPLICATE_COOLDOWN_SECONDS
			)
		);

		return ! empty( $recent );
	}

	/**
	 * Get the duplicate-report cooldown window, in seconds.
	 *
	 * @return int
	 */
	public static function duplicate_cooldown_seconds(): int {
		return self::DUPLICATE_COOLDOWN_SECONDS;
	}

	/**
	 * Get report by ID
	 *
	 * @param int $report_id Report ID
	 * @return object|null Report object or null if not found
	 */
	public static function get_report( int $report_id ): ?object {
		global $wpdb;

		if ( ! is_int( $report_id ) || $report_id <= 0 ) {
			return null;
		}

		$table = Pinpress_Database::get_table_name( 'reports' );

		$result = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id = %d", $table,
				$report_id
			)
		);

		return $result;
	}

	/**
	 * Get reports for a pin
	 *
	 * @param int    $pin_id Pin ID
	 * @param string $status Report status (optional)
	 * @param int    $limit Number of results
	 * @param int    $offset Offset for pagination
	 * @return array Array of report objects
	 */
	public static function get_pin_reports( int $pin_id, ?string $status = null, int $limit = 100, int $offset = 0 ): array {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'reports' );

		if ( $status ) {
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM %i
					 WHERE pin_id = %d AND status = %s
					 ORDER BY created_at DESC
					 LIMIT %d OFFSET %d", $table,
					$pin_id,
					$status,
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
	 * Get reports by user
	 *
	 * @param int    $user_id User ID (reporter)
	 * @param int    $limit Number of results
	 * @param int    $offset Offset for pagination
	 * @return array Array of report objects
	 */
	public static function get_user_reports( int $user_id, int $limit = 100, int $offset = 0 ): array {
		global $wpdb;

		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'reports' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE user_id = %d
				 ORDER BY created_at DESC
				 LIMIT %d OFFSET %d", $table,
				$user_id,
				(int) $limit,
				(int) $offset
			)
		);

		return $results ? $results : array();
	}

	/**
	 * Get reports with specific status
	 *
	 * Used for moderation queue
	 *
	 * @param string $status Report status
	 * @param int    $limit Number of results
	 * @param int    $offset Offset for pagination
	 * @return array Array of report objects
	 */
	public static function get_reports_by_status( string $status, int $limit = 50, int $offset = 0 ): array {
		global $wpdb;

		if ( ! in_array( $status, self::$valid_statuses, true ) ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'reports' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE status = %s
				 ORDER BY created_at ASC
				 LIMIT %d OFFSET %d", $table,
				$status,
				(int) $limit,
				(int) $offset
			)
		);

		return $results ? $results : array();
	}

	/**
	 * Get reports by type
	 *
	 * @param string $type Report type
	 * @param int    $limit Number of results
	 * @return array Array of report objects
	 */
	public static function get_reports_by_type( string $type, int $limit = 100 ): array {
		global $wpdb;

		if ( ! in_array( $type, self::$valid_types, true ) ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'reports' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE report_type = %s
				 ORDER BY created_at DESC
				 LIMIT %d", $table,
				$type,
				(int) $limit
			)
		);

		return $results ? $results : array();
	}

	/**
	 * Count reports for a pin
	 *
	 * @param int    $pin_id Pin ID
	 * @param string $status Report status (optional)
	 * @return int Report count
	 */
	public static function count_pin_reports( int $pin_id, ?string $status = null ): int {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return 0;
		}

		$table = Pinpress_Database::get_table_name( 'reports' );

		if ( $status ) {
			$result = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					 WHERE pin_id = %d AND status = %s", $table,
					$pin_id,
					$status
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
	 * Count reports by status
	 *
	 * @param string $status Report status (optional)
	 * @return int Report count
	 */
	public static function count_reports_by_status( ?string $status = null ): int {
		global $wpdb;

		$table = Pinpress_Database::get_table_name( 'reports' );

		if ( $status ) {
			if ( ! in_array( $status, self::$valid_statuses, true ) ) {
				return 0;
			}

			$result = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					 WHERE status = %s", $table,
					$status
				)
			);
		} else {
			$result = $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}

		return (int) $result;
	}

	/**
	 * Update report status
	 *
	 * @param int    $report_id Report ID
	 * @param string $status New status
	 * @param int    $reviewed_by User ID of moderator (optional)
	 * @return bool True on success
	 */
	public static function update_report_status( int $report_id, string $status, ?int $reviewed_by = null ): bool {
		global $wpdb;

		if ( ! is_int( $report_id ) || $report_id <= 0 ) {
			return false;
		}

		if ( ! in_array( $status, self::$valid_statuses, true ) ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'reports' );

		$data = array(
			'status'      => $status,
			'reviewed_at' => current_time( 'mysql' ),
		);

		$format = array( '%s', '%s' );

		if ( $reviewed_by ) {
			$data['reviewed_by'] = (int) $reviewed_by;
			$format[]            = '%d';
		}

		$where = array( 'id' => $report_id );
		$where_format = array( '%d' );

		$result = $wpdb->update( $table, $data, $where, $format, $where_format );

		return false !== $result;
	}

	/**
	 * Delete a report
	 *
	 * @param int $report_id Report ID
	 * @return bool True on success
	 */
	public static function delete_report( int $report_id ): bool {
		global $wpdb;

		if ( ! is_int( $report_id ) || $report_id <= 0 ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'reports' );

		$result = $wpdb->delete(
			$table,
			array( 'id' => $report_id ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Delete all reports for a pin
	 *
	 * Called when pin is deleted
	 *
	 * @param int $pin_id Pin ID
	 * @return bool True on success
	 */
	public static function delete_pin_reports( int $pin_id ): bool {
		global $wpdb;

		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return false;
		}

		$table = Pinpress_Database::get_table_name( 'reports' );

		$result = $wpdb->delete(
			$table,
			array( 'pin_id' => $pin_id ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Get reports requiring action
	 *
	 * Returns reports that are pending or reviewed but not actioned
	 *
	 * @param int $limit Number of results
	 * @return array Array of report objects
	 */
	public static function get_reports_requiring_action( int $limit = 50 ): array {
		global $wpdb;

		$table = Pinpress_Database::get_table_name( 'reports' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE status IN ('pending', 'reviewed')
				 ORDER BY created_at ASC
				 LIMIT %d", $table,
				(int) $limit
			)
		);

		return $results ? $results : array();
	}

	/**
	 * Get reports by date range
	 *
	 * @param string $start_date Start date (YYYY-MM-DD)
	 * @param string $end_date End date (YYYY-MM-DD)
	 * @param int    $limit Number of results
	 * @return array Array of report objects
	 */
	public static function get_reports_by_date_range( string $start_date, string $end_date, int $limit = 500 ): array {
		global $wpdb;

		if ( ! self::is_valid_date( $start_date ) || ! self::is_valid_date( $end_date ) ) {
			return array();
		}

		$table = Pinpress_Database::get_table_name( 'reports' );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE DATE(created_at) BETWEEN %s AND %s
				 ORDER BY created_at DESC
				 LIMIT %d", $table,
				$start_date,
				$end_date,
				(int) $limit
			)
		);

		return $results ? $results : array();
	}

	/**
	 * Get report statistics
	 *
	 * @return object Report statistics with counts by type and status
	 */
	public static function get_report_stats(): object {
		global $wpdb;

		$table = Pinpress_Database::get_table_name( 'reports' );

		$stats = new stdClass();

		// Total reports
		$stats->total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );

		// Reports by status
		$stats->by_status = $wpdb->get_results(
			"SELECT status, COUNT(*) as count FROM {$table}
			 GROUP BY status"
		);

		// Reports by type
		$stats->by_type = $wpdb->get_results(
			"SELECT report_type, COUNT(*) as count FROM {$table}
			 GROUP BY report_type"
		);

		// Reports in last 7 days
		$stats->last_7_days = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$table}
			 WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)"
		);

		return $stats;
	}

	/**
	 * Validate report input parameters
	 *
	 * @param int    $pin_id Pin ID
	 * @param int    $user_id User ID
	 * @param string $type Report type
	 * @return bool True if valid, false otherwise
	 */
	private static function validate_report_inputs( int $pin_id, int $user_id, string $type ): bool {
		// Validate pin ID
		if ( ! is_int( $pin_id ) || $pin_id <= 0 ) {
			return false;
		}

		// Validate user ID
		if ( ! is_int( $user_id ) || $user_id <= 0 ) {
			return false;
		}

		// Validate type
		if ( ! in_array( $type, self::$valid_types, true ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Get client IP address
	 *
	 * @return string Client IP address
	 */
	private static function get_client_ip(): string {
		/*
		 * Delegate to the engine's resolver. This used to read HTTP_CLIENT_IP
		 * and HTTP_X_FORWARDED_FOR *ahead* of REMOTE_ADDR, and both are set by
		 * the client - so anyone could vary one header per request and walk
		 * straight past the per-IP report rate limit. The shared resolver only
		 * honours proxy headers a site has explicitly allow-listed through the
		 * pinpress_trusted_ip_headers filter.
		 */
		if ( function_exists( 'pinpress_get_client_ip' ) ) {
			$ip = (string) pinpress_get_client_ip();

			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}

		$ip = isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';

		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
	}

	/**
	 * Validate date format
	 *
	 * @param string $date Date string (YYYY-MM-DD)
	 * @return bool True if valid date format
	 */
	private static function is_valid_date( string $date ): bool {
		return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date );
	}
}
