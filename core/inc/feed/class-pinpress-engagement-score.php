<?php
/**
 * Engagement Score Calculator
 *
 * Calculates time-decayed engagement scores for pins using exponential decay.
 * Scores are used by the feed algorithm to rank content by relevance.
 *
 * @package Pingrid_Core
 * @since 2.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Pinpress_Engagement_Score
 *
 * Handles calculation of engagement scores with time decay.
 */
class Pinpress_Engagement_Score {

	/**
	 * Action weights for scoring.
	 *
	 * @var array
	 */
	private static $weights = array(
		'save'    => 5,
		'repin'   => 4,
		'comment' => 4,
		'like'    => 3,
		'share'   => 3,
		'view'    => 1,
	);

	/**
	 * Decay constant for 7-day half-life.
	 * Lambda = ln(2) / 7 ≈ 0.099
	 *
	 * @var float
	 */
	private static $decay_constant = 0.099;

	/**
	 * Cache TTL in seconds (1 hour).
	 *
	 * @var int
	 */
	private static $cache_ttl = HOUR_IN_SECONDS;

	/**
	 * Get engagement score for a single pin.
	 *
	 * @param int  $pin_id    The pin ID.
	 * @param bool $use_cache Whether to use cached value.
	 * @return float The engagement score.
	 */
	public static function get_score( $pin_id, $use_cache = true ) {
		$pin_id    = absint( $pin_id );
		$cache_key = 'pinpress_engagement_' . $pin_id;

		// Try cache first
		if ( $use_cache ) {
			$cached = get_transient( $cache_key );
			if ( false !== $cached ) {
				return (float) $cached;
			}
		}

		$score = self::calculate_score( $pin_id );

		// Cache the result
		set_transient( $cache_key, $score, self::$cache_ttl );

		return $score;
	}

	/**
	 * Get engagement scores for multiple pins.
	 *
	 * @param array $pin_ids   Array of pin IDs.
	 * @param bool  $use_cache Whether to use cached values.
	 * @return array Associative array of pin_id => score.
	 */
	public static function get_scores_batch( $pin_ids, $use_cache = true ) {
		if ( empty( $pin_ids ) ) {
			return array();
		}

		$pin_ids = array_map( 'absint', $pin_ids );
		$scores  = array();
		$missing = array();

		// Check cache for each pin
		if ( $use_cache ) {
			foreach ( $pin_ids as $pin_id ) {
				$cache_key = 'pinpress_engagement_' . $pin_id;
				$cached    = get_transient( $cache_key );

				if ( false !== $cached ) {
					$scores[ $pin_id ] = (float) $cached;
				} else {
					$missing[] = $pin_id;
				}
			}
		} else {
			$missing = $pin_ids;
		}

		// Calculate scores for missing pins
		if ( ! empty( $missing ) ) {
			$calculated = self::calculate_scores_batch( $missing );

			foreach ( $calculated as $pin_id => $score ) {
				$scores[ $pin_id ] = $score;

				// Cache individual scores
				$cache_key = 'pinpress_engagement_' . $pin_id;
				set_transient( $cache_key, $score, self::$cache_ttl );
			}
		}

		return $scores;
	}

