<?php
/**
 * Pinpress Hooks Registry
 *
 * Central registry of all Pinpress-specific hooks and filters.
 * Plugin developers can use this class to discover available extension points.
 *
 * @package Pinpress_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Pinpress_Hooks
 *
 * Centralized documentation and management of all Pinpress hooks
 */
class Pinpress_Hooks {

	/**
	 * Get all available action hooks
	 *
	 * @return array Array of hook definitions
	 */
	public static function get_action_hooks() {
		return array(

			// Pin Lifecycle Hooks
			'pinpress_before_pin_create' => array(
				'description' => 'Fires before a pin is created. Use to validate or modify pin data.',
				'parameters' => array( '$pin_data', '$user_id' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_before_pin_create', function( \$pin_data, \$user_id ) {
	// Validate or modify pin data before creation
	// throw exception to prevent pin creation
}, 10, 2 );",
			),
			'pinpress_pin_created' => array(
				'description' => 'Fires after a pin has been successfully created.',
				'parameters' => array( '$post_id', '$pin_data', '$user_id' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_pin_created', function( \$post_id, \$pin_data, \$user_id ) {
	// Pin successfully created, send notifications, log analytics, etc.
}, 10, 3 );",
			),
			'pinpress_pin_updated' => array(
				'description' => 'Fires after a pin has been updated.',
				'parameters' => array( '$post_id', '$old_data', '$new_data' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_pin_updated', function( \$post_id, \$old_data, \$new_data ) {
	// Pin updated - track changes, send notifications
}, 10, 3 );",
			),
			'pinpress_before_pin_delete' => array(
				'description' => 'Fires before a pin is deleted. Use to perform cleanup operations.',
				'parameters' => array( '$post_id' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_before_pin_delete', function( \$post_id ) {
	// Cleanup - delete related data, archive pin data, etc.
}, 10, 1 );",
			),
			'pinpress_pin_deleted' => array(
				'description' => 'Fires after a pin has been deleted.',
				'parameters' => array( '$post_id', '$pin_data' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_pin_deleted', function( \$post_id, \$pin_data ) {
	// Pin deleted - log activity, update statistics
}, 10, 2 );",
			),

			// User Interaction Hooks
			'pinpress_pin_liked' => array(
				'description' => 'Fires when a user likes a pin.',
				'parameters' => array( '$pin_id', '$user_id' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_pin_liked', function( \$pin_id, \$user_id ) {
	// Track like event, notify pin author, update gamification points
}, 10, 2 );",
			),
			'pinpress_pin_unliked' => array(
				'description' => 'Fires when a user removes a like from a pin.',
				'parameters' => array( '$pin_id', '$user_id' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_pin_unliked', function( \$pin_id, \$user_id ) {
	// Track unlike event, update statistics
}, 10, 2 );",
			),
			'pinpress_pin_saved' => array(
				'description' => 'Fires when a user saves a pin to a board.',
				'parameters' => array( '$pin_id', '$user_id', '$board_id' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_pin_saved', function( \$pin_id, \$user_id, \$board_id ) {
	// Track save event, update board stats, notify author
}, 10, 3 );",
			),
			'pinpress_pin_unsaved' => array(
				'description' => 'Fires when a user removes a pin from a board.',
				'parameters' => array( '$pin_id', '$user_id', '$board_id' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_pin_unsaved', function( \$pin_id, \$user_id, \$board_id ) {
	// Track unsave event, update statistics
}, 10, 3 );",
			),
			'pinpress_user_followed' => array(
				'description' => 'Fires when a user follows another user.',
				'parameters' => array( '$followed_user_id', '$follower_id' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_user_followed', function( \$followed_user_id, \$follower_id ) {
	// Track follow, send notification to followed user
}, 10, 2 );",
			),
			'pinpress_user_unfollowed' => array(
				'description' => 'Fires when a user unfollows another user.',
				'parameters' => array( '$unfollowed_user_id', '$follower_id' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_user_unfollowed', function( \$unfollowed_user_id, \$follower_id ) {
	// Track unfollow, update statistics
}, 10, 2 );",
			),

			// Moderation & Safety Hooks
			'pinpress_before_moderation_check' => array(
				'description' => 'Fires before content moderation checks are run.',
				'parameters' => array( '$pin_id', '$user_id' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_before_moderation_check', function( \$pin_id, \$user_id ) {
	// Run custom moderation checks
}, 10, 2 );",
			),
			'pinpress_content_reported' => array(
				'description' => 'Fires when a user reports content.',
				'parameters' => array( '$pin_id', '$user_id', '$reason' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_content_reported', function( \$pin_id, \$user_id, \$reason ) {
	// Track report, notify moderators, log violation
}, 10, 3 );",
			),
			'pinpress_content_auto_moderated' => array(
				'description' => 'Fires when content is auto-moderated (hidden or approved).',
				'parameters' => array( '$pin_id', '$action' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_content_auto_moderated', function( \$pin_id, \$action ) {
	// Log auto-moderation action
	// \$action = 'hidden' or 'approved'
}, 10, 2 );",
			),
			'pinpress_content_approved' => array(
				'description' => 'Fires when a moderator approves content.',
				'parameters' => array( '$post_id', '$moderator_id' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_content_approved', function( \$post_id, \$moderator_id ) {
	// Log approval, notify author
}, 10, 2 );",
			),
			'pinpress_content_rejected' => array(
				'description' => 'Fires when a moderator rejects content.',
				'parameters' => array( '$post_id', '$moderator_id', '$reason' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_content_rejected', function( \$post_id, \$moderator_id, \$reason ) {
	// Log rejection, notify author, delete pin
}, 10, 3 );",
			),

			// Analytics & Tracking Hooks
			'pinpress_pin_viewed' => array(
				'description' => 'Fires when a pin is viewed. Use for tracking analytics.',
				'parameters' => array( '$pin_id', '$user_id', '$context' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_pin_viewed', function( \$pin_id, \$user_id, \$context ) {
	// Track view event with analytics system
	// \$context = 'homepage', 'search', 'pin_detail', 'related', etc.
}, 10, 3 );",
			),
			'pinpress_pin_clicked' => array(
				'description' => 'Fires when a pin is clicked (source URL followed).',
				'parameters' => array( '$pin_id', '$user_id', '$source' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_pin_clicked', function( \$pin_id, \$user_id, \$source ) {
	// Track click through for analytics
	// \$source = source URL or referring element
}, 10, 3 );",
			),
			'pinpress_search_performed' => array(
				'description' => 'Fires when a search is performed.',
				'parameters' => array( '$query', '$filters', '$user_id' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_search_performed', function( \$query, \$filters, \$user_id ) {
	// Track search for analytics and trending
}, 10, 3 );",
			),
			'pinpress_trending_calculated' => array(
				'description' => 'Fires after trending scores have been calculated.',
				'parameters' => array( '$pin_scores' ),
				'since' => '1.0.0',
				'example' => "add_action( 'pinpress_trending_calculated', function( \$pin_scores ) {
	// Process trending results, cache, update recommendations
}, 10, 1 );",
			),
		);
	}

	/**
	 * Get all available filter hooks
	 *
	 * @return array Array of filter definitions
	 */
	public static function get_filter_hooks() {
		return array(

			// Pin Data Filters
			'pinpress_pin_data_before_save' => array(
				'description' => 'Filter pin data before it is saved to the database.',
				'parameters' => array( '$pin_data', '$user_id' ),
				'default_return' => '$pin_data',
				'since' => '1.0.0',
				'example' => "\$pin_data = apply_filters( 'pinpress_pin_data_before_save', \$pin_data, \$user_id );",
			),
			'pinpress_pin_allowed_file_types' => array(
				'description' => 'Filter the allowed file types for pin uploads.',
				'parameters' => array( '$file_types' ),
				'default_return' => "['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4']",
				'since' => '1.0.0',
				'example' => "\$types = apply_filters( 'pinpress_pin_allowed_file_types', \$default_types );",
			),
			'pinpress_pin_max_upload_size' => array(
				'description' => 'Filter the maximum file upload size (in bytes).',
				'parameters' => array( '$max_size' ),
				'default_return' => '5242880 (5MB)',
				'since' => '1.0.0',
				'example' => "\$max = apply_filters( 'pinpress_pin_max_upload_size', 5 * 1024 * 1024 );",
			),
			'pinpress_pin_form_fields' => array(
				'description' => 'Filter the form fields displayed on the pin creation form.',
				'parameters' => array( '$fields' ),
				'default_return' => 'Array of form fields',
				'since' => '1.0.0',
				'example' => "\$fields = apply_filters( 'pinpress_pin_form_fields', \$default_fields );",
			),
			'pinpress_pin_meta_fields' => array(
				'description' => 'Filter which metadata fields are displayed on the pin detail page.',
				'parameters' => array( '$meta_fields', '$post_id' ),
				'default_return' => 'Array of meta field keys',
				'since' => '1.0.0',
				'example' => "\$fields = apply_filters( 'pinpress_pin_meta_fields', \$default, \$post_id );",
			),

			// User & Permission Filters
			'pinpress_user_can_create_pin' => array(
				'description' => 'Filter whether a user can create pins.',
				'parameters' => array( '$can_create', '$user_id' ),
				'default_return' => 'true/false',
				'since' => '1.0.0',
				'example' => "\$can = apply_filters( 'pinpress_user_can_create_pin', \$can_create, \$user_id );",
			),
			'pinpress_user_can_edit_pin' => array(
				'description' => 'Filter whether a user can edit a pin.',
				'parameters' => array( '$can_edit', '$user_id', '$pin_id' ),
				'default_return' => 'true/false',
				'since' => '1.0.0',
				'example' => "\$can = apply_filters( 'pinpress_user_can_edit_pin', \$can, \$user_id, \$pin_id );",
			),
			'pinpress_user_can_delete_pin' => array(
				'description' => 'Filter whether a user can delete a pin.',
				'parameters' => array( '$can_delete', '$user_id', '$pin_id' ),
				'default_return' => 'true/false',
				'since' => '1.0.0',
				'example' => "\$can = apply_filters( 'pinpress_user_can_delete_pin', \$can, \$user_id, \$pin_id );",
			),

			// Query & Display Filters
			'pinpress_pins_query_args' => array(
				'description' => 'Filter the WP_Query arguments for pin queries.',
				'parameters' => array( '$query_args' ),
				'default_return' => 'Array of WP_Query arguments',
				'since' => '1.0.0',
				'example' => "\$args = apply_filters( 'pinpress_pins_query_args', \$args );",
			),
			'pinpress_trending_weights' => array(
				'description' => 'Filter the weights used in trending score calculation.',
				'parameters' => array( '$weights' ),
				'default_return' => "['views' => 1, 'likes' => 3, 'saves' => 5, 'shares' => 4, 'comments' => 2]",
				'since' => '1.0.0',
				'example' => "\$weights = apply_filters( 'pinpress_trending_weights', \$weights );",
			),
			'pinpress_trending_decay_hours' => array(
				'description' => 'Filter the time decay period for trending calculations (in hours).',
				'parameters' => array( '$hours' ),
				'default_return' => '48',
				'since' => '1.0.0',
				'example' => "\$decay = apply_filters( 'pinpress_trending_decay_hours', 48 );",
			),
			'pinpress_trending_pins' => array(
				'description' => 'Filter trending pins before they are returned.',
				'parameters' => array( '$pins', '$limit' ),
				'default_return' => 'Array of WP_Post objects',
				'since' => '1.0.0',
				'example' => "\$trending = apply_filters( 'pinpress_trending_pins', \$pins, \$limit );",
			),

			// Analytics Filters
			'pinpress_analytics_event_data' => array(
				'description' => 'Filter analytics event data before it is stored.',
				'parameters' => array( '$data', '$event_type' ),
				'default_return' => '$data array',
				'since' => '1.0.0',
				'example' => "\$data = apply_filters( 'pinpress_analytics_event_data', \$data, \$type );",
			),
			'pinpress_moderation_rules' => array(
				'description' => 'Filter the moderation rules used for content review.',
				'parameters' => array( '$rules' ),
				'default_return' => 'Array of moderation rules',
				'since' => '1.0.0',
				'example' => "\$rules = apply_filters( 'pinpress_moderation_rules', \$rules );",
			),
			'pinpress_report_threshold' => array(
				'description' => 'Filter the number of reports before content is auto-hidden.',
				'parameters' => array( '$threshold' ),
				'default_return' => '5',
				'since' => '1.0.0',
				'example' => "\$threshold = apply_filters( 'pinpress_report_threshold', 5 );",
			),

			// Theme & UI Filters
			'pinpress_profile_tabs' => array(
				'description' => 'Filter the tabs shown on user profile pages.',
				'parameters' => array( '$tabs', '$user_id' ),
				'default_return' => "['created', 'saved']",
				'since' => '1.0.0',
				'example' => "\$tabs = apply_filters( 'pinpress_profile_tabs', \$tabs, \$user_id );",
			),
			'pinpress_settings_menu_items' => array(
				'description' => 'Filter the menu items shown in user settings.',
				'parameters' => array( '$items' ),
				'default_return' => "['account', 'privacy', 'notifications']",
				'since' => '1.0.0',
				'example' => "\$items = apply_filters( 'pinpress_settings_menu_items', \$items );",
			),
			'pinpress_dashboard_widgets' => array(
				'description' => 'Filter the widgets displayed on the user dashboard.',
				'parameters' => array( '$widgets' ),
				'default_return' => 'Array of widget definitions',
				'since' => '1.0.0',
				'example' => "\$widgets = apply_filters( 'pinpress_dashboard_widgets', \$widgets );",
			),
			'pinpress_search_placeholder' => array(
				'description' => 'Filter the placeholder text for the search input.',
				'parameters' => array( '$placeholder' ),
				'default_return' => "'Search pins, boards, people...'",
				'since' => '1.0.0',
				'example' => "\$text = apply_filters( 'pinpress_search_placeholder', 'Search...' );",
			),
			'pinpress_localized_data' => array(
				'description' => 'Filter the JavaScript localized data (pinpressData object).',
				'parameters' => array( '$data' ),
				'default_return' => 'Array of localized data',
				'since' => '1.0.0',
				'example' => "\$data = apply_filters( 'pinpress_localized_data', \$data );",
			),
			'pinpress_rest_pin_fields' => array(
				'description' => 'Filter the custom REST fields added to the pin endpoint.',
				'parameters' => array( '$fields' ),
				'default_return' => 'Array of REST field definitions',
				'since' => '1.0.0',
				'example' => "\$fields = apply_filters( 'pinpress_rest_pin_fields', \$fields );",
			),
		);
	}

	/**
	 * Get all available action hooks
	 *
	 * @param string $hook Optional hook name to get specific hook details
	 * @return array|null Hook definition or all hooks if not specified
	 */
	public static function get_hooks( $hook = null ) {
		$actions = self::get_action_hooks();
		$filters = self::get_filter_hooks();
		$all_hooks = array_merge( $actions, $filters );

		if ( $hook ) {
			return isset( $all_hooks[ $hook ] ) ? $all_hooks[ $hook ] : null;
		}

		return $all_hooks;
	}

	/**
	 * Get a formatted list of all hooks for documentation
	 *
	 * @return string Formatted hook documentation
	 */
	public static function get_documentation() {
		$output = "# Pinpress Hooks Reference\n\n";

		$output .= "## Action Hooks\n\n";
		foreach ( self::get_action_hooks() as $hook_name => $hook_data ) {
			$output .= "### {$hook_name}\n\n";
			$output .= "**Description:** {$hook_data['description']}\n\n";
			$output .= "**Parameters:** " . implode( ', ', $hook_data['parameters'] ) . "\n\n";
			$output .= "**Since:** {$hook_data['since']}\n\n";
			$output .= "**Example:**\n```php\n{$hook_data['example']}\n```\n\n";
		}

		$output .= "## Filter Hooks\n\n";
		foreach ( self::get_filter_hooks() as $hook_name => $hook_data ) {
			$output .= "### {$hook_name}\n\n";
			$output .= "**Description:** {$hook_data['description']}\n\n";
			$output .= "**Parameters:** " . implode( ', ', $hook_data['parameters'] ) . "\n\n";
			$output .= "**Default Return:** {$hook_data['default_return']}\n\n";
			$output .= "**Since:** {$hook_data['since']}\n\n";
			$output .= "**Example:**\n```php\n{$hook_data['example']}\n```\n\n";
		}

		return $output;
	}
}
