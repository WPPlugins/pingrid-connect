<?php
/**
 * Authentication Handler for Pingrid
 *
 * Handles custom login, registration, email verification, and user management
 *
 * @package Pingrid_Core
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Redirect wp-login.php to custom login page (disabled - use separate routes)
 * Admin login: /wp-login.php and /wp-admin
 * Customer login: /login (custom page)
 */
// Redirect disabled - keeping wp-login.php for admin use

/**
 * Handle AJAX Login Form Submission
 */
function pinpress_core_handle_login_form() {
    // Verify nonce
    check_ajax_referer('pinpress_login_nonce', 'nonce');

    // Get and sanitize input
    $email = isset($_POST['user_email']) ? sanitize_email( wp_unslash( $_POST['user_email'] ) ) : '';
    $password = isset($_POST['user_password']) ? wp_unslash($_POST['user_password']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password is hashed and compared verbatim, so sanitising it would change what the user typed; wp_unslash is already applied
    $remember = isset($_POST['remember_me']) && $_POST['remember_me'] === 'on';

    // Validation
    if (empty($email) || empty($password)) {
        wp_send_json_error(array('message' => 'Email and password are required.'));
    }

    if (!is_email($email)) {
        wp_send_json_error(array('message' => 'Invalid email address.'));
    }

    // Check rate limiting
    $rate_limit_check = pinpress_core_login_rate_limit($email);
    if (is_wp_error($rate_limit_check)) {
        wp_send_json_error(array('message' => $rate_limit_check->get_error_message()));
    }

    // Get user by email
    $user = get_user_by('email', $email);

    if (!$user) {
        pinpress_core_track_login_attempt($email, false);
        wp_send_json_error(array('message' => 'Invalid email or password.'));
    }

    // Attempt login with WordPress
    $credentials = array(
        'user_login'    => $user->user_login,
        'user_password' => $password,
        'remember'      => $remember,
    );

    $login_result = wp_signon($credentials, false);

    if (is_wp_error($login_result)) {
        pinpress_core_track_login_attempt($email, false);
        wp_send_json_error(array('message' => 'Invalid email or password.'));
    }

    // Members sign in here; staff (authors, editors, admins) use /wp-admin.
    // Keyed off capability rather than a role name, so it holds whether the
    // member is a subscriber or a legacy contributor.
    $is_staff = user_can( $login_result, 'edit_others_posts' ) || user_can( $login_result, 'manage_options' );

    if ( $is_staff ) {
        wp_logout();
        wp_send_json_error(array(
            'message' => 'Admin and staff users must login via /wp-admin. This page is for member logins only.',
            'redirect_url' => wp_login_url()
        ));
    }

    // Check if customer email is verified
    $is_verified = get_user_meta($login_result->ID, '_pinpress_email_verified', true);
    if (!$is_verified) {
        wp_logout();
        wp_send_json_error(array(
            'message' => 'Please verify your email before logging in. Check your inbox for the verification link.',
            'requires_verification' => true,
            'redirect_url' => home_url('/verify-email')
        ));
    }

    // Clear login attempts on successful login
    pinpress_core_track_login_attempt($email, true);

    // Determine redirect URL
    $redirect_to = isset($_POST['redirect_to']) ? esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ) : home_url('/');

    wp_send_json_success(array(
        'message' => 'Login successful!',
        'redirect_url' => $redirect_to
    ));
}
add_action('wp_ajax_nopriv_pinpress_login', 'pinpress_core_handle_login_form');

/**
 * Handle AJAX Registration Form Submission
 */
