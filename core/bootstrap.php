<?php
/**
 * Pingrid Core - the engine, loaded by the theme.
 *
 * This was Pingrid Core, a separate plugin, until the two were merged. The
 * code below is that plugin's bootstrap with the plugin-only parts translated:
 * paths resolve against the theme directory, activation and deactivation ride
 * on after_switch_theme and switch_theme, and the work that used to wait for
 * plugins_loaded now runs inline, because functions.php already sits in that
 * window - after every plugin, before after_setup_theme and init.
 *
 * Deliberately NOT a WordPress plugin header. A file carrying one inside a
 * theme is a trap for whoever reads it next.
 *
 * @package Pingrid
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

if ( version_compare( PHP_VERSION, '8.0.0', '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				sprintf(
					/* translators: %s: current PHP version. */
					esc_html__( 'Pingrid Core requires PHP 8.0 or newer. This site runs %s.', 'pingrid-connect' ),
					esc_html( PHP_VERSION )
				)
			);
		}
	);
	return;
}

// Engine paths and version.
//
// The engine is relocatable: it may be loaded from the theme (legacy, bundled)
// or from the Pingrid Connect plugin. PATH resolves from this file's own
// location so it is always right; the loader (theme functions.php or the plugin
// main file) may pre-define these to point wherever it lives, and those win.
define( 'PINPRESS_CORE_FILE', __FILE__ );
define( 'PINPRESS_CORE_VERSION', '2.0.1' );

if ( ! defined( 'PINPRESS_CORE_PATH' ) ) {
	define( 'PINPRESS_CORE_PATH', trailingslashit( __DIR__ ) );
}
if ( ! defined( 'PINPRESS_CORE_URL' ) ) {
	// Legacy fallback: the engine bundled inside the theme, under /core.
	define( 'PINPRESS_CORE_URL', trailingslashit( get_template_directory_uri() ) . 'core/' );
}

/*
 * Pingrid Cloud endpoint. Also defined by the theme; whichever loads first
 * wins, and wp-config.php can override both for staging.
 */
if ( ! defined( 'PINPRESS_CLOUD_URL' ) ) {
	define( 'PINPRESS_CLOUD_URL', 'https://pingrid.themesic.com' );
}

/*
 * Public half of the cloud service's signing key. Printed by
 * `php bin/keygen.php` in the pinpress-cloud repository. Public by design:
 * it only lets a site check that a response really came from the service.
 */
if ( ! defined( 'PINPRESS_CLOUD_PUBLIC_KEY' ) ) {
	define( 'PINPRESS_CLOUD_PUBLIC_KEY', 'mNkAhBhYi0m5kOqAFeO0IANshhEboRoSyozwskmkUhw' );
}

/* =========================================================================
   FEATURE GATE

   Pingrid is sold as a theme, so the licence lives in the theme and the
   SDK is bootstrapped there. This plugin only reads the resulting plan.
   ========================================================================= */

/**
 * Load a module that may not be present in this build.
 *
 * The free build ships without the paid modules, so a plain require_once
 * would turn "this install has fewer features" into "this install is a white
 * screen". Everything optional goes through here instead.
 *
 * A missing file is reported only while WP_DEBUG is on. In production it is
 * the normal case; during development it is nearly always a typo.
 *
 * @param string $relative Path below core/.
 * @return bool Whether the module was loaded.
 */
function pinpress_core_load( string $relative ): bool {
	$path = PINPRESS_CORE_PATH . $relative;

	if ( is_readable( $path ) ) {
		require_once $path;

		return true;
	}

	/*
	 * A module that is not on disk is not an error: each build ships a
	 * different set of modules and every optional one is loaded through this
	 * function. Logging the absence would fill the debug log with entries that
	 * read like failures on a perfectly healthy install, so it stays silent and
	 * the caller decides what to do with the false return.
	 */

	return false;
}

// Present only in the Pro build. Its absence is what makes a build free.
pinpress_core_load( 'pro.php' );

