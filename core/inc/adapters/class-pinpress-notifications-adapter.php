<?php
/**
 * Pingrid Notifications Adapter
 *
 * Handles all CRUD operations for user notifications.
 *
 * @package Pingrid_Core
 * @since 2.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Pinpress_Notifications_Adapter
 */
class Pinpress_Notifications_Adapter {

	/**
	 * Table name.
	 *
	 * @var string
	 */
	private static $table_name = 'pinpress_notifications';

	/**
	 * Notification types.
	 */
	const TYPE_LIKE         = 'like';
	const TYPE_COMMENT      = 'comment';
	const TYPE_FOLLOW       = 'follow';
	const TYPE_REPIN        = 'repin';
	const TYPE_BOARD_INVITE = 'board_invite';
	const TYPE_PRICE_DROP   = 'price_drop';

	/**
	 * Object types.
	 */
	const OBJECT_PIN         = 'pin';
	const OBJECT_USER        = 'user';
	const OBJECT_BOARD       = 'board';
	const OBJECT_COMMENT     = 'comment';
	const OBJECT_PRODUCT_TAG = 'product_tag';

	/**
	 * Valid notification types.
	 *
	 * @var array
	 */
	private static $valid_types = array(
		self::TYPE_LIKE,
		self::TYPE_COMMENT,
		self::TYPE_FOLLOW,
		self::TYPE_REPIN,
		self::TYPE_BOARD_INVITE,
		self::TYPE_PRICE_DROP,
	);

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
	 * Create the notifications table.
	 *
	 * Called during plugin activation.
	 */
	public static function create_table(): void {
		global $wpdb;

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE IF NOT EXISTS {$table_name} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			actor_id BIGINT(20) UNSIGNED NOT NULL,
			type VARCHAR(30) NOT NULL,
			object_type VARCHAR(20) NOT NULL,
			object_id BIGINT(20) UNSIGNED NOT NULL,
			secondary_object_id BIGINT(20) UNSIGNED DEFAULT NULL,
			message TEXT DEFAULT NULL,
			is_read TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			read_at DATETIME DEFAULT NULL,
			PRIMARY KEY (id),
			KEY idx_user_read (user_id, is_read),
			KEY idx_user_created (user_id, created_at),
			KEY idx_type (type),
			KEY idx_actor (actor_id),
			KEY idx_object (object_type, object_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create a notification.
	 *
	 * @param int         $user_id      Recipient user ID.
	 * @param int         $actor_id     Actor user ID (who triggered).
	 * @param string      $type         Notification type.
	 * @param string      $object_type  Object type.
	 * @param int         $object_id    Object ID.
	 * @param int|null    $secondary_id Optional secondary object ID.
	 * @param string|null $message      Optional message preview.
	 * @return int|false Insert ID or false on failure.
	 */
	public static function create_notification(
		int $user_id,
		int $actor_id,
		string $type,
		string $object_type,
		int $object_id,
		?int $secondary_id = null,
		?string $message = null
	) {
		global $wpdb;

		// Validate inputs.
		if ( ! $user_id || ! $object_id ) {
			return false;
		}

		// Don't notify yourself.
		if ( $actor_id && $user_id === $actor_id ) {
			return false;
		}

		// Validate type.
		if ( ! self::validate_type( $type ) ) {
			return false;
		}

		// Check for duplicate within last 24 hours.
		if ( $actor_id && self::has_recent_notification( $user_id, $actor_id, $type, $object_id ) ) {
			return false;
		}

		$should_send = apply_filters( 'pinpress_should_send_notification', true, $type, $user_id, array(
			'actor_id'    => $actor_id,
			'object_type' => $object_type,
			'object_id'   => $object_id,
		) );

		if ( ! $should_send ) {
			return false;
		}

		$table = self::get_table_name();

		$result = $wpdb->insert(
			$table,
			array(
				'user_id'             => $user_id,
				'actor_id'            => $actor_id,
				'type'                => $type,
				'object_type'         => $object_type,
				'object_id'           => $object_id,
				'secondary_object_id' => $secondary_id,
				'message'             => $message ? wp_kses_post( $message ) : null,
				'is_read'             => 0,
				'created_at'          => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%d', '%s' )
		);

		if ( false === $result ) {
			return false;
		}

		/**
		 * Fires after a notification is created.
		 *
		 * @param int    $notification_id The notification ID.
		 * @param int    $user_id         The recipient user ID.
		 * @param string $type            The notification type.
		 */
		do_action( 'pinpress_notification_created', $wpdb->insert_id, $user_id, $type );

		return $wpdb->insert_id;
	}

	/**
	 * Get notifications for a user.
	 *
	 * @param int  $user_id     User ID.
	 * @param int  $limit       Number of results.
	 * @param int  $offset      Offset for pagination.
	 * @param bool $unread_only Only unread notifications.
	 * @return array Array of notification objects.
	 */
	public static function get_user_notifications(
		int $user_id,
		int $limit = 20,
		int $offset = 0,
		bool $unread_only = false
	): array {
		global $wpdb;

		$table = self::get_table_name();

		$where_clause = 'user_id = %d';
		$params       = array( $user_id );

		if ( $unread_only ) {
			$where_clause .= ' AND is_read = 0';
		}

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE {$where_clause}
				 ORDER BY created_at DESC
				 LIMIT %d OFFSET %d",
				array_merge( $params, array( $limit, $offset ) ) // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the replacements are passed as an array and the placeholder list is built at runtime, which the sniff cannot count
			)
		);

		return $results ?: array();
	}

	/**
	 * Count unread notifications.
	 *
	 * @param int $user_id User ID.
	 * @return int Count of unread notifications.
	 */
	public static function count_unread( int $user_id ): int {
		global $wpdb;

		$table = self::get_table_name();

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE user_id = %d AND is_read = 0", $table,
				$user_id
			)
		);
	}

	/**
	 * Mark notification as read.
	 *
	 * @param int $notification_id Notification ID.
	 * @param int $user_id         User ID (for permission check).
	 * @return bool True on success.
	 */
	public static function mark_as_read( int $notification_id, int $user_id ): bool {
		global $wpdb;

		$table = self::get_table_name();

		$result = $wpdb->update(
			$table,
			array(
				'is_read' => 1,
				'read_at' => current_time( 'mysql' ),
			),
			array(
				'id'      => $notification_id,
				'user_id' => $user_id,
			),
			array( '%d', '%s' ),
			array( '%d', '%d' )
		);

		return false !== $result && $result > 0;
	}

	/**
	 * Mark all notifications as read for a user.
	 *
	 * @param int $user_id User ID.
	 * @return int Number of notifications marked.
	 */
	public static function mark_all_as_read( int $user_id ): int {
		global $wpdb;

		$table = self::get_table_name();

		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				 SET is_read = 1, read_at = %s
				 WHERE user_id = %d AND is_read = 0", $table,
				current_time( 'mysql' ),
				$user_id
			)
		);

		return $result ?: 0;
	}

	/**
	 * Delete notifications for a deleted object.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return bool True on success.
	 */
	public static function delete_for_object( string $object_type, int $object_id ): bool {
		global $wpdb;

		$table = self::get_table_name();

		$result = $wpdb->delete(
			$table,
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
			array( '%s', '%d' )
		);

		return false !== $result;
	}

	/**
	 * Delete notifications for a user (when user is deleted).
	 *
	 * @param int $user_id User ID.
	 * @return bool True on success.
	 */
	public static function delete_for_user( int $user_id ): bool {
		global $wpdb;

		$table = self::get_table_name();

		// Delete notifications where user is recipient.
		$wpdb->delete(
			$table,
			array( 'user_id' => $user_id ),
			array( '%d' )
		);

		// Delete notifications where user is actor.
		$wpdb->delete(
			$table,
			array( 'actor_id' => $user_id ),
			array( '%d' )
		);

		return true;
	}

	/**
	 * Delete old notifications (cleanup).
	 *
	 * @param int $days_old Delete notifications older than this.
	 * @return int Number deleted.
	 */
	public static function cleanup_old_notifications( int $days_old = 90 ): int {
		global $wpdb;

		$table = self::get_table_name();

		$result = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i
				 WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)", $table,
				$days_old
			)
		);

		return $result ?: 0;
	}

	/**
	 * Prevent duplicate notifications.
	 *
	 * @param int    $user_id   Recipient.
	 * @param int    $actor_id  Actor.
	 * @param string $type      Type.
	 * @param int    $object_id Object ID.
	 * @return bool True if duplicate exists within 24 hours.
	 */
	public static function has_recent_notification(
		int $user_id,
		int $actor_id,
		string $type,
		int $object_id
	): bool {
		global $wpdb;

		$table = self::get_table_name();

		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE user_id = %d
				   AND actor_id = %d
				   AND type = %s
				   AND object_id = %d
				   AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)", $table,
				$user_id,
				$actor_id,
				$type,
				$object_id
			)
		);

		return (int) $count > 0;
	}

	/**
	 * Format notification for display.
	 *
	 * @param object $notification Raw notification object.
	 * @return array Formatted notification with actor info, message, URL.
	 */
	public static function format_notification( object $notification ): array {
		$actor = get_userdata( $notification->actor_id );

		$formatted = array(
			'id'           => (int) $notification->id,
			'type'         => $notification->type,
			'is_read'      => (bool) $notification->is_read,
			'created_at'   => $notification->created_at,
			'time_ago'     => human_time_diff( strtotime( $notification->created_at ), current_time( 'timestamp' ) ) . ' ' . __( 'ago', 'pingrid-connect' ),
			'actor_id'     => (int) $notification->actor_id,
			'actor_name'   => $actor ? $actor->display_name : __( 'Someone', 'pingrid-connect' ),
			'actor_avatar' => get_avatar_url( $notification->actor_id, array( 'size' => 80 ) ),
			'object_id'    => (int) $notification->object_id,
			'object_type'  => $notification->object_type,
			'action_text'  => '',
			'url'          => '#',
		);

		// Set action text and URL based on type.
		switch ( $notification->type ) {
			case self::TYPE_LIKE:
				$formatted['action_text'] = __( 'liked your pin', 'pingrid-connect' );
				$formatted['url']         = get_permalink( $notification->object_id );
				break;

			case self::TYPE_COMMENT:
				$formatted['action_text'] = __( 'commented on your pin', 'pingrid-connect' );
				if ( $notification->message ) {
					$formatted['action_text'] .= ': "' . wp_trim_words( $notification->message, 8, '...' ) . '"';
				}
				$formatted['url'] = get_permalink( $notification->object_id ) . '#comment-' . $notification->secondary_object_id;
				break;

			case self::TYPE_FOLLOW:
				$formatted['action_text'] = __( 'started following you', 'pingrid-connect' );
				$formatted['url']         = get_author_posts_url( $notification->actor_id );
				break;

			case self::TYPE_REPIN:
				$formatted['action_text'] = __( 'saved your pin', 'pingrid-connect' );
				$formatted['url']         = get_permalink( $notification->object_id );
				break;

			case self::TYPE_BOARD_INVITE:
				$board = get_term( $notification->object_id, 'pinpress_board' );
				if ( $board && ! is_wp_error( $board ) ) {
					$formatted['action_text'] = sprintf(
						/* translators: %s: board name */
						__( 'invited you to collaborate on "%s"', 'pingrid-connect' ),
						$board->name
					);
					$formatted['url'] = get_term_link( $board );
				} else {
					$formatted['action_text'] = __( 'invited you to collaborate on a board', 'pingrid-connect' );
				}
				break;

			case self::TYPE_PRICE_DROP:
				$price_data   = $notification->message ? json_decode( $notification->message, true ) : array();
				// Accept both 'product' (canonical) and 'product_name' (legacy seed data).
				$product_name = $price_data['product'] ?? $price_data['product_name'] ?? __( 'A product', 'pingrid-connect' );
				$old_price    = $price_data['old_price'] ?? '';
				$new_price    = $price_data['new_price'] ?? '';

				// Resolve pin_id: explicit JSON > derived from product tag > object_id (which is the tag id).
				$pin_id = (int) ( $price_data['pin_id'] ?? 0 );
				if ( ! $pin_id && class_exists( 'Product_Tags' ) ) {
					$tag = Product_Tags::get( (int) $notification->object_id );
					if ( $tag ) {
						$pin_id = (int) $tag->pin_id;
					}
				}
				if ( ! $pin_id ) {
					$pin_id = (int) $notification->object_id;
				}

				if ( $old_price && $new_price ) {
					$formatted['action_text'] = sprintf(
						/* translators: 1: product name, 2: old price, 3: new price */
						__( '%1$s dropped from %2$s to %3$s', 'pingrid-connect' ),
						$product_name,
						$old_price,
						$new_price
					);
				} else {
					$formatted['action_text'] = sprintf(
						/* translators: %s: product name */
						__( '%s has a price drop!', 'pingrid-connect' ),
						$product_name
					);
				}

				$formatted['actor_name']   = __( 'Price Alert', 'pingrid-connect' );
				$formatted['actor_avatar'] = self::resolve_price_drop_avatar( $price_data, $notification, $pin_id );
				$formatted['url']          = get_permalink( $pin_id ) ?: home_url( '/shopping-list/' );
				break;
		}

		return $formatted;
	}

	/**
	 * Resolve a real avatar image for a price-drop notification.
	 *
	 * Falls back through three sources before returning an inline SVG icon
	 * so the frontend never receives an empty src (which produces a broken
	 * image icon when assigned to <img>.src).
	 *
	 * @param array  $price_data    Decoded JSON payload from notification.message.
	 * @param object $notification  Raw notification row.
	 * @param int    $pin_id        Resolved pin ID.
	 * @return string Image URL or data URI.
	 */
	private static function resolve_price_drop_avatar( array $price_data, $notification, int $pin_id ): string {
		// 1. Explicit image_url in the JSON payload.
		if ( ! empty( $price_data['image_url'] ) ) {
			return (string) $price_data['image_url'];
		}

		// 2. Product tag's stored image (affiliate tags carry these directly).
		if ( class_exists( 'Product_Tags' ) ) {
			$tag = Product_Tags::get( (int) $notification->object_id );
			if ( $tag && ! empty( $tag->image_url ) ) {
				return (string) $tag->image_url;
			}

			// 3. WooCommerce product image (when source = woocommerce).
			if ( $tag && 'woocommerce' === $tag->source && $tag->product_id && function_exists( 'wc_get_product' ) ) {
				$wc = wc_get_product( (int) $tag->product_id );
				if ( $wc && $wc->get_image_id() ) {
					$img = wp_get_attachment_url( $wc->get_image_id() );
					if ( $img ) {
						return $img;
					}
				}
			}
		}

		// 4. Pin's featured image.
		if ( $pin_id ) {
			$thumb = get_the_post_thumbnail_url( $pin_id, 'thumbnail' );
			if ( $thumb ) {
				return $thumb;
			}
		}

		// 5. Last-resort: inline SVG (price tag icon, lucide-style) on the brand red.
		return 'data:image/svg+xml;utf8,' . rawurlencode(
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 80 80">' .
			'<rect width="80" height="80" rx="40" fill="#e60023"/>' .
			'<g transform="translate(20,20) scale(1.667)" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' .
			'<path d="M12 2H2v10l9.29 9.29c.94.94 2.48.94 3.42 0l6.58-6.58c.94-.94.94-2.48 0-3.42L12 2Z"/>' .
			'<path d="M7 7h.01"/>' .
			'</g></svg>'
		);
	}

	/**
	 * Validate notification type.
	 *
	 * @param string $type Type to validate.
	 * @return bool True if valid.
	 */
	private static function validate_type( string $type ): bool {
		return in_array( $type, self::$valid_types, true );
	}

	/**
	 * Get notification by ID.
	 *
	 * @param int $notification_id Notification ID.
	 * @return object|null Notification object or null.
	 */
	public static function get_notification( int $notification_id ): ?object {
		global $wpdb;

		$table = self::get_table_name();

		$result = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE id = %d", $table,
				$notification_id
			)
		);

		return $result ?: null;
	}
}
