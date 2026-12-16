<?php
/**
 * Interest Tracking Hooks
 *
 * Listens to user interaction actions and records interest signals
 * for feed personalization.
 *
 * @package Pingrid_Core
 * @since 2.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Pinpress_Interest_Hooks
 *
 * Registers hooks that track user interests based on their actions.
 */
class Pinpress_Interest_Hooks {

	/**
	 * Initialize the hooks.
	 */
	public static function init() {
		// Pin interactions
		add_action( 'pinpress_pin_liked', array( __CLASS__, 'on_pin_liked' ), 10, 2 );
		add_action( 'pinpress_pin_saved', array( __CLASS__, 'on_pin_saved' ), 10, 2 );
		add_action( 'pinpress_pin_repinned', array( __CLASS__, 'on_pin_repinned' ), 10, 3 );

		// User interactions
		add_action( 'pinpress_user_followed', array( __CLASS__, 'on_user_followed' ), 10, 2 );

		// Board interactions
		add_action( 'pinpress_board_followed', array( __CLASS__, 'on_board_followed' ), 10, 2 );

		// Comment and share interactions
		add_action( 'pinpress_pin_commented', array( __CLASS__, 'on_pin_commented' ), 10, 2 );
		add_action( 'pinpress_pin_shared', array( __CLASS__, 'on_pin_shared' ), 10, 2 );

		// Cache invalidation hooks
		add_action( 'pinpress_pin_liked', array( __CLASS__, 'invalidate_engagement_cache' ), 20, 1 );
		add_action( 'pinpress_pin_unliked', array( __CLASS__, 'invalidate_engagement_cache' ), 20, 1 );
		add_action( 'pinpress_pin_saved', array( __CLASS__, 'invalidate_engagement_cache' ), 20, 1 );
		add_action( 'pinpress_pin_unsaved', array( __CLASS__, 'invalidate_engagement_cache' ), 20, 1 );
		add_action( 'pinpress_pin_repinned', array( __CLASS__, 'invalidate_engagement_cache' ), 20, 1 );
		add_action( 'pinpress_pin_commented', array( __CLASS__, 'invalidate_engagement_cache' ), 20, 1 );
		add_action( 'pinpress_pin_shared', array( __CLASS__, 'invalidate_engagement_cache' ), 20, 1 );

		// Feed cache invalidation on user actions
		add_action( 'pinpress_user_followed', array( __CLASS__, 'invalidate_user_feed' ), 20, 2 );
		add_action( 'pinpress_user_unfollowed', array( __CLASS__, 'invalidate_user_feed' ), 20, 2 );
		add_action( 'pinpress_board_followed', array( __CLASS__, 'invalidate_user_feed_on_board' ), 20, 2 );
		add_action( 'pinpress_board_unfollowed', array( __CLASS__, 'invalidate_user_feed_on_board' ), 20, 2 );

		// Feed cache invalidation on pin publish/delete — followers see new pins immediately.
		add_action( 'transition_post_status', array( __CLASS__, 'invalidate_followers_feed_on_publish' ), 20, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'invalidate_followers_feed_on_delete' ), 20, 1 );
	}

	/**
	 * Handle pin liked action.
	 *
	 * @param int $pin_id  The pin ID.
	 * @param int $user_id The user ID.
	 */
	public static function on_pin_liked( $pin_id, $user_id ) {
		if ( ! class_exists( 'Pinpress_User_Interests' ) ) {
			return;
		}

		Pinpress_User_Interests::record_interest( $user_id, 'like', $pin_id );
	}

	/**
	 * Handle pin saved action.
	 *
	 * @param int $pin_id  The pin ID.
	 * @param int $user_id The user ID.
	 */
	public static function on_pin_saved( $pin_id, $user_id ) {
		if ( ! class_exists( 'Pinpress_User_Interests' ) ) {
			return;
		}

		Pinpress_User_Interests::record_interest( $user_id, 'save', $pin_id );
	}

	/**
	 * Handle pin repinned action.
	 *
	 * @param int $original_pin_id The original pin ID.
	 * @param int $new_pin_id      The new pin ID.
	 * @param int $user_id         The user ID.
	 */
	public static function on_pin_repinned( $original_pin_id, $new_pin_id, $user_id ) {
		if ( ! class_exists( 'Pinpress_User_Interests' ) ) {
			return;
		}

		Pinpress_User_Interests::record_interest( $user_id, 'repin', $original_pin_id );
	}

	/**
	 * Handle user followed action.
	 *
	 * @param int $target_user_id The user who was followed.
	 * @param int $follower_id    The user who followed.
	 */
	public static function on_user_followed( $target_user_id, $follower_id ) {
		if ( ! class_exists( 'Pinpress_User_Interests' ) ) {
			return;
		}

		Pinpress_User_Interests::record_interest( $follower_id, 'follow_user', $target_user_id );
	}

	/**
	 * Handle board followed action.
	 *
	 * @param int $board_id The board ID.
	 * @param int $user_id  The user who followed.
	 */
	public static function on_board_followed( $board_id, $user_id ) {
		if ( ! class_exists( 'Pinpress_User_Interests' ) ) {
			return;
		}

		Pinpress_User_Interests::record_interest( $user_id, 'follow_board', $board_id );
	}

	/**
	 * Handle pin commented action.
	 *
	 * @param int $pin_id  The pin ID.
	 * @param int $user_id The user ID.
	 */
	public static function on_pin_commented( $pin_id, $user_id ) {
		if ( ! class_exists( 'Pinpress_User_Interests' ) ) {
			return;
		}

		Pinpress_User_Interests::record_interest( $user_id, 'comment', $pin_id );
	}

	/**
	 * Handle pin shared action.
	 *
	 * @param int $pin_id  The pin ID.
	 * @param int $user_id The user ID.
	 */
	public static function on_pin_shared( $pin_id, $user_id ) {
		if ( ! class_exists( 'Pinpress_User_Interests' ) ) {
			return;
		}

		Pinpress_User_Interests::record_interest( $user_id, 'share', $pin_id );
	}

	/**
	 * Invalidate engagement cache for a pin.
	 *
	 * @param int $pin_id The pin ID.
	 */
	public static function invalidate_engagement_cache( $pin_id ) {
		if ( ! class_exists( 'Pinpress_Engagement_Score' ) ) {
			return;
		}

		Pinpress_Engagement_Score::invalidate_cache( $pin_id );
	}

	/**
	 * Invalidate user feed cache when following/unfollowing.
	 *
	 * @param int $target_user_id The target user ID.
	 * @param int $follower_id    The follower user ID.
	 */
	public static function invalidate_user_feed( $target_user_id, $follower_id ) {
		if ( ! class_exists( 'Pinpress_Feed_Algorithm' ) ) {
			return;
		}

		// Invalidate the follower's feed (they will now see/not see target's pins)
		Pinpress_Feed_Algorithm::invalidate_user_feed_cache( $follower_id );

		// Also invalidate their interest cache
		if ( class_exists( 'Pinpress_User_Interests' ) ) {
			Pinpress_User_Interests::invalidate_cache( $follower_id );
		}
	}

	/**
	 * Invalidate user feed cache when following/unfollowing a board.
	 *
	 * @param int $board_id The board ID.
	 * @param int $user_id  The user ID.
	 */
	public static function invalidate_user_feed_on_board( $board_id, $user_id ) {
		if ( ! class_exists( 'Pinpress_Feed_Algorithm' ) ) {
			return;
		}

		Pinpress_Feed_Algorithm::invalidate_user_feed_cache( $user_id );

		if ( class_exists( 'Pinpress_User_Interests' ) ) {
			Pinpress_User_Interests::invalidate_cache( $user_id );
		}
	}

	/**
	 * Invalidate followers' feed caches when a pin is published.
	 *
	 * Fires on transition_post_status so we catch both new publishes
	 * and scheduled pins going live.
	 *
	 * @param string   $new_status New post status.
	 * @param string   $old_status Old post status.
	 * @param \WP_Post $post       The post object.
	 */
	public static function invalidate_followers_feed_on_publish( $new_status, $old_status, $post ) {
		if ( 'post' !== $post->post_type ) {
			return;
		}

		// Only trigger when transitioning TO 'publish' (not on updates to already-published pins).
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}

		self::invalidate_author_followers_feeds( (int) $post->post_author );

		// Also invalidate the discovery/global feed so new pins appear for non-logged-in users.
		if ( class_exists( 'Pinpress_Feed_Algorithm' ) ) {
			Pinpress_Feed_Algorithm::invalidate_discovery_cache();
		}
	}

	/**
	 * Invalidate followers' feed caches when a pin is deleted.
	 *
	 * @param int $post_id The post ID being deleted.
	 */
	public static function invalidate_followers_feed_on_delete( $post_id ) {
		if ( 'post' !== get_post_type( $post_id ) ) {
			return;
		}

		$author_id = (int) get_post_field( 'post_author', $post_id );
		if ( $author_id ) {
			self::invalidate_author_followers_feeds( $author_id );
		}

		if ( class_exists( 'Pinpress_Feed_Algorithm' ) ) {
			Pinpress_Feed_Algorithm::invalidate_discovery_cache();
		}
	}

	/**
	 * Invalidate feed caches for all followers of a given author.
	 *
	 * Batches the invalidation to avoid excessive DB queries for
	 * authors with many followers. Caps at 500 followers — beyond that,
	 * caches expire naturally via TTL.
	 *
	 * @param int $author_id The pin author's user ID.
	 */
	private static function invalidate_author_followers_feeds( int $author_id ): void {
		if ( ! class_exists( 'Pinpress_Relationships_Adapter' ) || ! class_exists( 'Pinpress_Feed_Algorithm' ) ) {
			return;
		}

		// Also invalidate the author's own feed (they see their own pins).
		Pinpress_Feed_Algorithm::invalidate_user_feed_cache( $author_id );

		// Get followers in batches (cap at 500 to prevent runaway queries).
		$followers = Pinpress_Relationships_Adapter::get_followers( $author_id, 500, 0 );

		foreach ( $followers as $follower_id ) {
			Pinpress_Feed_Algorithm::invalidate_user_feed_cache( (int) $follower_id );
		}
	}
}