function pinpress_core_handle_register_form() {
    // Registration is WordPress' decision, not this plugin's. With membership
    // switched off on the site, this handler creates nobody.
    if ( ! get_option( 'users_can_register' ) ) {
        wp_send_json_error(
            array( 'message' => __( 'Registration is currently closed on this site.', 'pingrid-connect' ) ),
            403
        );
    }

    // Verify nonce
    check_ajax_referer('pinpress_register_nonce', 'nonce');

    // Get and sanitize input
    $email = isset($_POST['user_email']) ? sanitize_email( wp_unslash( $_POST['user_email'] ) ) : '';
    $display_name = isset($_POST['display_name']) ? sanitize_text_field( wp_unslash( $_POST['display_name'] ) ) : '';
    $password = isset($_POST['user_password']) ? wp_unslash($_POST['user_password']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password is hashed and compared verbatim, so sanitising it would change what the user typed; wp_unslash is already applied
    $terms_accepted = isset($_POST['terms_accepted']) && $_POST['terms_accepted'] === 'on';

    // Validation
    if (empty($email) || empty($display_name) || empty($password)) {
        wp_send_json_error(array('message' => 'All fields are required.'));
    }

    if (!is_email($email)) {
        wp_send_json_error(array('message' => 'Invalid email address.'));
    }

    if (email_exists($email)) {
        wp_send_json_error(array('message' => 'This email is already registered.'));
    }

    if (strlen($password) < 8) {
        wp_send_json_error(array('message' => 'Password must be at least 8 characters.'));
    }

    if (!$terms_accepted) {
        wp_send_json_error(array('message' => 'You must accept the terms of service.'));
    }

    // Generate username from email
    $username = sanitize_user(current(explode('@', $email)), true);

    // Make username unique if it already exists
    if (username_exists($username)) {
        $username = $username . wp_rand(100, 9999);
    }

    // Create the member as a subscriber (least privilege). The plugin grants
    // the subscriber role its own pin capabilities on activation, so a member
    // can create pins without WordPress's contributor post-editing caps.
    $user_id = wp_insert_user(array(
        'user_login'   => $username,
        'user_email'   => $email,
        'user_pass'    => $password,
        'display_name' => $display_name,
        'role'         => 'subscriber',
    ));

    if (is_wp_error($user_id)) {
        wp_send_json_error(array('message' => $user_id->get_error_message()));
    }

    // Mark email as not verified initially
    update_user_meta($user_id, '_pinpress_email_verified', false);

    // Send verification email
    $verification_result = pinpress_core_send_verification_email($user_id);

    if (is_wp_error($verification_result)) {
        wp_send_json_error(array('message' => 'Account created but verification email failed. Please contact support.'));
    }

    wp_send_json_success(array(
        'message' => 'Account created successfully! Please check your email to verify.',
        'redirect_url' => home_url('/verify-email')
    ));
}
// The handler is only reachable on a site that accepts registrations, and it
// re-checks the option itself in case the setting changes mid-request.
if ( get_option( 'users_can_register' ) ) {
    add_action('wp_ajax_nopriv_pinpress_register', 'pinpress_core_handle_register_form');
}

/**
 * Send Email Verification
 */
function pinpress_core_send_verification_email($user_id) {
    $user = get_userdata($user_id);
    if (!$user) {
        return new WP_Error('invalid_user', 'User not found.');
    }

    // Generate secure token
    $token = wp_generate_password(32, false);
    $token_hash = wp_hash_password($token);

    // Save token and timestamp
    update_user_meta($user_id, '_pinpress_email_verification_token', $token_hash);
    update_user_meta($user_id, '_pinpress_email_verification_sent', time());

    // Create verification URL
    $verification_url = add_query_arg(
        array(
            'action' => 'verify_email',
            'user_id' => $user_id,
            'token' => $token,
        ),
        home_url('/verify-email')
    );

    // Email subject and content
    $subject = sprintf('Verify your email - %s', get_bloginfo('name'));
    $message = sprintf(
        "Hi %s,\n\nWelcome to %s!\n\nPlease click the link below to verify your email:\n%s\n\nThis link will expire in 24 hours.\n\nIf you didn't create this account, please ignore this email.",
        $user->display_name,
        get_bloginfo('name'),
        $verification_url
    );

    // Prefer the branded HTML template; fall back to the plain-text body
    // above when it is unavailable so verification never silently fails.
    $html = pinpress_core_verification_email_html($verification_url);

    if ('' !== $html) {
        $sent = wp_mail(
            $user->user_email,
            $subject,
            $html,
            array('Content-Type: text/html; charset=UTF-8')
        );
    } else {
        $sent = wp_mail($user->user_email, $subject, $message, array('Content-Type: text/plain; charset=UTF-8'));
    }

    if (!$sent) {
        return new WP_Error('email_failed', 'Failed to send verification email.');
    }

    return true;
}

/**
 * Render the branded HTML verification email from the theme template.
 *
 * The template carries the site logo, colours and copy. Dynamic values travel
 * as {tokens} swapped in after the template renders.
 *
 * It ships with this plugin. A theme may override it by placing a copy at
 * pingrid/email-verification.php. Until the theme and the engine were split
 * this looked only in the theme, at core/templates/ - a path that stopped
 * existing when core/ left the theme, so the branded email rendered as nothing
 * and every registration went out without it.
 *
 * @param string $verification_url Absolute verification URL.
 * @return string Rendered HTML, or '' when the template cannot be read.
 */
function pinpress_core_verification_email_html($verification_url) {
    $override = get_theme_file_path( 'pingrid/email-verification.php' );
    $template = is_readable( $override )
        ? $override
        : PINPRESS_CORE_PATH . 'templates/email-verification.php';

    if (!is_readable($template)) {
        return '';
    }

    ob_start();
    include $template;
    $html = (string) ob_get_clean();

    return strtr(
        $html,
        array(
            '{verification_url}' => esc_url($verification_url),
            '{home_url}'         => esc_url(home_url('/')),
        )
    );
}

/**
 * Verify Email Token from URL (GET method - kept for backwards compatibility)
 * SECURITY: Added rate limiting to prevent brute force attacks
 */
function pinpress_core_verify_email_token() {
    if (!isset($_GET['action']) || sanitize_text_field( wp_unslash( $_GET['action'] ) ) !== 'verify_email') {
        return;
    }

    $user_id = isset($_GET['user_id']) ? intval($_GET['user_id']) : 0;
    $token = isset($_GET['token']) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';

    if (!$user_id || !$token) {
        wp_safe_redirect(home_url('/verify-email?verified=error'));
        exit;
    }

    // SECURITY: Rate limit verification attempts by IP
    $ip_address = pinpress_get_client_ip();
    $rate_limit_key = 'pinpress_verify_attempts_' . md5($ip_address . '_' . $user_id);
    $attempts = get_transient($rate_limit_key);

    if ($attempts && $attempts >= 5) {
        wp_safe_redirect(home_url('/verify-email?verified=rate_limited'));
        exit;
    }

    // Get stored token and timestamp
    $stored_token = get_user_meta($user_id, '_pinpress_email_verification_token', true);
    $sent_time = get_user_meta($user_id, '_pinpress_email_verification_sent', true);

    if (!$stored_token || !$sent_time) {
        // Track failed attempt
        set_transient($rate_limit_key, ($attempts ? $attempts + 1 : 1), 15 * MINUTE_IN_SECONDS);
        wp_safe_redirect(home_url('/verify-email?verified=error'));
        exit;
    }

    // Check if token has expired (24 hours)
    if (time() - $sent_time > 24 * 60 * 60) {
        wp_safe_redirect(home_url('/verify-email?verified=expired'));
        exit;
    }

    // SECURITY: Use constant-time comparison to prevent timing attacks
    if (!wp_check_password($token, $stored_token)) {
        // Track failed attempt
        set_transient($rate_limit_key, ($attempts ? $attempts + 1 : 1), 15 * MINUTE_IN_SECONDS);
        wp_safe_redirect(home_url('/verify-email?verified=error'));
        exit;
    }

    // Clear rate limit on success
    delete_transient($rate_limit_key);

    // Mark email as verified and clean up
    update_user_meta($user_id, '_pinpress_email_verified', true);
    delete_user_meta($user_id, '_pinpress_email_verification_token');
    delete_user_meta($user_id, '_pinpress_email_verification_sent');

    // The account is verified. The member signs in with the password they set
    // at registration; we deliberately do not open a session straight from a
    // link in an email. They land on onboarding once signed in.
    wp_safe_redirect(
        add_query_arg(
            array(
                'verified'    => '1',
                'redirect_to' => rawurlencode( home_url( '/onboarding' ) ),
            ),
            home_url( '/login' )
        )
    );
    exit;
}
add_action('init', 'pinpress_core_verify_email_token', 1);

/**
 * AJAX handler for email verification (POST method - more secure)
 * This is the recommended method for verification
 */
function pinpress_core_ajax_verify_email() {
    check_ajax_referer('pinpress_verify_email_nonce', 'nonce');

    $user_id = isset($_POST['user_id']) ? intval($_POST['user_id']) : 0;
    $token = isset($_POST['token']) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';

    if (!$user_id || !$token) {
        wp_send_json_error(array('message' => __('Invalid verification data.', 'pingrid-connect')));
    }

    // SECURITY: Rate limit verification attempts
    $ip_address = pinpress_get_client_ip();
    $rate_limit_key = 'pinpress_verify_attempts_' . md5($ip_address . '_' . $user_id);
    $attempts = get_transient($rate_limit_key);

    if ($attempts && $attempts >= 5) {
        wp_send_json_error(array(
            'message' => __('Too many verification attempts. Please try again in 15 minutes.', 'pingrid-connect'),
            'rate_limited' => true
        ));
    }

    // Get stored token and timestamp
    $stored_token = get_user_meta($user_id, '_pinpress_email_verification_token', true);
    $sent_time = get_user_meta($user_id, '_pinpress_email_verification_sent', true);

    if (!$stored_token || !$sent_time) {
        set_transient($rate_limit_key, ($attempts ? $attempts + 1 : 1), 15 * MINUTE_IN_SECONDS);
        wp_send_json_error(array('message' => __('Invalid or expired verification link.', 'pingrid-connect')));
    }

    // Check if token has expired (24 hours)
    if (time() - $sent_time > 24 * 60 * 60) {
        wp_send_json_error(array(
            'message' => __('Verification link has expired. Please request a new one.', 'pingrid-connect'),
            'expired' => true
        ));
    }

    // Verify token
    if (!wp_check_password($token, $stored_token)) {
        set_transient($rate_limit_key, ($attempts ? $attempts + 1 : 1), 15 * MINUTE_IN_SECONDS);
        wp_send_json_error(array('message' => __('Invalid verification code.', 'pingrid-connect')));
    }

    // Clear rate limit on success
    delete_transient($rate_limit_key);

    // Mark email as verified and clean up
    update_user_meta($user_id, '_pinpress_email_verified', true);
    delete_user_meta($user_id, '_pinpress_email_verification_token');
    delete_user_meta($user_id, '_pinpress_email_verification_sent');

    // The account is verified. The member signs in with the password they set
    // at registration; we deliberately do not open a session from a verification
    // token. They land on onboarding once signed in.
    wp_send_json_success(array(
        'message' => __('Email verified! Please sign in to continue.', 'pingrid-connect'),
        'redirect_url' => add_query_arg(
            array(
                'verified'    => '1',
                'redirect_to' => rawurlencode( home_url( '/onboarding' ) ),
            ),
            home_url( '/login' )
        ),
    ));
}
add_action('wp_ajax_nopriv_pinpress_verify_email', 'pinpress_core_ajax_verify_email');
add_action('wp_ajax_pinpress_verify_email', 'pinpress_core_ajax_verify_email');

/**
 * Get client IP address securely
 */
function pinpress_get_client_ip() {
    $ip = '';

    /**
     * Filter the list of trusted proxy IP headers.
     *
     * EMPTY BY DEFAULT. A client can send any value for CF-Connecting-IP,
     * X-Forwarded-For, etc., so trusting one on a site that is not actually
     * behind that proxy lets an attacker forge a fresh IP on every request and
     * walk straight through the IP-keyed rate limits (login brute force, search,
     * scrape). Only add a header here once you have confirmed every request
     * really arrives through that proxy - e.g. 'HTTP_CF_CONNECTING_IP' behind
     * Cloudflare, ideally after also checking REMOTE_ADDR against its ranges.
     *
     * @since 1.0.0
     * @param string[] $trusted_headers Array of trusted $_SERVER header keys.
     */
    $trusted_headers = apply_filters( 'pinpress_trusted_ip_headers', array() );

    // Check trusted proxy headers first, then fall back to REMOTE_ADDR
    $headers = array_merge( $trusted_headers, array( 'REMOTE_ADDR' ) );

    foreach ($headers as $header) {
        if (!empty($_SERVER[$header])) {
            $ip = sanitize_text_field( wp_unslash( $_SERVER[$header] ) );
            // X-Forwarded-For can contain multiple IPs, take the first (leftmost = client IP)
            if (strpos($ip, ',') !== false) {
                $ips = explode(',', $ip);
                $ip = trim($ips[0]);
            }
            break;
        }
    }

    // Validate IP
    if (filter_var($ip, FILTER_VALIDATE_IP)) {
        return $ip;
    }

    return '0.0.0.0';
}

/**
 * Check Rate Limiting for Login
 */
function pinpress_core_login_rate_limit($email) {
    // Check per-email rate limit (5 attempts per 15 minutes)
    $attempts_key = 'pinpress_login_attempts_' . md5($email);
    $attempts = get_transient($attempts_key);

    if ($attempts && $attempts >= 5) {
        return new WP_Error('rate_limit', 'Too many login attempts. Please try again in 15 minutes.');
    }

    // Check per-IP rate limit (30 attempts per hour)
    $ip = pinpress_get_client_ip();
    $ip_key = 'pinpress_login_ip_' . wp_hash( $ip );
    $ip_attempts = (int) get_transient( $ip_key );
    if ( $ip_attempts >= 30 ) {
        return new WP_Error( 'rate_limit', __( 'Too many login attempts from this location. Please try again later.', 'pingrid-connect' ) );
    }

    return true;
}

/**
 * Track Login Attempts
 */
function pinpress_core_track_login_attempt($email, $success) {
    $attempts_key = 'pinpress_login_attempts_' . md5($email);

    $ip = pinpress_get_client_ip();
    $ip_key = 'pinpress_login_ip_' . wp_hash( $ip );

    if ($success) {
        // Clear only this account's counter on success. The per-IP counter is
        // deliberately left to expire on its own: clearing it on any successful
        // login would let an attacker with one valid account reset the shared
        // per-IP limit at will and carry on password-spraying other accounts.
        delete_transient($attempts_key);
    } else {
        // Increment failed attempts (per-email)
        $attempts = get_transient($attempts_key);
        $attempts = $attempts ? $attempts + 1 : 1;
        set_transient($attempts_key, $attempts, 15 * 60); // 15 minutes

        // Increment failed attempts (per-IP)
        $ip_attempts = (int) get_transient( $ip_key );
        set_transient( $ip_key, $ip_attempts + 1, HOUR_IN_SECONDS );
    }
}

/**
 * Prevent Admin Access for Non-Admin Users
 */
function pinpress_core_prevent_admin_access() {
    if (!is_user_logged_in()) {
        return;
    }

    /**
     * Whether members are kept out of wp-admin.
     *
     * A sensible default for a pinning community, but this plugin also runs on
     * sites that are an ordinary blog with pins attached, and locking every
     * subscriber and contributor out of the dashboard with no way to say no is
     * not a decision a plugin gets to make unilaterally.
     *
     * @param bool $block Whether to redirect members away from wp-admin.
     */
    $block = function_exists( 'pinpress_get_setting' )
        ? (bool) pinpress_get_setting( 'block_admin_access', false )
        : false;

    if ( ! apply_filters( 'pinpress_block_admin_access', (bool) $block ) ) {
        return;
    }

    if ( ! is_admin() || wp_doing_ajax() ) {
        return;
    }

    // Capabilities, not role names. Anyone who can write, moderate, upload or
    // manage anything has work to do in the dashboard, whether they are a
    // contributor, a shop manager or a role some other plugin invented.
    $dashboard_caps = array(
        'edit_posts',
        'upload_files',
        'moderate_comments',
        'edit_pages',
        'list_users',
        'manage_options',
        'edit_theme_options',
    );

    foreach ( $dashboard_caps as $cap ) {
        if ( current_user_can( $cap ) ) {
            return;
        }
    }

    // Members also keep their own profile screen, so they can change their
    // password or email without being bounced to the front page.
    global $pagenow;
    if ( in_array( $pagenow, array( 'profile.php', 'admin-post.php', 'user-edit.php' ), true ) ) {
        return;
    }

    wp_safe_redirect( home_url( '/' ) );
    exit;
}
add_action('admin_init', 'pinpress_core_prevent_admin_access');

/**
 * Check if User Email is Verified
 */
function pinpress_core_is_user_verified($user_id = null) {
    if ($user_id === null) {
        $user_id = get_current_user_id();
    }

    if (!$user_id) {
        return false;
    }

    return (bool) get_user_meta($user_id, '_pinpress_email_verified', true);
}

/*
 * Email verification is enforced at login (pinpress_core_handle_login_form):
 * an unverified account cannot obtain a session, so a per-action check here was
 * dead - its body had been commented out for a long time. Removed rather than
 * left as misleading vestigial code hooked onto five actions.
 */

/**
 * Resend Verification Email
 */
function pinpress_core_resend_verification() {
    check_ajax_referer('pinpress_save_nonce', 'nonce');

    if (!is_user_logged_in()) {
        wp_send_json_error(array('message' => 'You must be logged in.'));
    }

    $user_id = get_current_user_id();

    // Check if already verified
    if (pinpress_core_is_user_verified($user_id)) {
        wp_send_json_error(array('message' => 'Your email is already verified.'));
    }

    // Check if email was sent recently to prevent spam
    $last_sent = get_user_meta($user_id, '_pinpress_email_verification_sent', true);
    if ($last_sent && (time() - $last_sent) < 60) {
        wp_send_json_error(array('message' => 'Please wait 1 minute before requesting another email.'));
    }

    // Send verification email
    $result = pinpress_core_send_verification_email($user_id);

    if (is_wp_error($result)) {
        wp_send_json_error(array('message' => $result->get_error_message()));
    }

    wp_send_json_success(array('message' => 'Verification email sent!'));
}
add_action('wp_ajax_pinpress_resend_verification', 'pinpress_core_resend_verification');
add_action('wp_ajax_nopriv_pinpress_resend_verification', 'pinpress_core_resend_verification');

/**
 * Custom Login Redirect Filter
 */
function pinpress_core_login_redirect($redirect_to, $requested_redirect_to, $user) {
    if (!is_wp_error($user)) {
        return $requested_redirect_to ? $requested_redirect_to : home_url('/');
    }
    return $redirect_to;
}
add_filter('login_redirect', 'pinpress_core_login_redirect', 10, 3);

/**
 * Handle User Logout
 */
function pinpress_core_handle_logout() {
    // Verify nonce
    check_ajax_referer('pinpress_save_nonce', 'nonce');

    if (is_user_logged_in()) {
        wp_logout();
    }

    wp_send_json_success(array(
        'message' => 'You have been logged out successfully.',
        'redirect_url' => home_url('/')
    ));
}
add_action('wp_ajax_pinpress_logout', 'pinpress_core_handle_logout');
add_action('wp_ajax_nopriv_pinpress_logout', 'pinpress_core_handle_logout');

/**
 * Create Required WordPress Pages
 */
function pinpress_core_create_pages() {
    $pages = array(
        array(
            'post_title'  => 'Login',
            'post_name'   => 'login',
            'post_type'   => 'page',
            'post_status' => 'publish',
            'meta_input'  => array(
                '_wp_page_template' => 'page-login.php'
            )
        ),
        array(
            'post_title'  => 'Register',
            'post_name'   => 'register',
            'post_type'   => 'page',
            'post_status' => 'publish',
            'meta_input'  => array(
                '_wp_page_template' => 'page-register.php'
            )
        ),
        array(
            'post_title'  => 'Verify Email',
            'post_name'   => 'verify-email',
            'post_type'   => 'page',
            'post_status' => 'publish',
            'meta_input'  => array(
                '_wp_page_template' => 'page-verify-email.php'
            )
        ),
        array(
            'post_title'  => 'Create Pin',
            'post_name'   => 'create-pin',
            'post_type'   => 'page',
            'post_status' => 'publish',
            'meta_input'  => array(
                '_wp_page_template' => 'page-create-pin.php'
            )
        ),
        array(
            'post_title'  => 'Dashboard',
            'post_name'   => 'dashboard',
            'post_type'   => 'page',
            'post_status' => 'publish',
            'meta_input'  => array(
                '_wp_page_template' => 'page-dashboard.php'
            )
        ),
        array(
            'post_title'  => 'Settings',
            'post_name'   => 'settings',
            'post_type'   => 'page',
            'post_status' => 'publish',
            'meta_input'  => array(
                '_wp_page_template' => 'page-settings.php'
            )
        ),
        array(
            'post_title'  => 'Following',
            'post_name'   => 'following',
            'post_type'   => 'page',
            'post_status' => 'publish',
            'meta_input'  => array(
                '_wp_page_template' => 'page-following.php'
            )
        ),
        array(
            'post_title'  => 'Explore',
            'post_name'   => 'explore',
            'post_type'   => 'page',
            'post_status' => 'publish',
            'meta_input'  => array(
                '_wp_page_template' => 'page-explore.php'
            )
        ),
        array(
            'post_title'  => 'Onboarding',
            'post_name'   => 'onboarding',
            'post_type'   => 'page',
            'post_status' => 'publish',
            'meta_input'  => array(
                '_wp_page_template' => 'page-onboarding.php'
            )
        ),
    );

    foreach ($pages as $page) {
        // Check if page already exists
        $existing = get_page_by_path($page['post_name']);
        if (!$existing) {
            $page_id = wp_insert_post($page);
            if (is_wp_error($page_id)) {
                if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log('Pingrid: Failed to create page "' . $page['post_name'] . '": ' . $page_id->get_error_message()); } // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate: every one of these sits behind a WP_DEBUG guard and is the only way to report a failure that has no user-facing surface
                }
                continue;
            }
        }
    }
}