	/**
	 * Calculate engagement score for a single pin.
	 *
	 * @param int $pin_id The pin ID.
	 * @return float The calculated score.
	 */
	private static function calculate_score( $pin_id ) {
		global $wpdb;

		$interactions_table = $wpdb->prefix . 'pinpress_interactions';
		$now                = current_time( 'mysql' );

		// Get all interactions for this pin with timestamps
		$interactions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT interaction_type, created_at
				FROM %i
				WHERE pin_id = %d
				AND interaction_type IN ('like', 'save', 'repin', 'view', 'comment', 'share')", $interactions_table,
				$pin_id
			)
		);

		if ( empty( $interactions ) ) {
			return 0.0;
		}

		$score    = 0.0;
		$now_time = strtotime( $now );

		foreach ( $interactions as $interaction ) {
			$weight        = isset( self::$weights[ $interaction->interaction_type ] )
				? self::$weights[ $interaction->interaction_type ]
				: 1;
			$days_ago      = ( $now_time - strtotime( $interaction->created_at ) ) / DAY_IN_SECONDS;
			$decay_factor  = exp( -self::$decay_constant * $days_ago );
			$score        += $weight * $decay_factor;
		}

		return round( $score, 2 );
	}

	/**
	 * Calculate engagement scores for multiple pins efficiently.
	 *
	 * @param array $pin_ids Array of pin IDs.
	 * @return array Associative array of pin_id => score.
	 */
	private static function calculate_scores_batch( $pin_ids ) {
		global $wpdb;

		if ( empty( $pin_ids ) ) {
			return array();
		}

		$interactions_table = $wpdb->prefix . 'pinpress_interactions';
		$now                = current_time( 'mysql' );
		$now_time           = strtotime( $now );

		// Initialize scores array
		$scores = array_fill_keys( $pin_ids, 0.0 );

		// Create placeholders for IN clause
		$placeholders = implode( ',', array_fill( 0, count( $pin_ids ), '%d' ) );

		// Get all interactions for these pins
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$interactions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pin_id, interaction_type, created_at
				FROM {$interactions_table}
				WHERE pin_id IN ({$placeholders})
				AND interaction_type IN ('like', 'save', 'repin', 'view', 'comment', 'share')",
				...$pin_ids
			)
		);

		if ( empty( $interactions ) ) {
			return $scores;
		}

		// Calculate scores
		foreach ( $interactions as $interaction ) {
			$pin_id        = (int) $interaction->pin_id;
			$weight        = isset( self::$weights[ $interaction->interaction_type ] )
				? self::$weights[ $interaction->interaction_type ]
				: 1;
			$days_ago      = ( $now_time - strtotime( $interaction->created_at ) ) / DAY_IN_SECONDS;
			$decay_factor  = exp( -self::$decay_constant * $days_ago );

			$scores[ $pin_id ] += $weight * $decay_factor;
		}

		// Round all scores
		foreach ( $scores as $pin_id => $score ) {
			$scores[ $pin_id ] = round( $score, 2 );
		}

		return $scores;
	}

	/**
	 * Get trending pins based on recent engagement.
	 *
	 * Excludes pins from private boards unless the user is the board
	 * owner or an accepted collaborator.
	 *
	 * @param int   $limit      Number of pins to return.
	 * @param int   $hours_back Hours to look back for trending (default 48).
	 * @param array $exclude    Pin IDs to exclude.
	 * @param int   $user_id    Current user ID for privacy filtering (default 0).
	 * @return array Array of pin IDs sorted by engagement score.
	 */
	public static function get_trending_pins( $limit = 20, $hours_back = 48, $exclude = array(), $user_id = 0 ) {
		global $wpdb;

		$user_id   = absint( $user_id );
		$cache_key = 'pinpress_trending_' . $limit . '_' . $hours_back . '_' . $user_id;

		// Only use cache if no exclusions
		if ( empty( $exclude ) ) {
			$cached = get_transient( $cache_key );
			if ( false !== $cached ) {
				// Recheck visibility on read: a board made private or a
				// collaborator removed after caching must not leak until the
				// 5-minute transient expires.
				return function_exists( 'pinpress_filter_related_pins_for_viewer' )
					? pinpress_filter_related_pins_for_viewer( (array) $cached, $user_id )
					: $cached;
			}
		}

		$interactions_table = $wpdb->prefix . 'pinpress_interactions';
		$cutoff_time        = gmdate( 'Y-m-d H:i:s', time() - ( $hours_back * HOUR_IN_SECONDS ) );

		// Build exclusion clause
		$exclude_clause = '';
		$exclude_params = array();
		if ( ! empty( $exclude ) ) {
			$exclude              = array_map( 'absint', $exclude );
			$exclude_placeholders = implode( ',', array_fill( 0, count( $exclude ), '%d' ) );
			$exclude_clause       = "AND i.pin_id NOT IN ({$exclude_placeholders})";
			$exclude_params       = $exclude;
		}

		// Build private board exclusion clause
		$privacy_clause = '';
		$privacy_params = array();
		if ( function_exists( 'pinpress_get_restricted_board_ids' ) ) {
			$restricted_boards = pinpress_get_restricted_board_ids( $user_id );
			if ( ! empty( $restricted_boards ) ) {
				$restricted_placeholders = implode( ',', array_fill( 0, count( $restricted_boards ), '%d' ) );
				$privacy_clause          = "AND i.pin_id NOT IN (
					SELECT tr.object_id
					FROM {$wpdb->term_relationships} tr
					INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
					WHERE tt.taxonomy = 'pinpress_board'
					AND tt.term_id IN ({$restricted_placeholders})
				)";
				$privacy_params = array_map( 'absint', $restricted_boards );
			}
		}

		// Get pins with recent engagement, weighted by interaction type
		$all_params = array_merge( array( $cutoff_time ), $exclude_params, $privacy_params, array( $limit ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT i.pin_id,
					SUM(
						CASE i.interaction_type
							WHEN 'save' THEN 5
							WHEN 'repin' THEN 4
							WHEN 'comment' THEN 4
							WHEN 'like' THEN 3
							WHEN 'share' THEN 3
							WHEN 'view' THEN 1
							ELSE 1
						END
						* EXP(-0.099 * TIMESTAMPDIFF(DAY, i.created_at, NOW()))
					) as score
				FROM {$interactions_table} i
				INNER JOIN {$wpdb->posts} p ON i.pin_id = p.ID
				WHERE i.created_at >= %s
				AND i.interaction_type IN ('like', 'save', 'repin', 'view', 'comment', 'share')
				AND p.post_status = 'publish'
				AND p.post_type = 'post'
				{$exclude_clause}
				{$privacy_clause}
				GROUP BY i.pin_id
				ORDER BY score DESC
				LIMIT %d",
				...$all_params // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- spread of a runtime-built list; the sniff counts literal placeholders only
			)
		);

		$pin_ids = array();
		foreach ( $results as $row ) {
			if ( count( $pin_ids ) >= $limit ) {
				break;
			}
			$pin_ids[] = (int) $row->pin_id;
		}

		// Cache only if no exclusions
		if ( empty( $exclude ) ) {
			set_transient( $cache_key, $pin_ids, 5 * MINUTE_IN_SECONDS );
		}

		// Final visibility recheck (publish, password, private board) before
		// returning, so the cached list above is always re-validated on read.
		return function_exists( 'pinpress_filter_related_pins_for_viewer' )
			? pinpress_filter_related_pins_for_viewer( $pin_ids, $user_id )
			: $pin_ids;
	}

	/**
	 * Invalidate cache for a specific pin.
	 *
	 * @param int $pin_id The pin ID.
	 */
	public static function invalidate_cache( $pin_id ) {
		$pin_id = absint( $pin_id );
		delete_transient( 'pinpress_engagement_' . $pin_id );

		// Also invalidate trending cache since it may be affected
		self::invalidate_trending_cache();
	}

	/**
	 * Invalidate trending pins cache.
	 */
	public static function invalidate_trending_cache() {
		global $wpdb;

		// Delete all trending transients
		$wpdb->query(
			"DELETE FROM {$wpdb->options}
			WHERE option_name LIKE '_transient_pinpress_trending_%'
			OR option_name LIKE '_transient_timeout_pinpress_trending_%'"
		);
	}

	/**
	 * Get the weight for an interaction type.
	 *
	 * @param string $type The interaction type.
	 * @return int The weight.
	 */
	public static function get_weight( $type ) {
		return isset( self::$weights[ $type ] ) ? self::$weights[ $type ] : 1;
	}

	/**
	 * Get all weights.
	 *
	 * @return array The weights array.
	 */
	public static function get_weights() {
		return self::$weights;
	}
}
