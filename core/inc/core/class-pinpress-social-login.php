<?php
/**
 * Nextend Social Login integration for Pingrid.
 *
 * Renders social login buttons on custom login/register pages,
 * enforces Pingrid-specific user meta on social registration,
 * and shows an admin recommendation notice when NSL is not installed.
 *
 * @package Pingrid_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Pinpress_Social_Login {

	/**
	 * Initialize social login integration.
	 *
	 * If NSL is active, register all hooks.
	 * If not, show an admin recommendation notice.
	 */
	public static function init() {
		// AJAX handler for dismissing the recommendation notice (always register).
		add_action( 'wp_ajax_pinpress_dismiss_nsl_notice', array( __CLASS__, 'ajax_dismiss_notice' ) );

		if ( ! class_exists( 'NextendSocialLogin', false ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'render_recommendation_notice' ) );
			return;
		}

		// Render buttons on Pingrid login/register pages.
		add_action( 'pinpress_social_login_buttons', array( __CLASS__, 'render_buttons' ) );

		// When NSL registers a new user, set Pingrid-specific meta.
		add_action( 'nsl_register_new_user', array( __CLASS__, 'on_social_register' ), 10, 2 );

		// Force the member (subscriber) role for social registrations.
		add_filter( 'nsl_register_roles', array( __CLASS__, 'force_member_role' ) );

		// Redirect new social users to onboarding (all providers).
		$providers = array( 'google', 'facebook', 'twitter', 'apple', 'github', 'linkedin', 'discord', 'tiktok' );
		foreach ( $providers as $provider_name ) {
			add_filter( $provider_name . '_register_redirect_url', array( __CLASS__, 'redirect_to_onboarding' ), 10, 2 );
			add_filter( $provider_name . '_login_redirect_url', array( __CLASS__, 'redirect_to_home' ), 10, 2 );
		}

		// Universal fallback: redirect after NSL registration if onboarding not complete.
		add_action( 'nsl_register_new_user', array( __CLASS__, 'maybe_redirect_to_onboarding' ), 20, 2 );
	}

	/**
	 * Render a dismissible admin notice recommending Nextend Social Login.
	 */
	public static function render_recommendation_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Check if the notice was already dismissed.
		if ( get_user_meta( get_current_user_id(), '_pinpress_nsl_notice_dismissed', true ) ) {
			return;
		}

		// Only show on the plugins page and Pingrid settings pages.
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		$allowed_screens = array( 'plugins', 'posts_page_pinpress-settings' );
		if ( ! in_array( $screen->id, $allowed_screens, true ) ) {
			return;
		}

		$install_url = admin_url( 'plugin-install.php?s=nextend+social+login&tab=search&type=term' );
		?>
		<div class="notice notice-info is-dismissible pinpress-nsl-notice">
			<p>
				<strong><?php esc_html_e( 'Pingrid', 'pingrid-connect' ); ?>:</strong>
				<?php
				printf(
					/* translators: %s: Install plugin link */
					esc_html__( 'For Google social login, we recommend installing Nextend Social Login. %s', 'pingrid-connect' ),
					'<a href="' . esc_url( $install_url ) . '">' . esc_html__( 'Install Now', 'pingrid-connect' ) . '</a>'
				);
				?>
			</p>
		</div>
		<?php
		wp_enqueue_script( 'jquery' );
		wp_add_inline_script(
			'jquery',
			sprintf(
				'jQuery(function($){$(".pinpress-nsl-notice").on("click",".notice-dismiss",function(){$.post(%1$s,{action:"pinpress_dismiss_nsl_notice",nonce:%2$s});});});',
				wp_json_encode( admin_url( 'admin-ajax.php' ) ),
				wp_json_encode( wp_create_nonce( 'pinpress_dismiss_nsl_notice' ) )
			)
		);
	}

	/**
	 * AJAX handler to dismiss the NSL recommendation notice.
	 */
	public static function ajax_dismiss_notice() {
		check_ajax_referer( 'pinpress_dismiss_nsl_notice', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}

		update_user_meta( get_current_user_id(), '_pinpress_nsl_notice_dismissed', true );
		wp_send_json_success();
	}

	/**
	 * Render NSL social login buttons.
	 */
	public static function render_buttons() {
		if ( ! class_exists( 'NextendSocialLogin', false ) ) {
			return;
		}

		// Escaped late, on output, against an allowlist that covers the markup
		// Nextend's buttons are made of: links, labels and inline icons.
		$allowed = array(
			'div'     => array(
				'class' => true,
				'id'    => true,
				'style' => true,
			),
			'a'       => array(
				'href'          => true,
				'class'         => true,
				'id'            => true,
				'rel'           => true,
				'target'        => true,
				'title'         => true,
				'style'         => true,
				'role'          => true,
				'aria-label'    => true,
				'data-provider' => true,
				'data-href'     => true,
			),
			'button'  => array(
				'class'         => true,
				'id'            => true,
				'type'          => true,
				'style'         => true,
				'aria-label'    => true,
				'data-provider' => true,
			),
			'span'    => array(
				'class'       => true,
				'style'       => true,
				'aria-hidden' => true,
			),
			'img'     => array(
				'src'    => true,
				'alt'    => true,
				'class'  => true,
				'width'  => true,
				'height' => true,
			),
			'ul'      => array( 'class' => true ),
			'li'      => array( 'class' => true ),
			'p'       => array( 'class' => true ),
			'svg'     => array(
				'class'       => true,
				'xmlns'       => true,
				'xmlns:xlink' => true,
				'viewbox'     => true,
				'width'       => true,
				'height'      => true,
				'fill'        => true,
				'style'       => true,
				'aria-hidden' => true,
				'focusable'   => true,
			),
			'g'       => array(
				'fill'      => true,
				'stroke'    => true,
				'transform' => true,
				'class'     => true,
			),
			'path'    => array(
				'd'         => true,
				'fill'      => true,
				'fill-rule' => true,
				'clip-rule' => true,
				'stroke'    => true,
				'class'     => true,
			),
			'circle'  => array(
				'cx'   => true,
				'cy'   => true,
				'r'    => true,
				'fill' => true,
			),
			'rect'    => array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
				'fill'   => true,
			),
			'polygon' => array(
				'points' => true,
				'fill'   => true,
			),
			'defs'    => array(),
			'use'     => array(
				'href'       => true,
				'xlink:href' => true,
			),
		);

		echo wp_kses( NextendSocialLogin::renderButtonsWithContainer(), $allowed );
	}

	/**
	 * Handle new user registration via social login.
	 *
	 * @param int    $user_id  The newly created user ID.
	 * @param object $provider The NSL provider instance.
	 */
	public static function on_social_register( $user_id, $provider ) {
		// OAuth providers already verified the email — mark it so Pingrid login works.
		update_user_meta( $user_id, '_pinpress_email_verified', true );
	}

	/**
	 * Force the member (subscriber) role for social registrations.
	 *
	 * Least privilege: the plugin grants subscribers their own pin
	 * capabilities on activation, so a social member can create pins without
	 * WordPress's contributor post-editing caps.
	 *
	 * @param array $roles Default roles from NSL.
	 * @return array
	 */
	public static function force_member_role( $roles ) {
		return array( 'subscriber' );
	}

	/**
	 * Fallback: redirect new social users to onboarding if the provider-specific
	 * filter didn't fire (e.g., for providers not in the known list).
	 *
	 * @param int    $user_id  The newly created user ID.
	 * @param object $provider The NSL provider instance.
	 */
	public static function maybe_redirect_to_onboarding( $user_id, $provider ) {
		if ( ! get_user_meta( $user_id, '_pinpress_onboarding_complete', true ) ) {
			// Set a transient so the next page load redirects to onboarding.
			set_transient( 'pinpress_onboarding_redirect_' . $user_id, true, 60 );
		}
	}

	/**
	 * Redirect new social users to the onboarding wizard (all providers).
	 *
	 * @param string $url      Default redirect URL.
	 * @param object $provider The NSL provider instance.
	 * @return string
	 */
	public static function redirect_to_onboarding( $url, $provider ) {
		return function_exists( 'pinpress_get_page_url' ) ? pinpress_get_page_url( 'onboarding' ) : home_url( '/onboarding' );
	}

	/**
	 * Redirect existing social users to home instead of wp-admin (all providers).
	 *
	 * @param string $url      Default redirect URL.
	 * @param object $provider The NSL provider instance.
	 * @return string
	 */
	public static function redirect_to_home( $url, $provider ) {
		return home_url( '/' );
	}
}
