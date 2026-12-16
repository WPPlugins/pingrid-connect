<?php
/**
 * Pingrid Configuration Constants
 *
 * Centralized configuration for plugin settings, limits, and thresholds
 *
 * @package Pingrid_Core
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * File Upload Settings
 */

// Maximum allowed file upload size (20 MB)
if ( ! defined( 'PINPRESS_MAX_FILE_SIZE' ) ) {
	define( 'PINPRESS_MAX_FILE_SIZE', 20 * 1024 * 1024 );
}

// Allowed thumbnail image types
if ( ! defined( 'PINPRESS_ALLOWED_IMAGE_TYPES' ) ) {
	define( 'PINPRESS_ALLOWED_IMAGE_TYPES', 'image/jpeg,image/png,image/webp,image/gif' );
}

// Allowed file extensions for pins
if ( ! defined( 'PINPRESS_ALLOWED_FILE_EXTENSIONS' ) ) {
	define( 'PINPRESS_ALLOWED_FILE_EXTENSIONS', array( 'jpg', 'jpeg', 'png', 'webp', 'gif' ) );
}

/**
 * Pagination & Display Settings
 */

// Default posts per page for pin queries
if ( ! defined( 'PINPRESS_DEFAULT_POSTS_PER_PAGE' ) ) {
	define( 'PINPRESS_DEFAULT_POSTS_PER_PAGE', 20 );
}

// Maximum comments per page
if ( ! defined( 'PINPRESS_MAX_COMMENTS_PER_PAGE' ) ) {
	define( 'PINPRESS_MAX_COMMENTS_PER_PAGE', 20 );
}

// Maximum items per batch request
if ( ! defined( 'PINPRESS_MAX_BATCH_SIZE' ) ) {
	define( 'PINPRESS_MAX_BATCH_SIZE', 100 );
}

/**
 * Rate Limiting Settings (per hour per user)
 *
 * These limits are designed to:
 * - Allow normal user browsing and engagement
 * - Prevent obvious bot/spam activity
 * - Stay high enough for power users and collectors
 */

// Maximum likes per hour - high limit allows casual browsing
// (User can like ~10 per minute without hitting limit)
if ( ! defined( 'PINPRESS_RATE_LIMIT_LIKES_PER_HOUR' ) ) {
	define( 'PINPRESS_RATE_LIMIT_LIKES_PER_HOUR', 500 );
}

// Maximum saves per hour - very high since collecting/bookmarking is core feature
// (User can save ~17 per minute without hitting limit)
if ( ! defined( 'PINPRESS_RATE_LIMIT_SAVES_PER_HOUR' ) ) {
	define( 'PINPRESS_RATE_LIMIT_SAVES_PER_HOUR', 1000 );
}

// Maximum comments per hour - moderate limit to prevent spam
// (User can comment ~30 seconds apart without hitting limit)
if ( ! defined( 'PINPRESS_RATE_LIMIT_COMMENTS_PER_HOUR' ) ) {
	define( 'PINPRESS_RATE_LIMIT_COMMENTS_PER_HOUR', 120 );
}

// Maximum reports per hour - STRICT to prevent abuse
// (Only legitimate moderation, not spam reports)
if ( ! defined( 'PINPRESS_RATE_LIMIT_REPORTS_PER_HOUR' ) ) {
	define( 'PINPRESS_RATE_LIMIT_REPORTS_PER_HOUR', 5 );
}

// Maximum pins created per hour - moderate to prevent spam
// (Reasonable for content creators, blocks bots)
if ( ! defined( 'PINPRESS_RATE_LIMIT_CREATE_PINS_PER_HOUR' ) ) {
	define( 'PINPRESS_RATE_LIMIT_CREATE_PINS_PER_HOUR', 50 );
}

/**
 * Moderation Settings
 */

// Number of reports before content is flagged for review
if ( ! defined( 'PINPRESS_REPORT_NOTIFY_THRESHOLD' ) ) {
	define( 'PINPRESS_REPORT_NOTIFY_THRESHOLD', 3 );
}

// Number of reports before content is automatically hidden (0 = disabled)
if ( ! defined( 'PINPRESS_REPORT_AUTO_HIDE_THRESHOLD' ) ) {
	define( 'PINPRESS_REPORT_AUTO_HIDE_THRESHOLD', 0 );
}