require_once PINPRESS_CORE_PATH . 'inc/class-pinpress-features.php';

/*
 * Text domain: the engine's strings carry the plugin's own domain,
 * 'pingrid-connect', which matches the plugin slug as the directory requires.
 * The catalog is loaded by pinpress_connect_load_textdomain() in the plugin's
 * main file - not by whatever theme happens to be active.
 */

/* =========================================================================
   ACTIVATION AND DEACTIVATION
   ========================================================================= */

/**
 * Activation hook.
 *
 * Everything the plugin needs is created straight away. Nothing is deferred
 * behind a licence check: the free tier is a complete, working product.
 *
 * @return void
 */
function pinpress_core_activate(): void {
	require_once PINPRESS_CORE_PATH . 'inc/core/post-types.php';
	require_once PINPRESS_CORE_PATH . 'inc/core/taxonomies.php';
	require_once PINPRESS_CORE_PATH . 'inc/database/class-pinpress-database.php';
	require_once PINPRESS_CORE_PATH . 'inc/database/class-pinpress-database-schema.php';
	require_once PINPRESS_CORE_PATH . 'inc/helper-functions.php';
	require_once PINPRESS_CORE_PATH . 'admin/class-pinpress-settings.php';

	pinpress_core_register_post_types();
	pinpress_core_register_taxonomies();

	if ( function_exists( 'pinpress_add_custom_capabilities' ) ) {
		pinpress_add_custom_capabilities();
	}

	Pinpress_Database_Schema::create_tables();

	/*
	 * Two tables sit outside the main schema because their features can be
	 * absent from a build, and both used to be created on after_switch_theme -
	 * a hook a plugin never fires. On a plugin install the AI queue table was
	 * therefore never created and every enqueue() failed silently against it.
	 * The search index self-heals on its hourly job, but it belongs here too.
	 */
	if ( method_exists( 'Pinpress_AI_Queue', 'install' ) ) {
		Pinpress_AI_Queue::install();
	}

	if ( method_exists( 'Pinpress_Search_Index', 'install' ) ) {
		Pinpress_Search_Index::install();
	}

	if ( function_exists( 'pinpress_core_create_pages' ) ) {
		pinpress_core_create_pages();
	}

	if ( function_exists( 'pinpress_core_register_page_rewrites' ) ) {
		pinpress_core_register_page_rewrites();
	}

	if ( false === get_option( 'pinpress_settings' ) ) {
		update_option( 'pinpress_settings', Pinpress_Settings::get_defaults() );
	}

	if ( ! wp_next_scheduled( 'pinpress_cleanup_notifications' ) ) {
		wp_schedule_event( time(), 'daily', 'pinpress_cleanup_notifications' );
	}

	/*
	 * Front-end membership runs through this plugin's own registration flow
	 * (the /register page and its AJAX handler), which creates the member
	 * account directly. Activation therefore does NOT flip WordPress's
	 * site-wide users_can_register or default_role options behind the owner's
	 * back. The setup wizard offers open registration explicitly, with the
	 * owner's consent, for sites that also want the native sign-up form.
	 */

	set_transient( 'pinpress_activation_redirect', true, 5 * MINUTE_IN_SECONDS );

	flush_rewrite_rules( true );
}
/*
 * Deliberately NOT hooked to after_switch_theme. That was right while the
 * engine lived inside a theme; in a plugin it means switching to any theme
 * re-runs full activation - recreating pages, re-enabling registration and
 * flushing rewrites behind the site owner's back. The plugin's own
 * register_activation_hook (pingrid-connect.php) is the single entry point.
 */

/**
 * Deactivation hook.
 *
 * @return void
 */
