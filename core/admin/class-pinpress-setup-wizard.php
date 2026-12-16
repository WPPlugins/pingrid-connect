<?php
/**
 * Pingrid Setup Wizard.
 *
 * Guides administrators through initial site configuration after activation.
 *
 * @package Pingrid_Core
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Setup wizard class for Pingrid.
 */
final class Pinpress_Setup_Wizard {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return self
	 */
	public static function get_instance(): self {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — register hooks.
	 */
	private function __construct() {
		add_action( 'admin_menu', [ $this, 'add_wizard_page' ] );
		add_action( 'admin_init', [ $this, 'maybe_redirect' ] );
		add_action( 'admin_notices', [ $this, 'show_setup_notice' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		// AJAX handlers.
		add_action( 'wp_ajax_pinpress_wizard_save_branding', [ $this, 'ajax_save_branding' ] );
		add_action( 'wp_ajax_pinpress_wizard_save_settings', [ $this, 'ajax_save_settings' ] );
		add_action( 'wp_ajax_pinpress_wizard_complete', [ $this, 'ajax_complete' ] );
		add_action( 'wp_ajax_pinpress_wizard_dismiss_notice', [ $this, 'ajax_dismiss_notice' ] );
		add_action( 'wp_ajax_pinpress_wizard_create_pages', [ $this, 'ajax_create_pages' ] );
		add_action( 'wp_ajax_pinpress_wizard_save_image_search', [ $this, 'ajax_save_image_search' ] );
	}

	/**
	 * Register hidden admin page for the wizard.
	 */
	public function add_wizard_page(): void {
		add_submenu_page(
			'', // Hidden — no parent menu.
			__( 'Pingrid Setup Wizard', 'pingrid-connect' ),
			__( 'Setup Wizard', 'pingrid-connect' ),
			'manage_options',
			'pinpress-setup-wizard',
			[ $this, 'render_page' ]
		);
	}

	/**
	 * Auto-redirect to the wizard on first activation.
	 */
	public function maybe_redirect(): void {
		if ( ! get_transient( 'pinpress_activation_redirect' ) ) {
			return;
		}

		delete_transient( 'pinpress_activation_redirect' );

		// Guard against redirecting in edge cases.
		if ( wp_doing_ajax() ) {
			return;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		if ( is_network_admin() ) {
			return;
		}
		if ( isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Don't hijack another plugin's activation redirect.
		if ( isset( $_GET['activate'] ) && isset( $_GET['plugin'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		// Don't redirect if we're on a different plugin's setup page.
		if ( isset( $_GET['page'] ) && strpos( sanitize_text_field( wp_unslash( $_GET['page'] ) ), 'pinpress' ) === false ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		// Send new installs straight to the wizard.
		if ( ! get_option( 'pinpress_wizard_completed' ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=pinpress-setup-wizard' ) );
			exit;
		}
	}

	/**
	 * Show an admin notice suggesting the setup wizard.
	 */
	public function show_setup_notice(): void {
		if ( get_option( 'pinpress_wizard_completed' ) ) {
			return;
		}
		if ( get_option( 'pinpress_wizard_notice_dismissed' ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Don't show notice on the wizard page itself.
		$screen = get_current_screen();
		if ( $screen && 'admin_page_pinpress-setup-wizard' === $screen->id ) {
			return;
		}

		$wizard_url = admin_url( 'admin.php?page=pinpress-setup-wizard' );
		?>
		<div class="notice notice-info is-dismissible pinpress-wizard-notice">
			<p>
				<?php
				printf(
					/* translators: %s: URL to the setup wizard page */
					wp_kses(
						/* translators: %s: URL of the setup wizard screen */
						__( '<strong>Welcome to Pingrid!</strong> Run the <a href="%s">Setup Wizard</a> to configure your site.', 'pingrid-connect' ),
						[
							'strong' => [],
							'a'      => [ 'href' => [] ],
						]
					),
					esc_url( $wizard_url )
				);
				?>
			</p>
		</div>
		<?php
		wp_enqueue_script( 'jquery' );
		wp_add_inline_script(
			'jquery',
			sprintf(
				'jQuery(function($){$(document).on("click",".pinpress-wizard-notice .notice-dismiss",function(){$.post(%1$s,{action:"pinpress_wizard_dismiss_notice",_wpnonce:%2$s});});});',
				wp_json_encode( admin_url( 'admin-ajax.php' ) ),
				wp_json_encode( wp_create_nonce( 'pinpress_wizard_nonce' ) )
			)
		);
	}

	/**
	 * Enqueue wizard assets on the wizard page only.
	 *
	 * @param string $hook_suffix The current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( 'admin_page_pinpress-setup-wizard' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_media();

		wp_enqueue_style(
			'pinpress-setup-wizard',
			PINPRESS_CORE_URL . 'admin/css/setup-wizard.css',
			[],
			PINPRESS_CORE_VERSION
		);

		wp_enqueue_script(
			'pinpress-setup-wizard',
			PINPRESS_CORE_URL . 'admin/js/setup-wizard.js',
			[ 'jquery' ],
			PINPRESS_CORE_VERSION,
			true
		);

		$settings = get_option( 'pinpress_settings', Pinpress_Settings::get_defaults() );

		$vs_credentials = $settings['visual_search_credentials'] ?? [];

		// The curated demo importer ships only in the paid build. When it is not
		// present the wizard drops the Demo Content step entirely rather than
		// offer a control that leads nowhere.
		$demo_available = class_exists( 'Pinpress_Data_Importer' );
		$done_step      = $demo_available ? 7 : 6;

		wp_localize_script( 'pinpress-setup-wizard', 'pinpressWizard', [
			'ajaxUrl'                => admin_url( 'admin-ajax.php' ),
			'nonce'                  => wp_create_nonce( 'pinpress_wizard_nonce' ),
			'importNonce'            => wp_create_nonce( 'pinpress_import_nonce' ),
			'demoAvailable'          => $demo_available,
			'totalSteps'             => $done_step,
			'doneStep'               => $done_step,
			'siteUrl'                => home_url( '/' ),
			'settingsUrl'            => admin_url( 'edit.php?page=pinpress-settings' ),
			'createPinUrl'           => home_url( '/create-pin/' ),
			'currentLogo'            => get_theme_mod( 'custom_logo', 0 ),
			'currentAccentColor'     => $settings['accent_color'] ?? '#e60023',
			'currentTagline'         => get_bloginfo( 'description' ),
			'imageSearchConfigured'  => ! empty( $vs_credentials['client_email'] ) && ! empty( $vs_credentials['private_key'] ),
			'imageSearchEmail'       => $vs_credentials['client_email'] ?? '',
			'currentSettings'        => [
				'pins_per_page'         => $settings['pins_per_page'] ?? 20,
				'enable_comments'       => $settings['enable_comments'] ?? true,
				'enable_likes'          => $settings['enable_likes'] ?? true,
				'enable_saves'          => $settings['enable_saves'] ?? true,
				'enable_follows'        => $settings['enable_follows'] ?? true,
				'show_pin_titles'       => $settings['show_pin_titles'] ?? false,
				'feed_type'             => $settings['feed_type'] ?? 'hybrid',
				'default_board_privacy' => $settings['default_board_privacy'] ?? 'public',
				'moderate_new_pins'     => $settings['moderate_new_pins'] ?? false,
			],
		] );
	}

	/**
	 * Render the wizard page.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		include PINPRESS_CORE_PATH . 'admin/partials/setup-wizard-page.php';
	}

	/**
	 * Run environment checks for the wizard.
	 *
	 * @return array{passed: bool, checks: array<int, array>}
	 */
	public static function run_environment_checks(): array {
		$checks = [];
		$all_passed = true;

		// 1. PHP GD extension (required).
		$gd_loaded = extension_loaded( 'gd' );
		$checks[]  = [
			'label'    => __( 'PHP GD Extension', 'pingrid-connect' ),
			'status'   => $gd_loaded ? 'pass' : 'fail',
			'message'  => $gd_loaded
				? __( 'GD extension is loaded.', 'pingrid-connect' )
				: __( 'GD extension is required for image processing.', 'pingrid-connect' ),
			'required' => true,
		];
		if ( ! $gd_loaded ) {
			$all_passed = false;
		}

		// 2. Permalink structure not plain (required).
		$permalink_structure = get_option( 'permalink_structure' );
		$pretty_permalinks   = ! empty( $permalink_structure );
		$checks[]            = [
			'label'    => __( 'Pretty Permalinks', 'pingrid-connect' ),
			'status'   => $pretty_permalinks ? 'pass' : 'fail',
			'message'  => $pretty_permalinks
				? __( 'Pretty permalinks are enabled.', 'pingrid-connect' )
				: __( 'Plain permalinks are not supported. Please update your permalink structure.', 'pingrid-connect' ),
			'required' => true,
			'fix_url'  => $pretty_permalinks ? '' : admin_url( 'options-permalink.php' ),
		];
		if ( ! $pretty_permalinks ) {
			$all_passed = false;
		}

		// 3. Required pages exist (required).
		$required_pages  = [ 'login', 'register', 'create-pin', 'dashboard', 'settings', 'explore' ];
		$missing_pages   = [];
		foreach ( $required_pages as $slug ) {
			$page = get_page_by_path( $slug );
			if ( ! $page ) {
				$missing_pages[] = $slug;
			}
		}
		$pages_exist = empty( $missing_pages );
		$checks[]    = [
			'label'      => __( 'Required Pages', 'pingrid-connect' ),
			'status'     => $pages_exist ? 'pass' : 'fail',
			'message'    => $pages_exist
				? __( 'All required pages exist.', 'pingrid-connect' )
				: sprintf(
					/* translators: %s: comma-separated list of missing page slugs */
					__( 'Missing pages: %s', 'pingrid-connect' ),
					implode( ', ', $missing_pages )
				),
			'required'   => true,
			'can_create' => ! $pages_exist,
		];
		if ( ! $pages_exist ) {
			$all_passed = false;
		}

		// 4. WordPress memory limit >= 128MB (recommended).
		$memory_limit    = wp_convert_hr_to_bytes( WP_MEMORY_LIMIT );
		$min_memory      = 128 * 1024 * 1024; // 128 MB
		$memory_ok       = $memory_limit >= $min_memory;
		$checks[]        = [
			'label'    => __( 'WordPress Memory Limit', 'pingrid-connect' ),
			'status'   => $memory_ok ? 'pass' : 'warning',
			'message'  => $memory_ok
				? sprintf(
					/* translators: %s: current memory limit */
					__( 'Memory limit is %s.', 'pingrid-connect' ),
					WP_MEMORY_LIMIT
				)
				: sprintf(
					/* translators: %s: current memory limit */
					__( 'Memory limit is %s. 128MB or more is recommended.', 'pingrid-connect' ),
					WP_MEMORY_LIMIT
				),
			'required' => false,
		];

		// 5. User registration (reported only; enabling it is deferred to the
		// explicit "complete setup" step so merely opening the wizard never
		// changes a site-wide setting without the administrator's consent).
		$registration_enabled = (bool) get_option( 'users_can_register' );
		$checks[]             = [
			'label'    => __( 'User Registration', 'pingrid-connect' ),
			'status'   => $registration_enabled ? 'pass' : 'warning',
			'message'  => $registration_enabled
				? __( 'User registration is enabled.', 'pingrid-connect' )
				: __( 'User registration is off. Completing this wizard will turn it on so members can sign up.', 'pingrid-connect' ),
			'required' => false,
			'auto_fix' => false,
		];

		return [
			'passed' => $all_passed,
			'checks' => $checks,
		];
	}

	/**
	 * AJAX: Save branding settings (logo, accent color, tagline).
	 */
	public function ajax_save_branding(): void {
		check_ajax_referer( 'pinpress_wizard_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to do this.', 'pingrid-connect' ), 403 );
		}

		// Save logo.
		if ( isset( $_POST['logo_id'] ) ) {
			$logo_id = absint( $_POST['logo_id'] );
			if ( $logo_id > 0 ) {
				set_theme_mod( 'custom_logo', $logo_id );
			} else {
				remove_theme_mod( 'custom_logo' );
			}
		}

		// Save accent color — sync to both plugin settings and theme customizer.
		if ( isset( $_POST['accent_color'] ) ) {
			$accent_color = sanitize_hex_color( wp_unslash( $_POST['accent_color'] ) );
			if ( $accent_color ) {
				// Save to plugin settings.
				$settings                 = get_option( 'pinpress_settings', Pinpress_Settings::get_defaults() );
				$settings['accent_color'] = $accent_color;
				update_option( 'pinpress_settings', $settings );

				// Sync to theme customizer so CSS variable updates.
				set_theme_mod( 'pinpress_primary_color', $accent_color );
			}
		}

		// Save tagline.
		if ( isset( $_POST['tagline'] ) ) {
			$tagline = sanitize_text_field( wp_unslash( $_POST['tagline'] ) );
			update_option( 'blogdescription', $tagline );
		}

		wp_send_json_success( __( 'Branding saved.', 'pingrid-connect' ) );
	}

	/**
	 * AJAX: Save site settings (pins per page, toggles, default privacy).
	 */
	public function ajax_save_settings(): void {
		check_ajax_referer( 'pinpress_wizard_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to do this.', 'pingrid-connect' ), 403 );
		}

		$settings = get_option( 'pinpress_settings', Pinpress_Settings::get_defaults() );

		// Pins per page (clamped 1-100).
		if ( isset( $_POST['pins_per_page'] ) ) {
			$pins_per_page           = absint( wp_unslash( $_POST['pins_per_page'] ) );
			$pins_per_page           = max( 1, min( 100, $pins_per_page ) );
			$settings['pins_per_page'] = $pins_per_page;
		}

		// Boolean toggles.
		$toggles = [ 'enable_comments', 'enable_likes', 'enable_saves', 'enable_follows', 'moderate_new_pins', 'show_pin_titles' ];
		foreach ( $toggles as $toggle ) {
			if ( isset( $_POST[ $toggle ] ) ) {
				$settings[ $toggle ] = rest_sanitize_boolean( wp_unslash( $_POST[ $toggle ] ) );
			}
		}

		// Default board privacy.
		if ( isset( $_POST['default_board_privacy'] ) ) {
			$privacy = sanitize_text_field( wp_unslash( $_POST['default_board_privacy'] ) );
			if ( in_array( $privacy, [ 'public', 'private' ], true ) ) {
				$settings['default_board_privacy'] = $privacy;
			}
		}

		// Feed type.
		if ( isset( $_POST['feed_type'] ) ) {
			$feed_type = sanitize_text_field( wp_unslash( $_POST['feed_type'] ) );
			if ( in_array( $feed_type, [ 'hybrid', 'chronological', 'trending' ], true ) ) {
				$settings['feed_type'] = $feed_type;
			}
		}

		update_option( 'pinpress_settings', $settings );

		wp_send_json_success( __( 'Settings saved.', 'pingrid-connect' ) );
	}

	/**
	 * AJAX: Save image search (Google Cloud Vision) settings.
	 */
	public function ajax_save_image_search(): void {
		check_ajax_referer( 'pinpress_wizard_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'pingrid-connect' ) ], 403 );
		}

		$settings = get_option( 'pinpress_settings', Pinpress_Settings::get_defaults() );

		// Save enable toggle.
		if ( isset( $_POST['enable_visual_search'] ) ) {
			$settings['enable_visual_search'] = rest_sanitize_boolean( wp_unslash( $_POST['enable_visual_search'] ) );
		}

		$saved_email = '';

		// Process credentials JSON if provided.
		if ( ! empty( $_POST['credentials_raw'] ) ) {
			$raw = wp_unslash( $_POST['credentials_raw'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

			// Try decoding — handle multiple levels of slashing from jQuery + wp_magic_quotes.
			$decoded = json_decode( $raw, true );
			if ( null === $decoded ) {
				$decoded = json_decode( stripslashes( $raw ), true );
			}
			if ( null === $decoded ) {
				$decoded = json_decode( stripslashes( stripslashes( $raw ) ), true );
			}

			if (
				is_array( $decoded )
				&& ! empty( $decoded['type'] )
				&& 'service_account' === $decoded['type']
				&& ! empty( $decoded['client_email'] )
				&& ! empty( $decoded['private_key'] )
			) {
				$settings['visual_search_credentials'] = [
					'client_email' => sanitize_email( $decoded['client_email'] ),
					'private_key'  => $decoded['private_key'],
					'project_id'   => isset( $decoded['project_id'] ) ? sanitize_text_field( $decoded['project_id'] ) : '',
				];
				$saved_email = $settings['visual_search_credentials']['client_email'];

				// Clear cached access token.
				delete_transient( 'pinpress_vision_access_token' );
			} else {
				wp_send_json_error( [
					'message' => __( 'Invalid service account JSON. Ensure it contains "type": "service_account", "client_email", and "private_key" fields.', 'pingrid-connect' ),
				] );
			}
		}

		update_option( 'pinpress_settings', $settings );

		$response = [ 'message' => __( 'Image search settings saved.', 'pingrid-connect' ) ];
		if ( $saved_email ) {
			$response['email'] = $saved_email;
		}

		wp_send_json_success( $response );
	}

	/**
	 * AJAX: Mark the wizard as completed.
	 */
	public function ajax_complete(): void {
		check_ajax_referer( 'pinpress_wizard_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to do this.', 'pingrid-connect' ), 403 );
		}

		update_option( 'pinpress_wizard_completed', true );
		delete_option( 'pinpress_wizard_notice_dismissed' );

		// The administrator has explicitly completed the wizard, so now enable
		// registration for sign-up and social login.
		update_option( 'users_can_register', 1 );

		// Never let new registrants land on a privileged role. If the default
		// role can publish or edit others' content, or manage options, drop it
		// to subscriber; a non-privileged role (subscriber, contributor) is kept.
		$default_role = get_option( 'default_role' );
		$role_obj     = get_role( $default_role );
		if ( ! $role_obj
			|| $role_obj->has_cap( 'publish_posts' )
			|| $role_obj->has_cap( 'edit_others_posts' )
			|| $role_obj->has_cap( 'manage_options' ) ) {
			update_option( 'default_role', 'subscriber' );
		}

		wp_send_json_success( __( 'Setup complete!', 'pingrid-connect' ) );
	}

	/**
	 * AJAX: Dismiss the setup wizard admin notice.
	 */
	public function ajax_dismiss_notice(): void {
		check_ajax_referer( 'pinpress_wizard_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to do this.', 'pingrid-connect' ), 403 );
		}

		update_option( 'pinpress_wizard_notice_dismissed', true );

		wp_send_json_success();
	}

	/**
	 * AJAX: Create the required Pingrid pages.
	 */
	public function ajax_create_pages(): void {
		check_ajax_referer( 'pinpress_wizard_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to do this.', 'pingrid-connect' ), 403 );
		}

		if ( function_exists( 'pinpress_core_create_pages' ) ) {
			pinpress_core_create_pages();
			wp_send_json_success( __( 'Pages created successfully.', 'pingrid-connect' ) );
		} else {
			wp_send_json_error( __( 'Page creation function not available.', 'pingrid-connect' ), 500 );
		}
	}
}

// Initialize setup wizard.
Pinpress_Setup_Wizard::get_instance();
