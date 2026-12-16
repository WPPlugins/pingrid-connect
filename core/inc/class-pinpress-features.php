<?php
/**
 * Pingrid feature gate.
 *
 * Single source of truth for which features belong to the free tier and
 * which require a paid plan. Every premium branch in the codebase asks this
 * class rather than deciding for itself, so the split stays readable in one
 * place and the answer stays the same everywhere.
 *
 * The answer itself is not a licence check any more. There are two builds,
 * the paid modules ship only in one of them, and this reports which build is
 * running. Nothing to unlock means nothing to bypass.
 *
 * @package Pingrid_Core
 * @since   2.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Feature availability resolver.
 */
final class Pinpress_Features {

	/**
	 * Features available to everyone, including the WordPress.org build.
	 *
	 * Anything not listed in self::PREMIUM is free by default. This list is
	 * kept for documentation and for the settings screen, which groups
	 * controls by tier.
	 *
	 * @var string[]
	 */
	public const FREE = array(
		'pins',
		'boards',
		'topics',
		'likes',
		'saves',
		'follows',
		'comments',
		'share',
		'reports',
		'search',
		'profiles',
		/*
		 * Private boards. Listed here because that is what they have always
		 * been: the privacy filter reads the board's own term meta and has
		 * never asked the licence a question.
		 *
		 * It sat in the paid list instead, which made the pricing table
		 * wrong. Gating it now would be worse than wrong. The gate would
		 * have to stop new private boards without ever un-hiding an existing
		 * one, and a mistake there publishes somebody's private collection
		 * on the day their card expires. Not a risk worth taking for a
		 * feature that already works.
		 */
		'board_secret',
		'feed_chronological',
		'feed_trending',
		'pin_create_single',
		'pin_create_url',
		'video_mp4',
		'image_webp',
		'image_responsive_basic',
		'demo_starter',
	);

	/**
	 * Features that require an active paid plan.
	 *
	 * @var string[]
	 */
	public const PREMIUM = array(
		// Feed and discovery.
		'feed_algorithm',
		'related_pins_smart',

		// Boards.
		'board_sections',
		'board_collaboration',

		// Social.
		'notifications',
		'emoji_reactions',
		'messaging',
		'onboarding',

		// Media.
		'bulk_upload',
		// Video formats and auto-poster are free in every build.
		'image_avif',
		'image_responsive_full',
		'watermark',
		'cdn_offload',

		// Intelligence.
		'visual_search',
		'skin_tone_search',
		'ai_image_generation',

		// Operations.
		'moderation',
		'analytics',
		'leaderboard',
		'demo_full',

		// Monetization.
		'affiliate',
		'ads',
		'woo_pins',
		'pwa',

	);

	/**
	 * Features the service performs, rather than merely permits.
	 *
	 * The line between this list and the one above is one question: with the
	 * service unplugged, does the feature become wrong, or merely off?
	 *
	 * A watermark with no service still stamps a logo. Merely off. So it
	 * belongs above, and moving it here would mean paying to ship every
	 * customer's images through our bandwidth to buy a lock anyone picks in
	 * an afternoon.
	 *
	 * A spam network with no service knows nothing about spam. A push relay
	 * with no service cannot encrypt a payload and cannot survive five
	 * thousand subscribers on shared hosting. Those are wrong, not off, and
	 * they are the ones worth holding: holding them costs us almost nothing
	 * and no single site can reproduce them.
	 *
	 * Every key here is additionally verified server side against a signed
	 * grant. This list is only the cheap first answer, so that a free
	 * install never opens a socket to ask a question we already know the
	 * answer to.
	 *
	 * @var string[]
	 */
	public const NETWORK = array(
		'cloud_ranking',
		'cloud_spam',
		'cloud_ai',
		'cloud_push',
		'cloud_commerce',
		'cloud_fetch',
	);

	/**
	 * Cached premium state for the current request.
	 *
	 * @var bool|null
	 */
	private static ?bool $is_premium = null;

