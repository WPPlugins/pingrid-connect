<?php
/**
 * Pingrid Database Schema Manager
 *
 * Manages creation and maintenance of custom database tables for performance optimization.
 * Replaces meta-based storage with dedicated tables for interactions, relationships, reports,
 * and aggregated statistics.
 *
 * @package Pingrid_Core
 * @since 2.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Class Pinpress_Database_Schema
 *
 * Handles creation and management of custom Pingrid database tables.
 */
class Pinpress_Database_Schema {

	/**
	 * Database version
	 */
	const DB_VERSION = '2.9.1';

	/**
	 * Create all custom Pingrid tables
	 *
	 * @return bool True if all tables were created successfully, false otherwise.
	 */
	public static function create_tables(): bool {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// Existing duplicates must go before the unique index can bite.
		if ( self::table_exists( 'interactions' ) ) {
			self::dedupe_interactions();
		}

		// Create all tables
		self::create_interactions_table();
		self::create_user_relationships_table();
		self::create_reports_table();
		self::create_pin_stats_table();
		self::create_user_stats_table();
		self::create_board_collaborators_table();
		self::create_notifications_table();
		self::create_user_interests_table();
		self::create_conversations_table();
		self::create_messages_table();
		self::create_user_blocks_table();
		self::create_clicks_table();
		self::create_push_subscriptions_table();

		if ( ! self::tables_exist() ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( 'Pingrid: Table creation failed. Last error: ' . $wpdb->last_error ); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate: every one of these sits behind a WP_DEBUG guard and is the only way to report a failure that has no user-facing surface
			}
			return false;
		}