function pinpress_core_deactivate(): void {
	/*
	 * Every scheduled hook the engine can register. Four of these were missed,
	 * so an AI, commerce, licence-check or search-backfill job carried on
	 * firing against a deactivated plugin.
	 */
	$events = array(
		'pinpress_ai_work',
		'pinpress_calculate_trending',
		'pinpress_cleanup_notifications',
		'pinpress_cloud_refresh_blocklist',
		'pinpress_cloud_report_spam',
		'pinpress_cloud_sync_feed',
		'pinpress_commerce_match',
		'pinpress_licence_check',
		'pinpress_push_deliver',
		'pinpress_search_backfill',
	);

	foreach ( $events as $event ) {
		wp_clear_scheduled_hook( $event );
	}

	if ( function_exists( 'pinpress_remove_custom_capabilities' ) ) {
		pinpress_remove_custom_capabilities();
	}

	flush_rewrite_rules();
}
/*
 * Likewise not hooked to switch_theme: that would strip capabilities and
 * unschedule every cron job the moment somebody switched theme, while this
 * plugin was still active and running. register_deactivation_hook owns this.
 */

/* =========================================================================
   RECOMMENDED PLUGINS
   ========================================================================= */

/**
 * The optional companion plugins, slug => display name.
 *
 * All are hosted on wordpress.org and all are optional; Pingrid works without
 * any of them. This replaced TGM Plugin Activation - 3,900 lines of vendored,
 * unmaintained code that carried its own text domain and a set of unprefixed
 * globals, all to print a notice. A dismissible notice does the same job and
 * ships nothing.
 *
 * @return array<string, string>
 */
function pinpress_core_recommended_plugins(): array {
	return array(
		'woocommerce'              => 'WooCommerce',
		'nextend-facebook-connect' => 'Nextend Social Login',
		'action-scheduler'         => 'Action Scheduler',
	);
}

/**
 * Whether a plugin folder is present, by slug.
 *
 * @param string $slug Plugin directory slug.
 * @return bool
 */
function pinpress_core_plugin_is_installed( string $slug ): bool {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	foreach ( array_keys( get_plugins() ) as $plugin_file ) {
		if ( strtok( $plugin_file, '/' ) === $slug ) {
			return true;
		}
	}

	return false;
}

/**
 * Let an administrator dismiss the recommendation notice for good.
 *
 * @return void
 */
function pinpress_core_dismiss_plugin_tips(): void {
	if ( ! isset( $_GET['pinpress_dismiss_plugin_tips'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is checked immediately below.
		return;
	}

	check_admin_referer( 'pinpress_dismiss_plugin_tips' );
	update_user_meta( get_current_user_id(), 'pinpress_hide_plugin_tips', 1 );
	wp_safe_redirect( remove_query_arg( array( 'pinpress_dismiss_plugin_tips', '_wpnonce' ) ) );
	exit;
}
add_action( 'admin_init', 'pinpress_core_dismiss_plugin_tips' );

/**
 * Recommend the optional companion plugins, once, dismissibly.
 *
 * @return void
 */
function pinpress_core_recommended_plugins_notice(): void {
	if ( ! current_user_can( 'install_plugins' ) ) {
		return;
	}

	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'dashboard' ), true ) ) {
		return;
	}

	if ( get_user_meta( get_current_user_id(), 'pinpress_hide_plugin_tips', true ) ) {
		return;
	}

	$links = array();
	foreach ( pinpress_core_recommended_plugins() as $slug => $label ) {
		if ( pinpress_core_plugin_is_installed( $slug ) ) {
			continue;
		}

		$links[] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( self_admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . rawurlencode( $slug ) ) ),
			esc_html( $label )
		);
	}

	if ( empty( $links ) ) {
		return;
	}

	$dismiss = wp_nonce_url(
		add_query_arg( 'pinpress_dismiss_plugin_tips', '1' ),
		'pinpress_dismiss_plugin_tips'
	);

	printf(
		'<div class="notice notice-info"><p>%s %s</p><p><a href="%s">%s</a></p></div>',
		esc_html__( 'Pingrid works on its own. These optional plugins add extra features:', 'pingrid-connect' ),
		wp_kses( implode( ', ', $links ), array( 'a' => array( 'href' => array() ) ) ),
		esc_url( $dismiss ),
		esc_html__( 'Dismiss this notice', 'pingrid-connect' )
	);
}
add_action( 'admin_notices', 'pinpress_core_recommended_plugins_notice' );