	/**
	 * Whether the site may use premium code.
	 *
	 * The licence belongs to the Pingrid theme, which bootstraps the SDK on
	 * after_setup_theme. This plugin loads earlier, on plugins_loaded, so an
	 * answer given before the theme is up is returned but not cached.
	 *
	 * Returns false whenever the SDK is unavailable, including when the site
	 * runs a different theme. A missing SDK must never unlock features,
	 * otherwise deleting a directory would be enough to bypass the paid tier.
	 *
	 * @return bool
	 */
	public static function is_pro(): bool {
		/*
		 * Not a licence check. There is nothing here to check, because the
		 * paid modules are not in the free build at all: no files, nothing
		 * to unlock, and therefore nothing anybody can patch out.
		 *
		 * The constant comes from core/pro.php, which ships only in the Pro
		 * download. So this reports which build is installed, a fact about
		 * the disk rather than a permission somebody granted, and it cannot
		 * disagree with reality the way a cached licence can.
		 *
		 * What is still worth paying for after the download is the pair this
		 * cannot give: the network, which needs a key our service
		 * recognises, and updates.
		 */
		return defined( 'PINPRESS_PRO' ) && PINPRESS_PRO;
	}

	/**
	 * Whether a given feature is available on this site.
	 *
	 * @param string $feature Feature key from self::FREE or self::PREMIUM.
	 * @return bool
	 */
	public static function has( string $feature ): bool {
		$paid = in_array( $feature, self::PREMIUM, true ) || in_array( $feature, self::NETWORK, true );

		$available = ! $paid || self::is_pro();

		/**
		 * Filter whether a Pingrid feature is available.
		 *
		 * Add-ons may grant a feature they implement themselves. This filter
		 * cannot unlock a plan the site has not paid for, because cloud-backed
		 * features are additionally verified server side.
		 *
		 * @since 2.0.0
		 *
		 * @param bool   $available Whether the feature is available.
		 * @param string $feature   Feature key.
		 */
		return (bool) apply_filters( 'pinpress_feature_enabled', $available, $feature );
	}

	/**
	 * Whether a feature key belongs to the paid tier.
	 *
	 * @param string $feature Feature key.
	 * @return bool
	 */
	public static function is_premium_feature( string $feature ): bool {
		return in_array( $feature, self::PREMIUM, true ) || in_array( $feature, self::NETWORK, true );
	}

	/**
	 * Whether a feature is performed by the service rather than the site.
	 *
	 * Used by the settings screens to say so plainly, because "this needs an
	 * internet connection to work" is something an owner should read before
	 * they switch it on, not discover afterwards.
	 *
	 * @param string $feature Feature key.
	 * @return bool
	 */
	public static function is_network_feature( string $feature ): bool {
		return in_array( $feature, self::NETWORK, true );
	}

	/**
	 * URL of the project home page.
	 *
	 * @return string
	 */
	public static function upgrade_url(): string {
		/**
		 * Filter the project URL shown when a feature is unavailable.
		 *
		 * @since 2.1.0
		 *
		 * @param string $url Project URL.
		 */
		return (string) apply_filters( 'pinpress_store_url', 'https://pingrid.themesic.com/' );
	}

	/**
	 * Render an inline notice for an unavailable feature.
	 *
	 * @param string $feature Feature key.
	 * @param string $message Message shown inside the notice.
	 * @return string HTML, empty when the feature is available.
	 */
	public static function upgrade_notice( string $feature, string $message = '' ): string {
		if ( self::has( $feature ) ) {
			return '';
		}

		if ( '' === $message ) {
			$message = __( 'This feature is not available on the current plan.', 'pingrid-connect' );
		}

		return sprintf(
			'<div class="pinpress-upgrade-notice"><p>%1$s</p></div>',
			esc_html( $message )
		);
	}

	/**
	 * Reset the cached premium state.
	 *
	 * Used after a licence change so the same request reflects the new plan.
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$is_premium = null;
	}
}