		// Update database version
		update_option( 'pinpress_db_version', self::DB_VERSION );
		return true;
	}

	/**
	 * Display admin notice when database tables are missing.
	 */
	public static function maybe_show_table_error(): void {
		if ( get_option( 'pinpress_db_version' ) === self::DB_VERSION ) {
			return;
		}
		if ( ! self::tables_exist() ) {
			echo '<div class="notice notice-error"><p>Pingrid: Database tables could not be created. Check error log for details.</p></div>';
		}
	}

	/**
	 * Create notifications table
	 *
	 * Stores user notifications for social interactions
	 */
	private static function create_notifications_table() {
		global $wpdb;

		$table_name      = $wpdb->prefix . 'pinpress_notifications';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id bigint(20) UNSIGNED NOT NULL,
			actor_id bigint(20) UNSIGNED NOT NULL,
			type varchar(30) NOT NULL,
			object_type varchar(20) NOT NULL,
			object_id bigint(20) UNSIGNED NOT NULL,
			secondary_object_id bigint(20) UNSIGNED DEFAULT NULL,
			message text DEFAULT NULL,
			is_read tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			read_at datetime DEFAULT NULL,

			PRIMARY KEY (id),
			KEY idx_user_read (user_id, is_read),
			KEY idx_user_created (user_id, created_at),
			KEY idx_type (type),
			KEY idx_actor (actor_id),
			KEY idx_object (object_type, object_id)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Create conversations table
	 *
	 * One row per pair of members. The participants are stored sorted, lowest
	 * ID first, with a unique index across the pair, so a conversation cannot
	 * be created twice by two people opening it at the same moment.
	 *
	 * Read state lives here rather than per message: "everything up to this
	 * time is read" answers the unread badge with one comparison instead of a
	 * row per message per reader.
	 */
	private static function create_conversations_table() {
		global $wpdb;

		$table_name      = Pinpress_Database::get_table_name( 'conversations' );
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_low bigint(20) UNSIGNED NOT NULL,
			user_high bigint(20) UNSIGNED NOT NULL,
			last_message_at datetime DEFAULT NULL,
			last_sender_id bigint(20) UNSIGNED DEFAULT NULL,
			low_read_at datetime DEFAULT NULL,
			high_read_at datetime DEFAULT NULL,
			low_archived tinyint(1) NOT NULL DEFAULT 0,
			high_archived tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,

			PRIMARY KEY (id),
			UNIQUE KEY pair (user_low, user_high),
			KEY idx_low_recent (user_low, last_message_at),
			KEY idx_high_recent (user_high, last_message_at)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Create messages table
	 */
	private static function create_messages_table() {
		global $wpdb;

		$table_name      = Pinpress_Database::get_table_name( 'messages' );
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			conversation_id bigint(20) UNSIGNED NOT NULL,
			sender_id bigint(20) UNSIGNED NOT NULL,
			body text NOT NULL,
			pin_id bigint(20) UNSIGNED DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,

			PRIMARY KEY (id),
			KEY idx_conversation (conversation_id, id),
			KEY idx_sender (sender_id),
			KEY idx_created (created_at)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Create user blocks table
	 *
	 * Blocking ships with messaging rather than after it: opening a channel
	 * between strangers without a way to close it is not something to
	 * release.
	 */
	private static function create_user_blocks_table() {
		global $wpdb;

		$table_name      = Pinpress_Database::get_table_name( 'user_blocks' );
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			blocker_id bigint(20) UNSIGNED NOT NULL,
			blocked_id bigint(20) UNSIGNED NOT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,

			PRIMARY KEY (id),
			UNIQUE KEY blocker_blocked (blocker_id, blocked_id),
			KEY idx_blocked (blocked_id)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Create outbound click table
	 *
	 * One row per click through to a pin's destination. Visitor identity is
	 * a salted daily hash rather than an IP, which is enough to tell repeat
	 * clicks from unique ones without storing anything that identifies a
	 * person or needs a retention policy of its own.
	 */
	private static function create_clicks_table() {
		global $wpdb;

		$table_name      = Pinpress_Database::get_table_name( 'clicks' );
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			pin_id bigint(20) UNSIGNED NOT NULL,
			user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			visitor_hash char(32) NOT NULL DEFAULT '',
			destination_host varchar(190) NOT NULL DEFAULT '',
			is_affiliate tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,

			PRIMARY KEY (id),
			KEY idx_pin_created (pin_id, created_at),
			KEY idx_user (user_id),
			KEY idx_affiliate (is_affiliate, created_at),
			KEY idx_visitor (visitor_hash)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Create the web push subscription table
	 *
	 * One row per browser, not per member: the same person signs up again
	 * from a phone and a laptop and each gets its own endpoint. The endpoint
	 * is the identity, and it is long, so the unique index is over a hash of
	 * it rather than the value itself.
	 *
	 * The p256dh and auth keys are stored even though nothing encrypts a
	 * payload today. They arrive with the subscription and cannot be asked
	 * for again later, so discarding them would mean re-subscribing every
	 * member the day payloads are added.
	 */
	private static function create_push_subscriptions_table() {
		global $wpdb;

		$table_name      = Pinpress_Database::get_table_name( 'push_subscriptions' );
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id bigint(20) UNSIGNED NOT NULL,
			endpoint_hash char(64) NOT NULL,
			endpoint text NOT NULL,
			p256dh varchar(255) NOT NULL DEFAULT '',
			auth varchar(255) NOT NULL DEFAULT '',
			failures smallint(5) UNSIGNED NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			last_seen datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,

			PRIMARY KEY (id),
			UNIQUE KEY idx_endpoint (endpoint_hash),
			KEY idx_user (user_id)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Create user interests table
	 *
	 * Stores user affinity scores for topics, boards, and users
	 * Used by the hybrid feed algorithm for personalization
	 */
	private static function create_user_interests_table() {
		global $wpdb;

		$table_name      = $wpdb->prefix . 'pinpress_user_interests';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id bigint(20) UNSIGNED NOT NULL,
			object_type varchar(20) NOT NULL,
			object_id bigint(20) UNSIGNED NOT NULL,
			affinity_score decimal(10,2) NOT NULL DEFAULT 0,
			interaction_count int(11) UNSIGNED NOT NULL DEFAULT 0,
			last_interaction datetime NOT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,

			PRIMARY KEY (id),
			UNIQUE KEY user_object (user_id, object_type, object_id),
			KEY idx_user_affinity (user_id, affinity_score),
			KEY idx_user_type (user_id, object_type),
			KEY idx_last_interaction (last_interaction)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Create board collaborators table
	 *
	 * Stores collaborative board permissions and invitations
	 */
	private static function create_board_collaborators_table() {
		global $wpdb;

		$table_name      = $wpdb->prefix . 'pinpress_board_collaborators';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			board_id bigint(20) UNSIGNED NOT NULL,
			user_id bigint(20) UNSIGNED NOT NULL,
			role varchar(20) NOT NULL DEFAULT 'contributor',
			invited_by bigint(20) UNSIGNED DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

			PRIMARY KEY (id),
			UNIQUE KEY board_user (board_id, user_id),
			KEY idx_user (user_id),
			KEY idx_board (board_id),
			KEY idx_status (status)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Create interactions table
	 *
	 * Stores all user-to-pin interactions (likes, saves, views)
	 * Replaces serialized arrays in usermeta
	 */
	private static function create_interactions_table() {
		global $wpdb;

		$table_name = Pinpress_Database::get_table_name( 'interactions' );
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id bigint(20) UNSIGNED NOT NULL,
			pin_id bigint(20) UNSIGNED NOT NULL,
			interaction_type varchar(20) NOT NULL,
			board_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			reaction varchar(20) DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,

			PRIMARY KEY (id),
			UNIQUE KEY user_pin_type_board (user_id, pin_id, interaction_type, board_id),
			KEY idx_pin_id (pin_id),
			KEY idx_created_at (created_at),
			KEY idx_user_type (user_id, interaction_type),
			KEY idx_pin_type (pin_id, interaction_type),
			KEY idx_pin_reaction (pin_id, reaction)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Collapse duplicate interactions and stop new ones appearing.
	 *
	 * The unique index on the interactions table covers board_id, which was
	 * nullable. MySQL treats NULLs in a unique index as distinct, so every
	 * interaction that leaves board_id empty -- likes, comments, shares --
	 * slipped past it, and the REPLACE INTO in the adapter behaved as a plain
	 * INSERT. Sites could accumulate several rows for one like.
	 *
	 * Existing duplicates are collapsed to the earliest row, then board_id
	 * becomes NOT NULL DEFAULT 0 so the index does its job.
	 *
	 * @return void
	 */
	private static function dedupe_interactions(): void {
		global $wpdb;

		$table = Pinpress_Database::get_table_name( 'interactions' );

		// Keep the earliest row of each duplicate group.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			"DELETE later FROM {$table} AS later
			 INNER JOIN {$table} AS keeper
			 ON later.user_id = keeper.user_id
			 AND later.pin_id = keeper.pin_id
			 AND later.interaction_type = keeper.interaction_type
			 AND ( later.board_id <=> keeper.board_id )
			 AND later.id > keeper.id"
		);

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			"UPDATE {$table} SET board_id = 0 WHERE board_id IS NULL"
		);
	}

	/**
	 * Create user relationships table
	 *
	 * Stores follower/following relationships between users
	 * Replaces serialized arrays in usermeta
	 */
	private static function create_user_relationships_table() {
		global $wpdb;

		$table_name = Pinpress_Database::get_table_name( 'user_relationships' );
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			follower_id bigint(20) UNSIGNED NOT NULL,
			following_id bigint(20) UNSIGNED NOT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,

			PRIMARY KEY (id),
			UNIQUE KEY unique_relationship (follower_id, following_id),
			KEY follower_id (follower_id),
			KEY following_id (following_id),
			KEY created_at (created_at)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Create reports table
	 *
	 * Stores content reports with full details
	 * Replaces serialized array in postmeta
	 */
	private static function create_reports_table() {
		global $wpdb;

		$table_name = Pinpress_Database::get_table_name( 'reports' );
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			pin_id bigint(20) UNSIGNED NOT NULL,
			user_id bigint(20) UNSIGNED NOT NULL,
			target_type varchar(20) NOT NULL DEFAULT 'pin',
			report_type varchar(50) NOT NULL,
			report_details text DEFAULT NULL,
			ip_address varchar(45) DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			reviewed_by bigint(20) UNSIGNED DEFAULT NULL,
			reviewed_at datetime DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,

			PRIMARY KEY (id),
			KEY pin_id (pin_id),
			KEY user_id (user_id),
			KEY status (status),
			KEY target_status (target_type, status),
			KEY created_at (created_at),
			KEY pin_status (pin_id, status)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );

		// dbDelta is unreliable for adding columns to existing tables — explicit ALTER for upgraders.
		$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}", 0 );
		if ( is_array( $cols ) && ! in_array( 'target_type', $cols, true ) ) {
			$wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN target_type varchar(20) NOT NULL DEFAULT 'pin' AFTER user_id" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE {$table_name} ADD KEY target_status (target_type, status)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Create pin stats table
	 *
	 * Stores aggregated statistics for pins (likes, saves, views, etc.)
	 * Replaces multiple postmeta entries
	 */
	private static function create_pin_stats_table() {
		global $wpdb;

		$table_name = Pinpress_Database::get_table_name( 'pin_stats' );
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			pin_id bigint(20) UNSIGNED NOT NULL,
			view_count bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			like_count bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			save_count bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			share_count bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			comment_count bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			report_count bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			trending_score decimal(10,4) NOT NULL DEFAULT 0,
			last_interacted_at datetime DEFAULT NULL,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

			PRIMARY KEY (pin_id),
			KEY trending_score (trending_score),
			KEY like_count (like_count),
			KEY view_count (view_count),
			KEY last_interacted_at (last_interacted_at)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Create user stats table
	 *
	 * Stores aggregated statistics for users
	 * Replaces multiple usermeta entries
	 */
	private static function create_user_stats_table() {
		global $wpdb;

		$table_name = Pinpress_Database::get_table_name( 'user_stats' );
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			user_id bigint(20) UNSIGNED NOT NULL,
			pins_created bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			pins_liked bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			pins_saved bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			follower_count bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			following_count bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			boards_count bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			total_pin_views bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			total_pin_likes bigint(20) UNSIGNED NOT NULL DEFAULT 0,
			engagement_rate decimal(10,4) DEFAULT NULL,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

			PRIMARY KEY (user_id),
			KEY follower_count (follower_count),
			KEY pins_created (pins_created),
			KEY engagement_rate (engagement_rate)
		) ENGINE=InnoDB {$charset_collate};";

		dbDelta( $sql );
	}

	/**
	 * Drop all custom Pingrid tables
	 *
	 * Used during plugin uninstallation
	 */
	public static function drop_tables() {
		global $wpdb;

		$tables = array(
			'interactions',
			'user_relationships',
			'reports',
			'pin_stats',
			'user_stats',
			'board_collaborators',
			'notifications',
			'user_interests',
			'conversations',
			'messages',
			'user_blocks',
			'clicks',
		);

		foreach ( $tables as $table ) {
			$table_name = Pinpress_Database::get_table_name( $table );
			$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		delete_option( 'pinpress_db_version' );
	}

	/**
	 * Whether one Pingrid table is present.
	 *
	 * @param string $table Table name without the prefix.
	 * @return bool
	 */
	public static function table_exists( string $table ): bool {
		global $wpdb;

		$table_name = Pinpress_Database::get_table_name( $table );

		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Whether every Pingrid table is present.
	 *
	 * @return bool
	 */
	public static function tables_exist() {
		global $wpdb;

		$tables = array(
			'interactions',
			'user_relationships',
			'reports',
			'pin_stats',
			'user_stats',
			'board_collaborators',
			'notifications',
			'user_interests',
			'conversations',
			'messages',
			'user_blocks',
			'clicks',
			'push_subscriptions',
		);

		foreach ( $tables as $table ) {
			$table_name = Pinpress_Database::get_table_name( $table );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				return false;
			}
		}

		return true;
	}

	/**
	 * Get database version
	 */
	public static function get_db_version() {
		return get_option( 'pinpress_db_version', '0.0.0' );
	}

	/**
	 * Check if database needs upgrade
	 */
	public static function needs_upgrade() {
		return version_compare( self::get_db_version(), self::DB_VERSION, '<' );
	}
}

add_action( 'admin_notices', array( 'Pinpress_Database_Schema', 'maybe_show_table_error' ) );