/* =========================================================================
   CORE INCLUDES

   Everything below loads on every install. Premium behaviour is decided
   per feature by Pinpress_Features::has(), never by skipping the file.
   ========================================================================= */

// Configuration and shared helpers.
require_once PINPRESS_CORE_PATH . 'inc/class-pinpress-config.php';
require_once PINPRESS_CORE_PATH . 'inc/class-pinpress-hooks.php';
require_once PINPRESS_CORE_PATH . 'inc/helper-functions.php';
require_once PINPRESS_CORE_PATH . 'inc/template-data.php';
require_once PINPRESS_CORE_PATH . 'inc/widgets.php';

// Database layer.
require_once PINPRESS_CORE_PATH . 'inc/database/class-pinpress-database.php';
require_once PINPRESS_CORE_PATH . 'inc/database/class-pinpress-settings-api.php';
require_once PINPRESS_CORE_PATH . 'inc/database/class-pinpress-database-schema.php';
require_once PINPRESS_CORE_PATH . 'inc/database/class-pinpress-query-optimizer.php';

// Data adapters.
require_once PINPRESS_CORE_PATH . 'inc/adapters/class-pinpress-interactions-adapter.php';
require_once PINPRESS_CORE_PATH . 'inc/adapters/class-pinpress-relationships-adapter.php';
require_once PINPRESS_CORE_PATH . 'inc/adapters/class-pinpress-reports-adapter.php';
require_once PINPRESS_CORE_PATH . 'inc/adapters/class-pinpress-stats-updater.php';
require_once PINPRESS_CORE_PATH . 'inc/adapters/class-pinpress-collaborators-adapter.php';
require_once PINPRESS_CORE_PATH . 'inc/adapters/class-pinpress-notifications-adapter.php';

// Media pipeline.
require_once PINPRESS_CORE_PATH . 'inc/media/class-pinpress-image-formats.php';
pinpress_core_load( 'inc/media/class-pinpress-image-formats-pro.php' );
pinpress_core_load( 'inc/media/class-pinpress-watermark.php' );
require_once PINPRESS_CORE_PATH . 'inc/media/class-pinpress-video.php';
// Video is fully functional in every build; there is no paid video module.
pinpress_core_load( 'inc/media/class-pinpress-s3-client.php' );
pinpress_core_load( 'inc/media/class-pinpress-cdn.php' );

// Monetization.
pinpress_core_load( 'inc/monetization/class-pinpress-affiliate.php' );
pinpress_core_load( 'inc/monetization/class-pinpress-ads.php' );
pinpress_core_load( 'inc/monetization/class-pinpress-woo.php' );

// Product suggestions. After Woo, whose meta box it draws inside.
pinpress_core_load( 'inc/monetization/class-pinpress-commerce.php' );

// Messaging.
pinpress_core_load( 'inc/messaging/class-pinpress-user-blocks.php' );
pinpress_core_load( 'inc/messaging/class-pinpress-messages.php' );

// Analytics, leaderboard and messages pages. Paid build only.
pinpress_core_load( 'inc/premium-pages/class-pinpress-premium-pages.php' );

// Search by image, skin tone search, reactions, bulk upload, AI image, messaging buttons.
// Answers the theme's hooks. Paid build only.
pinpress_core_load( 'inc/premium-ui/class-pinpress-premium-ui.php' );

// Notifications.
pinpress_core_load( 'inc/notifications/class-pinpress-notification-triggers.php' );