/**
 * Draft the Analytics, Leaderboard and Messages pages that earlier versions made.
 *
 * Those screens are not part of the Pingrid theme any more, so a page still
 * pointing at their template would show an empty page. Only pages that are
 * published, still carry that template and have no content of their own are
 * touched, and they are drafted rather than deleted so nothing is lost. The
 * paid build creates the pages again, and publishes them, when it is installed.
 */
function pinpress_core_retire_premium_pages() {
    if (class_exists('Pinpress_Premium_Pages')) {
        return;
    }

    $templates = array(
        'analytics'   => 'page-analytics.php',
        'leaderboard' => 'page-leaderboard.php',
        'messages'    => 'page-messages.php',
    );

    foreach ($templates as $slug => $template) {
        $page = get_page_by_path($slug);

        if (!$page || 'publish' !== $page->post_status) {
            continue;
        }

        if (get_post_meta($page->ID, '_wp_page_template', true) !== $template || '' !== trim((string) $page->post_content)) {
            continue;
        }

        wp_update_post(array('ID' => $page->ID, 'post_status' => 'draft'));
    }
}

// Run on plugin activation
add_action( 'after_switch_theme', 'pinpress_core_create_pages' );

// Also run on theme activation/switch (in case pages were deleted)
add_action('after_switch_theme', 'pinpress_core_create_pages');

