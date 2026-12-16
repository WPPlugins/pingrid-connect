<?php
/**
 * Pingrid Database Helpers
 *
 * Provides standardized methods for database operations with proper escaping and schema management.
 *
 * @package Pingrid_Core
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Where a Pingrid table's name comes from.
 *
 * This class used to carry a full set of query builders - insert, update,
 * delete, get_row, get_results, count, caching, index management - and not one
 * of them was ever called: every caller reaches for $wpdb directly, and the
 * schema class has its own table_exists. One of them, get_row, called
 * $wpdb->prepare_sql_for_where(), which does not exist in WordPress or here,
 * so it would have thrown the moment anybody used it.
 *
 * They are gone. What survives is the one method 107 call sites actually use.
 *
 * @since 1.0.0
 */
class Pinpress_Database {

	/**
	 * Get table name with proper WordPress prefix
	 *
	 * @param string $table_name Table name without prefix
	 * @return string Full table name with prefix
	 *
	 * @since 1.0.0
	 */
	public static function get_table_name( $table_name ) {
		global $wpdb;
		return $wpdb->prefix . 'pinpress_' . $table_name;
	}
}