// REST API.
require_once PINPRESS_CORE_PATH . 'inc/rest-api/class-pinpress-rest-api-helpers.php';
require_once PINPRESS_CORE_PATH . 'inc/rest-api/rest-api.php';
require_once PINPRESS_CORE_PATH . 'inc/rest-api/rest-search.php';
require_once PINPRESS_CORE_PATH . 'inc/rest-api/rest-user-stats.php';
pinpress_core_load( 'inc/rest-api/rest-analytics.php' );
pinpress_core_load( 'inc/rest-api/rest-visual-search.php' );
pinpress_core_load( 'inc/rest-api/rest-skin-tone-search.php' );
require_once PINPRESS_CORE_PATH . 'inc/rest-api/rest-scrape-url.php';

// AJAX handlers.
require_once PINPRESS_CORE_PATH . 'inc/ajax/class-ajax-helper.php';
require_once PINPRESS_CORE_PATH . 'inc/ajax/ajax-like.php';
require_once PINPRESS_CORE_PATH . 'inc/ajax/ajax-save.php';
require_once PINPRESS_CORE_PATH . 'inc/ajax/ajax-follow.php';
require_once PINPRESS_CORE_PATH . 'inc/ajax/ajax-report.php';
require_once PINPRESS_CORE_PATH . 'inc/ajax/ajax-comments.php';
require_once PINPRESS_CORE_PATH . 'inc/ajax/ajax-load-pins.php';
require_once PINPRESS_CORE_PATH . 'inc/ajax/ajax-submission.php';
pinpress_core_load( 'inc/ajax/ajax-bulk-upload.php' );
pinpress_core_load( 'inc/ajax/ajax-reactions.php' );
pinpress_core_load( 'inc/ajax/ajax-messages.php' );
pinpress_core_load( 'inc/ajax/ajax-collaboration.php' );
require_once PINPRESS_CORE_PATH . 'inc/ajax/ajax-profile.php';
pinpress_core_load( 'inc/ajax/ajax-notifications.php' );
require_once PINPRESS_CORE_PATH . 'inc/ajax/ajax-share.php';
pinpress_core_load( 'inc/ajax/ajax-onboarding.php' );

// Content types and auth.
require_once PINPRESS_CORE_PATH . 'inc/core/post-types.php';
require_once PINPRESS_CORE_PATH . 'inc/core/taxonomies.php';
require_once PINPRESS_CORE_PATH . 'inc/core/auth-handler.php';
require_once PINPRESS_CORE_PATH . 'inc/core/related-pins.php';
pinpress_core_load( 'inc/core/related-pins-smart.php' );
pinpress_core_load( 'inc/core/class-pinpress-reactions.php' );
pinpress_core_load( 'inc/core/class-pinpress-pwa.php' );
pinpress_core_load( 'inc/core/class-pinpress-push.php' );

// Image fingerprinting. Before the cloud client, which reports and reads it.
pinpress_core_load( 'inc/core/class-pinpress-image-hash.php' );

// Pin search. WordPress search reads neither topics nor alt text.
require_once PINPRESS_CORE_PATH . 'inc/core/class-pinpress-search-index.php';
Pinpress_Search_Index::init();

// What the service has done for this site. Before the client, which counts.
pinpress_core_load( 'inc/cloud/class-pinpress-network-stats.php' );

// Cloud client.
pinpress_core_load( 'inc/cloud/class-pinpress-licence.php' );
pinpress_core_load( 'inc/cloud/class-pinpress-cloud.php' );

// The model client. After the cloud, because its gate reads the grant.
pinpress_core_load( 'inc/ai/class-pinpress-ai.php' );
pinpress_core_load( 'inc/ai/class-pinpress-ai-queue.php' );
pinpress_core_load( 'inc/ai/class-pinpress-ai-tagger.php' );
require_once PINPRESS_CORE_PATH . 'inc/core/class-pinpress-social-login.php';
pinpress_core_load( 'inc/core/class-pinpress-visual-search.php' );
pinpress_core_load( 'inc/core/class-pinpress-skin-tone-analyzer.php' );

// Feed.
require_once PINPRESS_CORE_PATH . 'inc/feed/class-pinpress-engagement-score.php';
require_once PINPRESS_CORE_PATH . 'inc/feed/class-pinpress-user-interests.php';
pinpress_core_load( 'inc/feed/class-pinpress-feed-algorithm.php' );
require_once PINPRESS_CORE_PATH . 'inc/feed/class-pinpress-interest-hooks.php';