// Check for missing pages on admin init (one-time per version)
add_action('admin_init', function() {
    $pages_version = '1.5.0'; // Increment when adding new pages (1.5.0: analytics, leaderboard and messages moved to the paid build)
    $current_version = get_option('pinpress_pages_version', '1.0.0');

    if (version_compare($current_version, $pages_version, '<')) {
        pinpress_core_create_pages();
        pinpress_core_retire_premium_pages();
        update_option('pinpress_pages_version', $pages_version);
    }
});

/**
 * Check and create missing pages on admin init (runs once)
 * Also ensures rewrite rules are properly registered
 */
function pinpress_core_check_pages() {
    $pages_version = get_option('pinpress_pages_version', 0);

    // Version 3 includes all pages: login, register, verify-email, create-pin, dashboard, settings, following
    if ($pages_version < 3) {
        pinpress_core_create_pages();
        update_option('pinpress_pages_version', 3);
    }

    /*
     * Flush the rewrite rules once per version of the page set.
     *
     * This used to re-flush whenever a week had passed, which means rewriting
     * .htaccess on a schedule for the life of the install - the thing the
     * handbook explicitly warns against. Activation and the "recreate pages"
     * admin action are the deliberate entry points; this only covers the case
     * where the page set itself changed in an update.
     */
    if ( (int) get_option( 'pinpress_rewrites_flushed', 0 ) < 3 ) {
        pinpress_core_register_page_rewrites();
        flush_rewrite_rules( false );
        update_option( 'pinpress_rewrites_flushed', 3 );
    }
}
add_action('admin_init', 'pinpress_core_check_pages');