/**
 * Trending Algorithm Settings
 */

// Time window for trending calculation (in hours)
if ( ! defined( 'PINPRESS_TRENDING_TIME_WINDOW' ) ) {
	define( 'PINPRESS_TRENDING_TIME_WINDOW', 24 );
}

// Weight for likes in trending score
if ( ! defined( 'PINPRESS_TRENDING_WEIGHT_LIKES' ) ) {
	define( 'PINPRESS_TRENDING_WEIGHT_LIKES', 1 );
}

// Weight for saves in trending score
if ( ! defined( 'PINPRESS_TRENDING_WEIGHT_SAVES' ) ) {
	define( 'PINPRESS_TRENDING_WEIGHT_SAVES', 2 );
}

// Weight for comments in trending score
if ( ! defined( 'PINPRESS_TRENDING_WEIGHT_COMMENTS' ) ) {
	define( 'PINPRESS_TRENDING_WEIGHT_COMMENTS', 3 );
}

// Weight for views in trending score
if ( ! defined( 'PINPRESS_TRENDING_WEIGHT_VIEWS' ) ) {
	define( 'PINPRESS_TRENDING_WEIGHT_VIEWS', 0.5 );
}

/**
 * Email Verification Settings
 */

// Require email verification before first login
if ( ! defined( 'PINPRESS_REQUIRE_EMAIL_VERIFICATION' ) ) {
	define( 'PINPRESS_REQUIRE_EMAIL_VERIFICATION', true );
}

// Email verification token expiration (in hours)
if ( ! defined( 'PINPRESS_EMAIL_VERIFICATION_EXPIRY' ) ) {
	define( 'PINPRESS_EMAIL_VERIFICATION_EXPIRY', 24 );
}

/**
 * Cache Settings
 */

// Cache expiration for user stats (in seconds)
if ( ! defined( 'PINPRESS_CACHE_EXPIRY_USER_STATS' ) ) {
	define( 'PINPRESS_CACHE_EXPIRY_USER_STATS', HOUR_IN_SECONDS );
}

// Cache expiration for trending pins (in seconds)
if ( ! defined( 'PINPRESS_CACHE_EXPIRY_TRENDING' ) ) {
	define( 'PINPRESS_CACHE_EXPIRY_TRENDING', HOUR_IN_SECONDS );
}

// Cache expiration for pin data (in seconds)
if ( ! defined( 'PINPRESS_CACHE_EXPIRY_PINS' ) ) {
	define( 'PINPRESS_CACHE_EXPIRY_PINS', 30 * MINUTE_IN_SECONDS );
}

/**
 * API Settings
 */

// Maximum items returned in REST API responses
if ( ! defined( 'PINPRESS_API_MAX_ITEMS' ) ) {
	define( 'PINPRESS_API_MAX_ITEMS', 100 );
}

// Default items returned per API page
if ( ! defined( 'PINPRESS_API_DEFAULT_PER_PAGE' ) ) {
	define( 'PINPRESS_API_DEFAULT_PER_PAGE', 20 );
}

/**
 * Security Settings
 */

// Require authentication for viewing user profiles
if ( ! defined( 'PINPRESS_REQUIRE_AUTH_FOR_PROFILES' ) ) {
	define( 'PINPRESS_REQUIRE_AUTH_FOR_PROFILES', false );
}

// Enable additional security logging
if ( ! defined( 'PINPRESS_ENABLE_SECURITY_LOG' ) ) {
	define( 'PINPRESS_ENABLE_SECURITY_LOG', defined( 'WP_DEBUG' ) && WP_DEBUG );
}

/**
 * Admin Settings
 */

// Posts per page in admin edit screens
if ( ! defined( 'PINPRESS_ADMIN_POSTS_PER_PAGE' ) ) {
	define( 'PINPRESS_ADMIN_POSTS_PER_PAGE', 50 );
}

// Enable admin dashboard widgets
if ( ! defined( 'PINPRESS_ENABLE_DASHBOARD_WIDGETS' ) ) {
	define( 'PINPRESS_ENABLE_DASHBOARD_WIDGETS', true );
}
