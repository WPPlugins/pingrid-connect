<?php
/**
 * Register Taxonomies.
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register Taxonomies.
 */
function pinpress_core_register_taxonomies() {
	// Register Board Taxonomy (Hierarchical).
	$labels_board = array(
		'name'                       => _x( 'Boards', 'Taxonomy General Name', 'pingrid-connect' ),
		'singular_name'              => _x( 'Board', 'Taxonomy Singular Name', 'pingrid-connect' ),
		'menu_name'                  => __( 'Boards', 'pingrid-connect' ),
		'all_items'                  => __( 'All Boards', 'pingrid-connect' ),
		'parent_item'                => __( 'Parent Board', 'pingrid-connect' ),
		'parent_item_colon'          => __( 'Parent Board:', 'pingrid-connect' ),
		'new_item_name'              => __( 'New Board Name', 'pingrid-connect' ),
		'add_new_item'               => __( 'Add New Board', 'pingrid-connect' ),
		'edit_item'                  => __( 'Edit Board', 'pingrid-connect' ),
		'update_item'                => __( 'Update Board', 'pingrid-connect' ),
		'view_item'                  => __( 'View Board', 'pingrid-connect' ),
		'separate_items_with_commas' => __( 'Separate boards with commas', 'pingrid-connect' ),
		'add_or_remove_items'        => __( 'Add or remove boards', 'pingrid-connect' ),
		'choose_from_most_used'      => __( 'Choose from the most used', 'pingrid-connect' ),
		'popular_items'              => __( 'Popular Boards', 'pingrid-connect' ),
		'search_items'               => __( 'Search Boards', 'pingrid-connect' ),
		'not_found'                  => __( 'Not Found', 'pingrid-connect' ),
		'no_terms'                   => __( 'No boards', 'pingrid-connect' ),
		'items_list'                 => __( 'Boards list', 'pingrid-connect' ),
		'items_list_navigation'      => __( 'Boards list navigation', 'pingrid-connect' ),
	);
	$args_board = array(
		'labels'                     => $labels_board,
		'hierarchical'               => true,
		'public'                     => true,
		'publicly_queryable'         => true,
		'show_ui'                    => true,
		'show_admin_column'          => true,
		'show_in_nav_menus'          => true,
		'show_tagcloud'              => true,
		'show_in_rest'               => true,
		'rewrite'                    => array(
			'slug'         => 'board',
			'with_front'   => false,
			'hierarchical' => true,
		),
	);
	register_taxonomy( 'pinpress_board', array( 'post' ), $args_board );

	// Register Topic Taxonomy (Non-hierarchical).
	$labels_topic = array(
		'name'                       => _x( 'Topics', 'Taxonomy General Name', 'pingrid-connect' ),
		'singular_name'              => _x( 'Topic', 'Taxonomy Singular Name', 'pingrid-connect' ),
		'menu_name'                  => __( 'Topics', 'pingrid-connect' ),
		'all_items'                  => __( 'All Topics', 'pingrid-connect' ),
		'parent_item'                => __( 'Parent Topic', 'pingrid-connect' ),
		'parent_item_colon'          => __( 'Parent Topic:', 'pingrid-connect' ),
		'new_item_name'              => __( 'New Topic Name', 'pingrid-connect' ),
		'add_new_item'               => __( 'Add New Topic', 'pingrid-connect' ),
		'edit_item'                  => __( 'Edit Topic', 'pingrid-connect' ),
		'update_item'                => __( 'Update Topic', 'pingrid-connect' ),
		'view_item'                  => __( 'View Topic', 'pingrid-connect' ),
		'separate_items_with_commas' => __( 'Separate topics with commas', 'pingrid-connect' ),
		'add_or_remove_items'        => __( 'Add or remove topics', 'pingrid-connect' ),
		'choose_from_most_used'      => __( 'Choose from the most used', 'pingrid-connect' ),
		'popular_items'              => __( 'Popular Topics', 'pingrid-connect' ),
		'search_items'               => __( 'Search Topics', 'pingrid-connect' ),
		'not_found'                  => __( 'Not Found', 'pingrid-connect' ),
		'no_terms'                   => __( 'No topics', 'pingrid-connect' ),
		'items_list'                 => __( 'Topics list', 'pingrid-connect' ),
		'items_list_navigation'      => __( 'Topics list navigation', 'pingrid-connect' ),
	);
	$args_topic = array(
		'labels'                     => $labels_topic,
		'hierarchical'               => false,
		'public'                     => true,
		'show_ui'                    => true,
		'show_admin_column'          => true,
		'show_in_nav_menus'          => true,
		'show_tagcloud'              => true,
		'show_in_rest'               => true,
	);
	register_taxonomy( 'pinpress_topic', array( 'post' ), $args_topic );
}
add_action( 'init', 'pinpress_core_register_taxonomies' );

/**
 * Filter private board pins from frontend queries.
 *
 * Automatically excludes pins from private boards the current user
 * cannot access. Covers feed, search, AJAX pin loading, REST API
 * pin queries, related pins, widgets, and taxonomy archives.
 *
 * @param WP_Query $query The query object.
 */
function pinpress_filter_private_board_pins( $query ) {
	// Skip admin queries
	if ( is_admin() ) {
		return;
	}

	// Only filter the pin feed. The default home query leaves post_type
	// empty, so an empty value counts as a post (pin) query too.
	$post_type  = $query->get( 'post_type' );
	$post_types = (array) ( '' === $post_type ? 'post' : $post_type );
	if ( ! in_array( 'post', $post_types, true ) ) {
		return;
	}

	// Skip if viewing a specific board archive (taxonomy-pinpress_board.php handles its own access)
	if ( $query->is_main_query() && is_tax( 'pinpress_board' ) ) {
		return;
	}

	$user_id       = get_current_user_id();
	$restricted    = pinpress_get_restricted_board_ids( $user_id );

	if ( empty( $restricted ) ) {
		return;
	}

	// Append tax_query to exclude pins from restricted boards
	$existing_tax_query = $query->get( 'tax_query' );
	if ( ! is_array( $existing_tax_query ) ) {
		$existing_tax_query = array();
	}

	$existing_tax_query[] = array(
		'taxonomy' => 'pinpress_board',
		'field'    => 'term_id',
		'terms'    => $restricted,
		'operator' => 'NOT IN',
	);

	$query->set( 'tax_query', $existing_tax_query );
}
add_action( 'pre_get_posts', 'pinpress_filter_private_board_pins' );

/**
 * Flush rewrite rules if needed.
 * This ensures board URLs work after plugin updates or first activation.
 */
function pinpress_core_maybe_flush_rewrite_rules() {
	$taxonomy_version = '1.1.0'; // Increment this when changing taxonomy rewrite rules
	if ( get_option( 'pinpress_taxonomy_version' ) !== $taxonomy_version ) {
		flush_rewrite_rules();
		update_option( 'pinpress_taxonomy_version', $taxonomy_version );
	}
}
add_action( 'init', 'pinpress_core_maybe_flush_rewrite_rules', 20 );