/**
 * Register rewrite rules for Pingrid pages
 * This ensures pages work correctly regardless of .htaccess configuration
 */
function pinpress_core_register_page_rewrites() {
	$pages = array('login', 'register', 'verify-email', 'create-pin', 'dashboard', 'settings', 'following');

	foreach ($pages as $page) {
		// Add rewrite rule: /page-slug/ -> index.php?page_id=xxx&pagename=page-slug
		add_rewrite_rule(
			'^' . $page . '/?$',
			'index.php?pagename=' . $page,
			'top'
		);
	}
}
add_action('init', 'pinpress_core_register_page_rewrites', 5); // Priority 5 to run before post type rewrite rules

/**
 * Get URL for a Pingrid page with fallback support
 * Works with or without .htaccess rewrite rules
 *
 * @param string $page_slug The page slug (login, register, create-pin, etc.)
 * @return string The page URL
 */
if ( ! function_exists( 'pinpress_get_page_url' ) ) {
	function pinpress_get_page_url($page_slug = '') {
		if (empty($page_slug)) {
			return home_url('/');
		}

		// Get the page by slug
		$page = get_page_by_path($page_slug);

		if ($page) {
			// If page exists, get its permalink
			return get_permalink($page->ID);
		}

		// Fallback to direct URL (works with rewrite rules)
		return home_url('/' . $page_slug . '/');
	}
}

