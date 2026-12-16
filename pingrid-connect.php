<?php
/**
 * Plugin Name:       Pingrid Connect
 * Plugin URI:        https://pingrid.themesic.com/
 * Description:       The community engine behind Pingrid - boards, saves, follows, comments, a home feed and media tools. Works with the Pingrid theme or any theme.
 * Version:           2.0.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            Themesic
 * Author URI:        https://themesic.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       pingrid-connect
 *
 * @package Pingrid_Connect
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This plugin owns the engine that used to live inside the theme. Point the
 * engine's paths at the plugin so it loads its files and admin assets from
 * here, wherever the plugin is installed. Defined before the engine's own
 * bootstrap, whose definitions defer to these (see core/bootstrap.php).
 */
if ( ! defined( 'PINPRESS_CONNECT_FILE' ) ) {
	define( 'PINPRESS_CONNECT_FILE', __FILE__ );
}
if ( ! defined( 'PINPRESS_CORE_PATH' ) ) {
	define( 'PINPRESS_CORE_PATH', plugin_dir_path( __FILE__ ) . 'core/' );
}
if ( ! defined( 'PINPRESS_CORE_URL' ) ) {
	define( 'PINPRESS_CORE_URL', plugin_dir_url( __FILE__ ) . 'core/' );
}

// Load the engine. It guards against loading twice, so a theme still carrying a
// bundled copy will see the engine already present and skip its own.
if ( ! defined( 'PINPRESS_CORE_VERSION' ) && file_exists( PINPRESS_CORE_PATH . 'bootstrap.php' ) ) {
	require_once PINPRESS_CORE_PATH . 'bootstrap.php';
}

/*
 * No explicit text-domain loading call: since WordPress 4.6 the directory
 * loads a wordpress.org-hosted plugin's translations automatically from the
 * header slug, so an explicit call would only add a chance to get the slug
 * wrong. There is no Domain Path and no bundled catalog to point at.
 */

/*
 * Create/upgrade the custom tables on plugin activation and tidy up on
 * deactivation. These are the only entry points: the engine no longer rides on
 * theme switch, which in a plugin would re-run activation behind the owner's back.
 */
register_activation_hook( __FILE__, function () {
	if ( function_exists( 'pinpress_core_activate' ) ) {
		pinpress_core_activate();
	}
} );

register_deactivation_hook( __FILE__, function () {
	if ( function_exists( 'pinpress_core_deactivate' ) ) {
		pinpress_core_deactivate();
	}
} );