// Admin.
if ( is_admin() ) {
	require_once PINPRESS_CORE_PATH . 'admin/class-pinpress-settings.php';
	pinpress_core_load( 'admin/class-pinpress-data-importer.php' );
	require_once PINPRESS_CORE_PATH . 'admin/class-pinpress-setup-wizard.php';
	pinpress_core_load( 'admin/class-pinpress-moderation.php' );
	pinpress_core_load( 'admin/class-pinpress-monetization-page.php' );

	// Status, the backfill and its cost preview, and the member opt-out.
	pinpress_core_load( 'admin/class-pinpress-ai-admin.php' );

	/*
	 * What a lapsed licence did, and the much longer list of what it did not.
	 * Pro only: a free install has no licence to lapse and no network to
	 * lose, so there is nothing here for it to say.
	 */
	pinpress_core_load( 'admin/class-pinpress-licence-notice.php' );

	// Updates, for the build that cannot get them from WordPress.org.
	pinpress_core_load( 'admin/class-pinpress-updates.php' );
	pinpress_core_load( 'tools/bulk-skin-tone-analyze.php' );

	if ( class_exists( 'Pinpress_Monetization_Page' ) ) { Pinpress_Monetization_Page::init(); }
	if ( class_exists( 'Pinpress_AI_Admin' ) ) { Pinpress_AI_Admin::init(); }
	if ( class_exists( 'Pinpress_Updates' ) ) { Pinpress_Updates::init(); }
	if ( class_exists( 'Pinpress_Licence_Notice' ) ) { Pinpress_Licence_Notice::init(); }
}

/* =========================================================================
   RUNTIME HOOKS
   ========================================================================= */

/**
 * Upgrade the database schema when it lags behind the plugin.
 *
 * @return void
 */
function pinpress_core_maybe_upgrade_database(): void {
	if ( Pinpress_Database_Schema::needs_upgrade() ) {
		Pinpress_Database_Schema::create_tables();
	}
}
/*
 * Called rather than hooked. functions.php runs after every plugin has
 * loaded, which is the window plugins_loaded used to give this, and by
 * this line every class it touches is already required in.
 */
pinpress_core_maybe_upgrade_database();

/*
 * A one-time taxonomy/meta namespace migration used to run here. It renamed a
 * site's "board" and "topic" taxonomies and a set of bare term and user meta
 * keys ("owner_id", "privacy", "position", ...) onto a pinpress_ prefix. Those
 * bare names are ones any plugin could use, so running it unconditionally on a
 * clean install risked rewriting another plugin's data. It only ever mattered
 * for installs created before this plugin existed on WordPress.org, of which
 * there are none, so it has been removed. A site that genuinely needs it can
 * run a one-off migration by hand.
 */

/**
 * Initialise the media pipeline.
 *
 * Registered on plugins_loaded rather than init: image sizes attach to
 * after_setup_theme, which fires earlier than init.
 *
 * @return void
 */
function pinpress_core_init_media(): void {
	Pinpress_Image_Formats::init();
	if ( class_exists( 'Pinpress_Image_Formats_Pro' ) ) { Pinpress_Image_Formats_Pro::init(); }
	// Pinpress_Video needs no init: its methods are called on demand.
	if ( class_exists( 'Pinpress_Watermark' ) ) { Pinpress_Watermark::init(); }
	if ( class_exists( 'Pinpress_CDN' ) ) { Pinpress_CDN::init(); }
}
// Inline, because image sizes attach to after_setup_theme and this has
// to have registered before that fires.
pinpress_core_init_media();

/**
 * Initialise monetization features.
 *
 * On plugins_loaded so the affiliate rewrite rule registers before init.
 *
 * @return void
 */