/**
 * =============================================
 * REQUIRED PAGES VALIDATION
 * =============================================
 */

/**
 * Check if required Pingrid pages exist and show admin notice if any are missing.
 *
 * @since 1.0.0
 */
function pinpress_check_required_pages() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$required_pages = array(
		'login'      => 'page-login',
		'register'   => 'page-register',
		'settings'   => 'page-settings',
		'create-pin' => 'page-create-pin',
	);

	$missing = array();
	foreach ( $required_pages as $slug => $template ) {
		$page = get_page_by_path( $slug );
		if ( ! $page || 'publish' !== $page->post_status ) {
			$missing[] = $slug;
		}
	}

	if ( ! empty( $missing ) ) {
		$recreate_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=pinpress_recreate_pages' ),
			'pinpress_recreate_pages'
		);
		echo '<div class="notice notice-warning"><p>';
		echo 'Pingrid: Required pages are missing: <strong>' . esc_html( implode( ', ', $missing ) ) . '</strong>. ';
		echo '<a href="' . esc_url( $recreate_url ) . '">Recreate missing pages</a>';
		echo '</p></div>';
	}
}
add_action( 'admin_notices', 'pinpress_check_required_pages' );

/**
 * Handle the "Recreate missing pages" admin-post action.
 *
 * @since 1.0.0
 */
