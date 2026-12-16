<?php
/**
 * Post type wiring.
 *
 * Pins ARE WordPress posts. The engine deliberately does NOT register a
 * custom post type: that is what keeps the companion theme installable in
 * the wp.org theme directory and lets the whole experience run on a stock
 * `post`. We only relabel the built-in post type so the admin reads
 * "Pins", give it the Pinterest menu icon, and make sure it always carries
 * a featured image plus the board/topic taxonomies.
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Relabel the built-in `post` type as "Pins".
 *
 * Done on `init` (not through register_post_type_args, which fires before
 * init while the built-in types are created) so the translation calls run
 * at the right time. The labels object is stored by reference on the global
 * post type object, and the admin reads it lazily when it builds menus and
 * screens, so editing it in place here is enough.
 */
function pinpress_core_register_post_types() {
	$post_type = get_post_type_object( 'post' );

	if ( ! $post_type instanceof WP_Post_Type ) {
		return;
	}

	// Pins always have an image; the stock post type does not require one.
	add_post_type_support( 'post', 'thumbnail' );

	$post_type->menu_icon = 'dashicons-pinterest';

	$labels = array(
		'name'               => _x( 'Pins', 'Post Type General Name', 'pingrid-connect' ),
		'singular_name'      => _x( 'Pin', 'Post Type Singular Name', 'pingrid-connect' ),
		'menu_name'          => __( 'Pins', 'pingrid-connect' ),
		'name_admin_bar'     => __( 'Pin', 'pingrid-connect' ),
		'add_new_item'       => __( 'Add New Pin', 'pingrid-connect' ),
		'new_item'           => __( 'New Pin', 'pingrid-connect' ),
		'edit_item'          => __( 'Edit Pin', 'pingrid-connect' ),
		'view_item'          => __( 'View Pin', 'pingrid-connect' ),
		'all_items'          => __( 'All Pins', 'pingrid-connect' ),
		'search_items'       => __( 'Search Pins', 'pingrid-connect' ),
		'not_found'          => __( 'No pins found', 'pingrid-connect' ),
		'not_found_in_trash' => __( 'No pins found in Trash', 'pingrid-connect' ),
		'featured_image'     => __( 'Pin Image', 'pingrid-connect' ),
		'set_featured_image' => __( 'Set pin image', 'pingrid-connect' ),
	);

	foreach ( $labels as $key => $value ) {
		if ( isset( $post_type->labels->$key ) || property_exists( $post_type->labels, $key ) ) {
			$post_type->labels->$key = $value;
		}
	}
}
add_action( 'init', 'pinpress_core_register_post_types' );