function pinpress_core_init_monetization(): void {
	if ( class_exists( 'Pinpress_Affiliate' ) ) { Pinpress_Affiliate::init(); }
	if ( class_exists( 'Pinpress_Ads' ) ) { Pinpress_Ads::init(); }
	if ( class_exists( 'Pinpress_Woo' ) ) { Pinpress_Woo::init(); }

	// After Woo, because it asks Woo whether shoppable pins work here at all.
	if ( class_exists( 'Pinpress_Commerce' ) ) { Pinpress_Commerce::init(); }
	if ( class_exists( 'Pinpress_PWA' ) ) { Pinpress_PWA::init(); }
	if ( class_exists( 'Pinpress_Push' ) ) { Pinpress_Push::init(); }
	if ( class_exists( 'Pinpress_Licence' ) ) { Pinpress_Licence::init(); }
	if ( class_exists( 'Pinpress_Cloud' ) ) { Pinpress_Cloud::init(); }
	if ( class_exists( 'Pinpress_AI_Queue' ) ) { Pinpress_AI_Queue::init(); }
	if ( class_exists( 'Pinpress_AI_Tagger' ) ) { Pinpress_AI_Tagger::init(); }
}
// Inline, because the affiliate rewrite rule has to beat init.
pinpress_core_init_monetization();

/**
 * Initialise notification triggers.
 *
 * @return void
 */
function pinpress_core_init_notifications(): void {
	if ( class_exists( 'Pinpress_Notification_Triggers' ) ) {
		Pinpress_Notification_Triggers::init();
	}
}
add_action( 'init', 'pinpress_core_init_notifications' );

/**
 * Initialise interest tracking used by the feed.
 *
 * @return void
 */
function pinpress_core_init_feed_hooks(): void {
	if ( class_exists( 'Pinpress_Interest_Hooks' ) ) {
		Pinpress_Interest_Hooks::init();
	}
}
add_action( 'init', 'pinpress_core_init_feed_hooks' );

/**
 * Initialise social login integration.
 *
 * @return void
 */
function pinpress_core_init_social_login(): void {
	if ( class_exists( 'Pinpress_Social_Login' ) ) {
		Pinpress_Social_Login::init();
	}
}
add_action( 'init', 'pinpress_core_init_social_login' );

/**
 * Register the feed REST endpoint.
 *
 * @return void
 */
function pinpress_core_register_feed_rest_endpoint(): void {
	if ( class_exists( 'Pinpress_Feed_Algorithm' ) ) {
		Pinpress_Feed_Algorithm::register_rest_endpoint();
	}
}
add_action( 'rest_api_init', 'pinpress_core_register_feed_rest_endpoint' );

/**
 * Flush caches when Pingrid settings are updated.
 *
 * Bumps a settings version used for script cache busting, then clears the
 * object cache and whichever page cache plugin is present.
 *
 * @return void
 */
function pinpress_flush_caches_on_settings_update(): void {
	update_option( 'pinpress_settings_version', time() );

	/*
	 * Only this plugin's own cache group. wp_cache_flush() emptied the entire
	 * object cache - core's entries and every other plugin's - because one
	 * Pingrid checkbox changed, which on Redis or Memcached is a site-wide
	 * cold start per save.
	 */
	if ( function_exists( 'wp_cache_flush_group' ) ) {
		wp_cache_flush_group( 'pinpress' );
	}
	if ( function_exists( 'wp_cache_clear_cache' ) ) {
		wp_cache_clear_cache(); // WP Super Cache.
	}
	if ( function_exists( 'w3tc_flush_all' ) ) {
		w3tc_flush_all();
	}
	if ( class_exists( 'LiteSpeed_Cache_API' ) && method_exists( 'LiteSpeed_Cache_API', 'purge_all' ) ) {
		LiteSpeed_Cache_API::purge_all();
	}
	if ( function_exists( 'wpfc_clear_all_cache' ) ) {
		wpfc_clear_all_cache();
	}
	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
	}
}
add_action( 'update_option_pinpress_settings', 'pinpress_flush_caches_on_settings_update' );