function pinpress_handle_recreate_pages() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized' );
	}
	check_admin_referer( 'pinpress_recreate_pages' );

	if ( function_exists( 'pinpress_core_create_pages' ) ) {
		pinpress_core_create_pages();
	}

	wp_safe_redirect( admin_url() );
	exit;
}
add_action( 'admin_post_pinpress_recreate_pages', 'pinpress_handle_recreate_pages' );

/**
 * =============================================
 * CUSTOM CAPABILITIES AND PERMISSIONS
 * =============================================
 */

/**
 * Add custom capabilities for Pingrid
 *
 * Called on plugin activation
 *
 * @since 1.0.0
 */
function pinpress_add_custom_capabilities() {
	$subscriber = get_role('subscriber');
	$contributor = get_role('contributor');
	$editor = get_role('editor');
	$admin = get_role('administrator');

	if (!$subscriber || !$contributor || !$editor || !$admin) {
		return;
	}

	// Content Creation Capabilities
	$subscriber->add_cap('create_pins');
	$subscriber->add_cap('edit_own_pins');
	$subscriber->add_cap('delete_own_pins');
	$subscriber->add_cap('view_pins');

	$contributor->add_cap('create_pins');
	$contributor->add_cap('edit_own_pins');
	$contributor->add_cap('delete_own_pins');
	$contributor->add_cap('view_pins');

	$editor->add_cap('create_pins');
	$editor->add_cap('edit_pins');
	$editor->add_cap('delete_pins');
	$editor->add_cap('view_pins');

	// Social Features
	$subscriber->add_cap('follow_users');
	$subscriber->add_cap('like_pins');
	$subscriber->add_cap('save_pins');
	$subscriber->add_cap('comment_on_pins');
	$subscriber->add_cap('share_pins');

	$contributor->add_cap('follow_users');
	$contributor->add_cap('like_pins');
	$contributor->add_cap('save_pins');
	$contributor->add_cap('comment_on_pins');
	$contributor->add_cap('share_pins');

	// Advanced Features (for premium plugins)
	$contributor->add_cap('monetize_content');
	$contributor->add_cap('create_boards');
	$contributor->add_cap('view_analytics');

	// Moderation Capabilities
	$editor->add_cap('moderate_pins');
	$editor->add_cap('moderate_comments');
	$editor->add_cap('review_reports');

	$admin->add_cap('manage_pin_settings');
	$admin->add_cap('manage_users_pins');
	$admin->add_cap('moderate_pins');
	$admin->add_cap('moderate_comments');
	$admin->add_cap('review_reports');

	/**
	 * Hook: pinpress_capabilities_added
	 * Fires after custom capabilities are added
	 *
	 * @since 1.0.0
	 */
	do_action('pinpress_capabilities_added');
}

/**
 * Remove custom capabilities on plugin deactivation
 *
 * @since 1.0.0
 */
function pinpress_remove_custom_capabilities() {
	$roles = array('subscriber', 'contributor', 'editor', 'administrator');
	$capabilities = array(
		'create_pins',
		'edit_pins',
		'edit_own_pins',
		'delete_pins',
		'delete_own_pins',
		'view_pins',
		'follow_users',
		'like_pins',
		'save_pins',
		'comment_on_pins',
		'share_pins',
		'monetize_content',
		'create_boards',
		'view_analytics',
		'moderate_pins',
		'moderate_comments',
		'review_reports',
		'manage_pin_settings',
		'manage_users_pins',
	);

	foreach ($roles as $role_name) {
		$role = get_role($role_name);
		if (!$role) {
			continue;
		}

		foreach ($capabilities as $cap) {
			$role->remove_cap($cap);
		}
	}

	/**
	 * Hook: pinpress_capabilities_removed
	 * Fires after custom capabilities are removed
	 *
	 * @since 1.0.0
	 */
	do_action('pinpress_capabilities_removed');
}

// Note: pinpress_user_can_create_pin() is defined in helper-functions.php
// with role-based settings support. Removed duplicate from here.

/**
 * Permission helper: Check if user can edit a pin
 *
 * @param int $user_id The user ID
 * @param int $pin_id The pin ID
 * @return bool True if user can edit the pin
 *
 * @since 1.0.0
 */
function pinpress_user_can_edit_pin($user_id = null, $pin_id = null) {
	if (null === $user_id) {
		$user_id = get_current_user_id();
	}

	if (!$user_id || !$pin_id) {
		return false;
	}

	$pin = get_post($pin_id);
	if (!$pin) {
		return false;
	}

	// Authors can edit their own pins
	if ($pin->post_author === $user_id && user_can($user_id, 'edit_own_pins')) {
		return true;
	}

	// Editors and admins can edit any pin
	if (user_can($user_id, 'edit_pins')) {
		return true;
	}

	/**
	 * Filter: pinpress_user_can_edit_pin
	 * Allow plugins to customize edit permissions
	 *
	 * @since 1.0.0
	 * @param bool $can_edit Whether user can edit (default: false)
	 * @param int $user_id The user ID
	 * @param int $pin_id The pin ID
	 */
	return apply_filters('pinpress_user_can_edit_pin', false, $user_id, $pin_id);
}

/**
 * Permission helper: Check if user can delete a pin
 *
 * @param int $user_id The user ID
 * @param int $pin_id The pin ID
 * @return bool True if user can delete the pin
 *
 * @since 1.0.0
 */
function pinpress_user_can_delete_pin($user_id = null, $pin_id = null) {
	if (null === $user_id) {
		$user_id = get_current_user_id();
	}

	if (!$user_id || !$pin_id) {
		return false;
	}

	$pin = get_post($pin_id);
	if (!$pin) {
		return false;
	}

	// Authors can delete their own pins
	if ($pin->post_author === $user_id && user_can($user_id, 'delete_own_pins')) {
		return true;
	}

	// Editors and admins can delete any pin
	if (user_can($user_id, 'delete_pins')) {
		return true;
	}

	/**
	 * Filter: pinpress_user_can_delete_pin
	 * Allow plugins to customize delete permissions
	 *
	 * @since 1.0.0
	 * @param bool $can_delete Whether user can delete (default: false)
	 * @param int $user_id The user ID
	 * @param int $pin_id The pin ID
	 */
	return apply_filters('pinpress_user_can_delete_pin', false, $user_id, $pin_id);
}

/**
 * Permission helper: Check if user can moderate content
 *
 * @param int $user_id The user ID
 * @return bool True if user can moderate
 *
 * @since 1.0.0
 */
function pinpress_user_can_moderate($user_id = null) {
	if (null === $user_id) {
		$user_id = get_current_user_id();
	}

	if (!$user_id) {
		return false;
	}

	$can_moderate = user_can($user_id, 'moderate_pins');

	/**
	 * Filter: pinpress_user_can_moderate
	 * Allow plugins to customize moderation permissions
	 *
	 * @since 1.0.0
	 * @param bool $can_moderate Whether user can moderate (default: capability check)
	 * @param int $user_id The user ID
	 */
	return apply_filters('pinpress_user_can_moderate', $can_moderate, $user_id);
}

/**
 * Permission helper: Check if user can view analytics
 *
 * @param int $user_id The user ID
 * @return bool True if user can view analytics
 *
 * @since 1.0.0
 */
function pinpress_user_can_view_analytics($user_id = null) {
	if (null === $user_id) {
		$user_id = get_current_user_id();
	}

	if (!$user_id) {
		return false;
	}

	$can_view = user_can($user_id, 'view_analytics');

	/**
	 * Filter: pinpress_user_can_view_analytics
	 * Allow plugins to customize analytics permissions
	 *
	 * @since 1.0.0
	 * @param bool $can_view Whether user can view analytics (default: capability check)
	 * @param int $user_id The user ID
	 */
	return apply_filters('pinpress_user_can_view_analytics', $can_view, $user_id);
}

/**
 * Verify user has required capability
 *
 * @param string $capability The capability to check
 * @param int    $user_id The user ID (optional, uses current user if not provided)
 * @param int    $object_id The object ID for capability checks (optional)
 * @return bool|WP_Error True if has capability, WP_Error otherwise
 *
 * @since 1.0.0
 */
function pinpress_verify_capability($capability, $user_id = null, $object_id = null) {
	if (null === $user_id) {
		$user_id = get_current_user_id();
	}

	if (!$user_id) {
		return new WP_Error(
			'pinpress_not_authenticated',
			__('User must be logged in to perform this action', 'pingrid-connect')
		);
	}

	if (!user_can($user_id, $capability)) {
		return new WP_Error(
			'pinpress_insufficient_permissions',
			__('User does not have permission to perform this action', 'pingrid-connect')
		);
	}

	return true;
}
